/*
 * One-time secret links (Tools, v1.56.0): the browser's cryptography, checked against Node's own crypto.
 *
 *   node --test tests/js/secrets-crypto.test.mjs      (Node 22.18+; no dependency, not part of `php artisan test`)
 *
 * resources/js/lib/secrets/*.ts have no imports, so Node runs them as they are (type stripping). The point of
 * these tests is the FORMAT in docs/ai/tasks/feat-tools.md: every value is rebuilt here with node:crypto, an
 * independent implementation, so a change of the format cannot pass unnoticed.
 */
import assert from 'node:assert/strict';
import { createCipheriv, createDecipheriv, hkdfSync, pbkdf2Sync, randomBytes as nodeRandom } from 'node:crypto';
import { test } from 'node:test';
import {
    FORMAT_VERSION, LABELS, MIN_ITERATIONS, PBKDF2_ITERATIONS, SEAL_OVERHEAD,
    decryptFile, decryptPayload, deriveKeys, encryptSecret, fromBase64Url, parseLinkKey, parseRevealEnvelope, toBase64Url, unseal,
} from '../../resources/js/lib/secrets/crypto.ts';
import { DEFAULT_PASSWORD_OPTIONS, generatePassword, passwordClasses, randomIndex } from '../../resources/js/lib/secrets/password.ts';

const b64 = (buffer) => Buffer.from(buffer).toString('base64url');
const hkdf = (ikm, salt, label) => Buffer.from(hkdfSync('sha256', ikm, salt, Buffer.from(label, 'utf8'), 32));

/** Open a sealed blob the way the format says, with node:crypto only. */
function nodeUnseal(key, blob, label) {
    assert.equal(blob[0], 1, 'version byte');
    const decipher = createDecipheriv('aes-256-gcm', key, blob.subarray(1, 13));
    decipher.setAAD(Buffer.from(label, 'utf8'));
    decipher.setAuthTag(blob.subarray(blob.length - 16));
    return Buffer.concat([decipher.update(blob.subarray(13, blob.length - 16)), decipher.final()]);
}

test('base64url round trip, and what is not base64url is refused', () => {
    for (const length of [0, 1, 2, 3, 31, 32, 33, 70000]) {
        const bytes = nodeRandom(length);
        assert.equal(toBase64Url(bytes), b64(bytes));
        assert.deepEqual(Buffer.from(fromBase64Url(b64(bytes))), bytes);
    }
    for (const bad of ['a', 'ab=d', 'ab+d', 'ab/d', 'ab d', 'äbcd']) {
        assert.throws(() => fromBase64Url(bad), `"${bad}"`);
    }
});

test('the link key is read from the fragment only when it is whole', () => {
    const key = b64(nodeRandom(32));
    assert.deepEqual(Buffer.from(parseLinkKey(`#${key}`)), Buffer.from(key, 'base64url'));
    assert.deepEqual(Buffer.from(parseLinkKey(key)), Buffer.from(key, 'base64url'));
    assert.equal(parseLinkKey(''), null);
    assert.equal(parseLinkKey('#'), null);
    assert.equal(parseLinkKey(`#${key.slice(0, 42)}`), null, 'one character short');
    assert.equal(parseLinkKey(`#${key}A`), null, 'one character long');
    assert.equal(parseLinkKey(`#${key.slice(0, 42)}!`), null, 'not base64url');
    // 43 characters carry 258 bits: the last one must not set the two spare bits
    assert.equal(parseLinkKey(`#${key.slice(0, 42)}B`), null, 'spare bits set');
});

test('without a passphrase: keys come from the link key and the salt alone (HKDF-SHA-256)', async () => {
    const secret = await encryptSecret({ text: 'correct horse battery staple', file: null, passphrase: null });
    const K = Buffer.from(secret.key, 'base64url');
    const S = Buffer.from(secret.salt, 'base64url');
    assert.equal(K.length, 32);
    assert.equal(S.length, 16);
    assert.equal(secret.proof, null);
    assert.equal(secret.iterations, null);
    assert.equal(secret.file, null);

    assert.equal(secret.access, b64(hkdf(K, S, 'brainitive-secret-v1 access')));
    const plain = nodeUnseal(hkdf(K, S, 'brainitive-secret-v1 payload'), Buffer.from(secret.payload, 'base64url'), 'brainitive-secret-v1 payload');
    assert.deepEqual(JSON.parse(plain.toString('utf8')), { v: 1, text: 'correct horse battery staple', file: null });
});

test('with a passphrase: PBKDF2 (600 000, NFKC) joins the link key; the link alone opens nothing', async () => {
    const file = { name: 'geheim ä.pdf', type: 'application/pdf', bytes: new Uint8Array(nodeRandom(5000)) };
    const secret = await encryptSecret({ text: 'pässwörd 🔑', file, passphrase: 'Ｃafé ﬁ' });
    const K = Buffer.from(secret.key, 'base64url');
    const S = Buffer.from(secret.salt, 'base64url');
    assert.equal(secret.iterations, PBKDF2_ITERATIONS);
    assert.equal(PBKDF2_ITERATIONS, 600000);

    // NFKC: the full-width C and the ﬁ ligature are the same passphrase as "Café fi"
    const P = pbkdf2Sync(Buffer.from('Café fi'.normalize('NFKC'), 'utf8'), S, 600000, 32, 'sha256');
    const ikm = Buffer.concat([K, P]);
    assert.equal(secret.proof, b64(hkdf(ikm, S, 'brainitive-secret-v1 proof')));
    // the access value never depends on the passphrase: the server can tell a wrong link from a wrong passphrase
    assert.equal(secret.access, b64(hkdf(K, S, 'brainitive-secret-v1 access')));

    const plain = nodeUnseal(hkdf(ikm, S, 'brainitive-secret-v1 payload'), Buffer.from(secret.payload, 'base64url'), 'brainitive-secret-v1 payload');
    assert.deepEqual(JSON.parse(plain.toString('utf8')), { v: 1, text: 'pässwörd 🔑', file: { name: 'geheim ä.pdf', type: 'application/pdf', size: 5000 } });
    assert.equal(secret.file.length, 5000 + SEAL_OVERHEAD);
    assert.equal(SEAL_OVERHEAD, 29);
    assert.deepEqual(nodeUnseal(hkdf(ikm, S, 'brainitive-secret-v1 file'), Buffer.from(secret.file), 'brainitive-secret-v1 file'), Buffer.from(file.bytes));

    // the link key without the passphrase: other keys, nothing decrypts
    assert.throws(() => nodeUnseal(hkdf(K, S, 'brainitive-secret-v1 payload'), Buffer.from(secret.payload, 'base64url'), 'brainitive-secret-v1 payload'));
    const linkOnly = await deriveKeys(new Uint8Array(K), new Uint8Array(S), null, null);
    await assert.rejects(decryptPayload(linkOnly, secret.payload));
    assert.equal(linkOnly.access, secret.access);
    assert.equal(linkOnly.proof, null);

    // a wrong passphrase: another proof (the server counts it), nothing decrypts
    const wrong = await deriveKeys(new Uint8Array(K), new Uint8Array(S), 'Cafe fi', secret.iterations);
    assert.notEqual(wrong.proof, secret.proof);
    await assert.rejects(decryptPayload(wrong, secret.payload));

    // the right one, typed plainly
    const right = await deriveKeys(new Uint8Array(K), new Uint8Array(S), 'Café fi', secret.iterations);
    assert.equal(right.proof, secret.proof);
    assert.deepEqual(await decryptPayload(right, secret.payload), { text: 'pässwörd 🔑', file: { name: 'geheim ä.pdf', type: 'application/pdf', size: 5000 } });
    assert.deepEqual(Buffer.from(await decryptFile(right, secret.file)), Buffer.from(file.bytes));
});

test('a blob sealed by node:crypto in the documented layout opens in the browser code', async () => {
    const K = nodeRandom(32);
    const S = nodeRandom(16);
    const iv = nodeRandom(12);
    const cipher = createCipheriv('aes-256-gcm', hkdf(K, S, LABELS.payload), iv);
    cipher.setAAD(Buffer.from(LABELS.payload, 'utf8'));
    const body = Buffer.concat([cipher.update(JSON.stringify({ v: 1, text: 'from node', file: null }), 'utf8'), cipher.final()]);
    const blob = Buffer.concat([Buffer.from([FORMAT_VERSION]), iv, body, cipher.getAuthTag()]);

    const keys = await deriveKeys(new Uint8Array(K), new Uint8Array(S), null, null);
    assert.deepEqual(await decryptPayload(keys, b64(blob)), { text: 'from node', file: null });
});

test('every secret has its own key, salt and IVs', async () => {
    const a = await encryptSecret({ text: 'same', file: null, passphrase: null });
    const b = await encryptSecret({ text: 'same', file: null, passphrase: null });
    assert.notEqual(a.key, b.key);
    assert.notEqual(a.salt, b.salt);
    assert.notEqual(a.payload, b.payload);
    assert.notEqual(a.access, b.access);
});

test('tampering is noticed: a changed byte, another part, another version, too few rounds', async () => {
    const secret = await encryptSecret({ text: 'x', file: { name: 'a.bin', type: '', bytes: new Uint8Array([1, 2, 3]) }, passphrase: null });
    const keys = await deriveKeys(fromBase64Url(secret.key), fromBase64Url(secret.salt), null, null);

    const payload = fromBase64Url(secret.payload);
    for (const index of [1, 13, payload.length - 1]) { // IV, ciphertext, tag
        const changed = new Uint8Array(payload);
        changed[index] ^= 1;
        await assert.rejects(decryptPayload(keys, toBase64Url(changed)), `byte ${index}`);
    }
    const version2 = new Uint8Array(payload);
    version2[0] = 2;
    await assert.rejects(decryptPayload(keys, toBase64Url(version2)));

    // the file blob is not accepted as the payload and the other way round (own key, own label)
    await assert.rejects(unseal(keys.payload, secret.file, LABELS.payload));
    await assert.rejects(unseal(keys.file, secret.file, LABELS.payload));
    await assert.rejects(decryptFile(keys, payload));

    // a server that asks for one PBKDF2 round is refused, and so is a wrong salt length
    await assert.rejects(deriveKeys(fromBase64Url(secret.key), fromBase64Url(secret.salt), 'pw', 1));
    await assert.rejects(deriveKeys(fromBase64Url(secret.key), fromBase64Url(secret.salt), 'pw', MIN_ITERATIONS - 1));
    await assert.rejects(deriveKeys(fromBase64Url(secret.key), new Uint8Array(8), null, null));
});

test('the reveal answer: uint32 header length, header JSON, then the sealed file', () => {
    const envelope = (header, file = Buffer.alloc(0)) => {
        const json = Buffer.from(JSON.stringify(header), 'utf8');
        const length = Buffer.alloc(4);
        length.writeUInt32BE(json.length);
        const all = Buffer.concat([length, json, file]);
        return all.buffer.slice(all.byteOffset, all.byteOffset + all.length);
    };

    assert.deepEqual(parseRevealEnvelope(envelope({ v: 1, payload: 'abc', opens_left: 2, file_bytes: 0 })), { payload: 'abc', opensLeft: 2, file: null });
    const withFile = parseRevealEnvelope(envelope({ v: 1, payload: 'abc', opens_left: 0, file_bytes: 3 }, Buffer.from([7, 8, 9])));
    assert.deepEqual([...withFile.file], [7, 8, 9]);
    assert.equal(withFile.opensLeft, 0);

    assert.throws(() => parseRevealEnvelope(new ArrayBuffer(2)));
    assert.throws(() => parseRevealEnvelope(envelope({ v: 2, payload: 'abc' })));
    const lying = Buffer.alloc(8);
    lying.writeUInt32BE(5000);
    assert.throws(() => parseRevealEnvelope(lying.buffer.slice(lying.byteOffset, lying.byteOffset + 8)));
});

test('password generator: length, classes, look-alikes', () => {
    for (const length of [8, 20, 64]) {
        const password = generatePassword({ ...DEFAULT_PASSWORD_OPTIONS, length });
        assert.equal(password.length, length);
        for (const pattern of [/[A-Z]/, /[a-z]/, /[0-9]/, /[^A-Za-z0-9]/]) assert.match(password, pattern);
    }
    assert.equal(generatePassword({ ...DEFAULT_PASSWORD_OPTIONS, length: 3 }).length, 8);
    assert.equal(generatePassword({ ...DEFAULT_PASSWORD_OPTIONS, length: 500 }).length, 64);
    assert.match(generatePassword({ length: 30, upper: false, lower: false, digits: true, symbols: false, avoidLookAlikes: false }), /^[0-9]{30}$/);
    // nothing chosen: still a password
    assert.match(generatePassword({ length: 12, upper: false, lower: false, digits: false, symbols: false, avoidLookAlikes: false }), /^[a-z0-9]{12}$/);

    const plain = { ...DEFAULT_PASSWORD_OPTIONS, length: 64, avoidLookAlikes: true };
    for (let i = 0; i < 50; i++) assert.doesNotMatch(generatePassword(plain), /[Il1|O0oS5Z2B8G6:;.,]/);
    assert.ok(passwordClasses(plain).every((set) => set.length >= 4));
});

test('password generator: no modulo bias (bytes past the last full multiple are thrown away)', () => {
    // a source that walks through every byte value once per cycle: with rejection sampling each index of a
    // 62-character alphabet comes up exactly 4 times per 256 bytes (248 accepted); `byte % 62` would give
    // the first 8 indexes 5 times each
    let next = 0;
    const counter = (bytes) => {
        for (let i = 0; i < bytes.length; i++) bytes[i] = next++ & 0xff;
        return bytes;
    };
    const counts = new Array(62).fill(0);
    for (let i = 0; i < 248 * 10; i++) counts[randomIndex(62, counter)]++;
    assert.deepEqual(counts, new Array(62).fill(40));

    assert.throws(() => randomIndex(0, counter));
    assert.throws(() => randomIndex(257, counter));
    assert.equal(randomIndex(1, counter), 0);
});

test('password generator: uses the given random source only', () => {
    let calls = 0;
    const zero = (bytes) => {
        calls++;
        return bytes.fill(0);
    };
    assert.equal(generatePassword({ length: 10, upper: false, lower: true, digits: false, symbols: false, avoidLookAlikes: false }, zero), 'aaaaaaaaaa');
    assert.equal(calls, 10);
});
