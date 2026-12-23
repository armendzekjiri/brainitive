/*
 * One-time secret links (Tools, v1.56.0): all of the cryptography, and nothing else.
 *
 * The browser encrypts and decrypts; the server stores ciphertext it cannot read. This file has no imports and
 * uses only WebCrypto (`crypto.subtle`, `crypto.getRandomValues`), so the same code runs in Node for its tests:
 * `node --test tests/js/secrets-crypto.test.mjs` checks it against Node's own crypto.
 *
 * FORMAT, VERSION 1 (written out in docs/ai/tasks/feat-tools.md; change both together, and add a version
 * instead of changing this one: links of version 1 are out there until they expire)
 *
 *   Text encoding    Everything binary that travels as text is base64url without padding.
 *
 *   Link key K       32 random bytes. Only in the URL fragment: /s/<id>#<43 characters>. Browsers never send
 *                    the fragment to a server.
 *   Salt S           16 random bytes per secret. Public: the server stores it and gives it to the opener.
 *   Passphrase key P Only with a passphrase:
 *                      P = PBKDF2-HMAC-SHA-256(UTF-8(NFKC(passphrase)), salt = S, iterations, 32 bytes)
 *                    600 000 iterations when created; the number is stored with the secret, and an opener
 *                    refuses fewer than 310 000 (a server cannot weaken it) or more than 5 000 000.
 *   Key material     ikm = K            (32 bytes) without a passphrase
 *                    ikm = K ‖ P        (64 bytes) with one — so the link alone is not enough.
 *   Derived values   HKDF-SHA-256(ikm, salt = S, info = UTF-8(label), 32 bytes) with the labels
 *                      "brainitive-secret-v1 payload"   AES-256-GCM key for the text part
 *                      "brainitive-secret-v1 file"      AES-256-GCM key for the file
 *                      "brainitive-secret-v1 proof"     passphrase proof, sent to the server (only with a passphrase)
 *                    and, always from K alone (ikm = K):
 *                      "brainitive-secret-v1 access"    access value, sent to the server
 *                    The server keeps sha256 of the access value and of the proof and compares in constant time.
 *                    The access value shows that the opener has the whole link: with a wrong or missing key the
 *                    server refuses before it counts or spends anything. The proof shows they know the passphrase
 *                    too. Both are one-way: neither tells the server K, P or a key.
 *
 *   Sealed blob      0x01 ‖ IV (12 random bytes) ‖ AES-256-GCM(key, IV, plaintext, additional data = UTF-8(label))
 *                    with the 16-byte tag at the end, as WebCrypto returns it. 29 bytes longer than the plaintext.
 *   Payload          sealed with the payload key and its label; base64url. The plaintext is UTF-8 JSON:
 *                      {"v":1,"text":"…","file":null | {"name":"…","type":"…","size":123}}
 *                    The file's name and type are in here, so the server never sees them.
 *   File             the file's bytes sealed with the file key and its label; stored as an opaque .bin.
 *
 *   Reveal answer    uint32 big-endian header length ‖ header JSON ‖ sealed file (may be empty)
 *                      header = {"v":1,"payload":"<base64url>","opens_left":n,"file_bytes":n}
 */

/** Bytes backed by a plain ArrayBuffer (what WebCrypto takes). */
export type Bytes = Uint8Array<ArrayBuffer>;

export const FORMAT_VERSION = 1;
export const KEY_BYTES = 32;
export const SALT_BYTES = 16;
export const IV_BYTES = 12;
export const TAG_BYTES = 16;
/** A sealed blob is this much longer than its plaintext: version byte + IV + tag. */
export const SEAL_OVERHEAD = 1 + IV_BYTES + TAG_BYTES;
/** PBKDF2 rounds for a new secret, and the range an opener accepts from the server. */
export const PBKDF2_ITERATIONS = 600_000;
export const MIN_ITERATIONS = 310_000;
export const MAX_ITERATIONS = 5_000_000;

export const LABELS = {
    payload: 'brainitive-secret-v1 payload',
    file: 'brainitive-secret-v1 file',
    proof: 'brainitive-secret-v1 proof',
    access: 'brainitive-secret-v1 access',
} as const;

export interface SecretFileMeta {
    name: string;
    type: string;
    size: number;
}

/** What a secret holds once it is decrypted. */
export interface SecretContent {
    text: string;
    file: SecretFileMeta | null;
}

/** The keys and server values of one secret, for one link key (and passphrase). */
export interface SecretKeys {
    payload: CryptoKey;
    file: CryptoKey;
    /** base64url, 43 characters: goes to the server with every request about this secret */
    access: string;
    /** base64url, 43 characters, only with a passphrase */
    proof: string | null;
}

/** What the browser sends to the server for a new secret, plus the link key that stays in the browser. */
export interface EncryptedSecret {
    /** the link key as it goes into the URL fragment; never sent anywhere */
    key: string;
    salt: string;
    access: string;
    proof: string | null;
    iterations: number | null;
    payload: string;
    file: Bytes | null;
}

export class SecretFormatError extends Error {}

/** WebCrypto is missing on old browsers and on plain http (anything but https and localhost). */
export function cryptoAvailable(): boolean {
    return typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function' && typeof crypto.subtle !== 'undefined' && crypto.subtle !== null;
}

export function randomBytes(length: number): Bytes {
    return crypto.getRandomValues(new Uint8Array(length));
}

export function utf8(text: string): Bytes {
    return new TextEncoder().encode(text) as Bytes;
}

export function concatBytes(...parts: Uint8Array[]): Bytes {
    const out = new Uint8Array(parts.reduce((sum, part) => sum + part.length, 0));
    let offset = 0;
    for (const part of parts) {
        out.set(part, offset);
        offset += part.length;
    }
    return out;
}

export function toBase64Url(bytes: Uint8Array): string {
    let binary = '';
    // in pieces: String.fromCharCode(...bytes) overflows the call stack on large inputs
    for (let i = 0; i < bytes.length; i += 0x8000) {
        binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
    }
    return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/** Throws SecretFormatError on anything that is not base64url. */
export function fromBase64Url(text: string): Bytes {
    if (!/^[A-Za-z0-9_-]*$/.test(text) || text.length % 4 === 1) {
        throw new SecretFormatError('not base64url');
    }
    const binary = atob(text.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - (text.length % 4)) % 4));
    const out = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) out[i] = binary.charCodeAt(i);
    return out;
}

/**
 * The link key from a URL fragment ("#…" or without the "#"), or null when it is missing or damaged.
 * Exactly 43 base64url characters that decode to 32 bytes and encode back to the same text.
 */
export function parseLinkKey(fragment: string): Bytes | null {
    const text = fragment.replace(/^#/, '').trim();
    if (!/^[A-Za-z0-9_-]{43}$/.test(text)) return null;
    try {
        const key = fromBase64Url(text);
        return key.length === KEY_BYTES && toBase64Url(key) === text ? key : null;
    } catch {
        return null;
    }
}

/** HKDF-SHA-256 → `bits` bits. */
async function hkdf(ikm: Bytes, salt: Bytes, label: string, bits = 256): Promise<Bytes> {
    const base = await crypto.subtle.importKey('raw', ikm, 'HKDF', false, ['deriveBits']);
    return new Uint8Array(await crypto.subtle.deriveBits({ name: 'HKDF', hash: 'SHA-256', salt, info: utf8(label) }, base, bits));
}

async function aesKey(raw: Bytes): Promise<CryptoKey> {
    return crypto.subtle.importKey('raw', raw, { name: 'AES-GCM' }, false, ['encrypt', 'decrypt']);
}

/** P: the slow step. NFKC so the same passphrase typed on another keyboard or system gives the same bytes. */
export async function passphraseKey(passphrase: string, salt: Bytes, iterations: number): Promise<Bytes> {
    if (!Number.isInteger(iterations) || iterations < MIN_ITERATIONS || iterations > MAX_ITERATIONS) {
        throw new SecretFormatError('iterations out of range');
    }
    const base = await crypto.subtle.importKey('raw', utf8(passphrase.normalize('NFKC')), 'PBKDF2', false, ['deriveBits']);
    return new Uint8Array(await crypto.subtle.deriveBits({ name: 'PBKDF2', hash: 'SHA-256', salt, iterations }, base, 256));
}

/**
 * Everything derived from the link key (and the passphrase, when the secret has one).
 * `iterations` is needed exactly when `passphrase` is given.
 */
export async function deriveKeys(linkKey: Bytes, salt: Bytes, passphrase: string | null, iterations: number | null): Promise<SecretKeys> {
    if (linkKey.length !== KEY_BYTES || salt.length !== SALT_BYTES) {
        throw new SecretFormatError('wrong key or salt length');
    }
    const phrase = passphrase !== null && passphrase !== '' ? passphrase : null;
    const ikm = phrase !== null ? concatBytes(linkKey, await passphraseKey(phrase, salt, iterations ?? 0)) : linkKey;

    const [payload, file, access, proof] = await Promise.all([
        hkdf(ikm, salt, LABELS.payload),
        hkdf(ikm, salt, LABELS.file),
        hkdf(linkKey, salt, LABELS.access),
        phrase !== null ? hkdf(ikm, salt, LABELS.proof) : Promise.resolve(null),
    ]);

    return {
        payload: await aesKey(payload),
        file: await aesKey(file),
        access: toBase64Url(access),
        proof: proof ? toBase64Url(proof) : null,
    };
}

/** 0x01 ‖ IV ‖ AES-256-GCM(plaintext), the label as additional data. */
export async function seal(key: CryptoKey, plaintext: Bytes, label: string): Promise<Bytes> {
    const iv = randomBytes(IV_BYTES);
    const sealed = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: utf8(label), tagLength: TAG_BYTES * 8 }, key, plaintext);
    return concatBytes(new Uint8Array([FORMAT_VERSION]), iv, new Uint8Array(sealed));
}

/** The reverse of seal(). Throws when the blob is damaged, of another version, or the key is wrong. */
export async function unseal(key: CryptoKey, blob: Bytes, label: string): Promise<Bytes> {
    if (blob.length < SEAL_OVERHEAD || blob[0] !== FORMAT_VERSION) {
        throw new SecretFormatError('unknown format');
    }
    const iv = blob.slice(1, 1 + IV_BYTES);
    const plain = await crypto.subtle.decrypt({ name: 'AES-GCM', iv, additionalData: utf8(label), tagLength: TAG_BYTES * 8 }, key, blob.slice(1 + IV_BYTES));
    return new Uint8Array(plain);
}

/** Encrypt a new secret with a fresh link key and salt. Nothing in the result but `key` is secret. */
export async function encryptSecret(input: { text: string; file: { name: string; type: string; bytes: Bytes } | null; passphrase: string | null }): Promise<EncryptedSecret> {
    const linkKey = randomBytes(KEY_BYTES);
    const salt = randomBytes(SALT_BYTES);
    const withPassphrase = input.passphrase !== null && input.passphrase !== '';
    const iterations = withPassphrase ? PBKDF2_ITERATIONS : null;
    const keys = await deriveKeys(linkKey, salt, withPassphrase ? input.passphrase : null, iterations);

    const content: { v: number } & SecretContent = {
        v: FORMAT_VERSION,
        text: input.text,
        file: input.file ? { name: input.file.name, type: input.file.type, size: input.file.bytes.length } : null,
    };

    return {
        key: toBase64Url(linkKey),
        salt: toBase64Url(salt),
        access: keys.access,
        proof: keys.proof,
        iterations,
        payload: toBase64Url(await seal(keys.payload, utf8(JSON.stringify(content)), LABELS.payload)),
        file: input.file ? await seal(keys.file, input.file.bytes, LABELS.file) : null,
    };
}

export async function decryptPayload(keys: SecretKeys, payload: string): Promise<SecretContent> {
    const plain = await unseal(keys.payload, fromBase64Url(payload), LABELS.payload);
    const parsed: unknown = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(plain));
    if (typeof parsed !== 'object' || parsed === null) {
        throw new SecretFormatError('unknown content');
    }
    const content = parsed as { v?: unknown; text?: unknown; file?: unknown };
    if (content.v !== FORMAT_VERSION || typeof content.text !== 'string') {
        throw new SecretFormatError('unknown content');
    }
    const file = content.file as { name?: unknown; type?: unknown; size?: unknown } | null | undefined;

    return {
        text: content.text,
        file: file && typeof file.name === 'string'
            ? { name: file.name, type: typeof file.type === 'string' ? file.type : '', size: typeof file.size === 'number' ? file.size : 0 }
            : null,
    };
}

export async function decryptFile(keys: SecretKeys, blob: Bytes): Promise<Bytes> {
    return unseal(keys.file, blob, LABELS.file);
}

/** Split the server's answer to a reveal: the header and the sealed file after it. */
export function parseRevealEnvelope(buffer: ArrayBuffer): { payload: string; opensLeft: number; file: Bytes | null } {
    const bytes = new Uint8Array(buffer);
    if (bytes.length < 4) {
        throw new SecretFormatError('short answer');
    }
    const headerLength = new DataView(buffer).getUint32(0, false);
    if (headerLength > bytes.length - 4) {
        throw new SecretFormatError('short answer');
    }
    const header = JSON.parse(new TextDecoder().decode(bytes.subarray(4, 4 + headerLength))) as { v?: unknown; payload?: unknown; opens_left?: unknown };
    if (header.v !== FORMAT_VERSION || typeof header.payload !== 'string') {
        throw new SecretFormatError('unknown answer');
    }
    const file = bytes.slice(4 + headerLength);

    return {
        payload: header.payload,
        opensLeft: typeof header.opens_left === 'number' ? header.opens_left : 0,
        file: file.length > 0 ? file : null,
    };
}
