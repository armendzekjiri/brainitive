/*
 * The password generator of the one-time secret tool (Tools, v1.56.0). No imports; runs in the browser and in
 * Node (`node --test tests/js/secrets-crypto.test.mjs`).
 *
 * Randomness comes from `crypto.getRandomValues` only. An index is drawn by REJECTION SAMPLING, never by
 * `value % length`: with 256 byte values and, say, 62 characters, the plain remainder would make the first
 * 8 characters more likely than the rest. Bytes at or above the largest multiple of `length` are thrown away.
 *
 * Every chosen class (upper case, lower case, digits, symbols) appears at least once. A candidate that lacks
 * one is thrown away WHOLE and drawn again (not patched by overwriting a position), so the result is uniform
 * over all passwords of that length that contain every chosen class.
 */

export interface PasswordOptions {
    length: number;
    upper: boolean;
    lower: boolean;
    digits: boolean;
    symbols: boolean;
    /** leave out characters that look alike: I l 1 | O 0 o and the like */
    avoidLookAlikes: boolean;
}

export const PASSWORD_MIN_LENGTH = 8;
export const PASSWORD_MAX_LENGTH = 64;

export const DEFAULT_PASSWORD_OPTIONS: PasswordOptions = { length: 20, upper: true, lower: true, digits: true, symbols: true, avoidLookAlikes: false };

const CLASSES = {
    upper: 'ABCDEFGHIJKLMNOPQRSTUVWXYZ',
    lower: 'abcdefghijklmnopqrstuvwxyz',
    digits: '0123456789',
    symbols: '!#$%&*+-=?@^_~.,:;()[]{}<>/|',
} as const;

/** Easily confused in many fonts, or when read out. */
const LOOK_ALIKES = 'Il1|O0oS5Z2B8G6:;.,';

type RandomSource = (bytes: Uint8Array<ArrayBuffer>) => Uint8Array<ArrayBuffer>;

/** The character sets the options ask for, look-alikes removed when wanted. */
export function passwordClasses(options: PasswordOptions): string[] {
    return (['upper', 'lower', 'digits', 'symbols'] as const)
        .filter((name) => options[name])
        .map((name) => (options.avoidLookAlikes ? [...CLASSES[name]].filter((char) => !LOOK_ALIKES.includes(char)).join('') : CLASSES[name]))
        .filter((set) => set.length > 0);
}

/** A uniformly random integer in [0, max), 1 ≤ max ≤ 256, by rejection sampling. */
export function randomIndex(max: number, random: RandomSource): number {
    if (!Number.isInteger(max) || max < 1 || max > 256) {
        throw new RangeError('max must be 1…256');
    }
    const limit = 256 - (256 % max); // the largest multiple of max that fits in a byte's range
    const byte = new Uint8Array(1);
    for (;;) {
        random(byte);
        if (byte[0] < limit) return byte[0] % max;
    }
}

/**
 * A password of `options.length` characters (clamped to 8…64) from the chosen classes. With no class chosen,
 * lower case letters and digits are used. `random` is `crypto.getRandomValues` unless a test passes its own.
 */
export function generatePassword(options: PasswordOptions, random: RandomSource = (bytes) => crypto.getRandomValues(bytes)): string {
    const length = Math.min(PASSWORD_MAX_LENGTH, Math.max(PASSWORD_MIN_LENGTH, Math.trunc(options.length) || PASSWORD_MIN_LENGTH));
    let classes = passwordClasses(options);
    if (classes.length === 0) {
        classes = passwordClasses({ ...options, lower: true, digits: true });
    }
    const alphabet = classes.join('');

    for (;;) {
        let password = '';
        for (let i = 0; i < length; i++) {
            password += alphabet[randomIndex(alphabet.length, random)];
        }
        if (classes.every((set) => [...password].some((char) => set.includes(char)))) {
            return password;
        }
    }
}
