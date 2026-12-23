<?php

namespace App\Support\Tools;

/**
 * What an attempt to open a secret link came to (ToolSecrets::reveal). Only OK carries ciphertext.
 */
final class SecretReveal
{
    public const OK = 'ok';

    /** Unknown, used up, expired, deleted: always the same answer. */
    public const GONE = 'gone';

    /** The value derived from the link key is missing or wrong: the link is incomplete. Nothing is counted. */
    public const KEY_WRONG = 'key_wrong';

    public const CODE_REQUIRED = 'code_required';

    public const CODE_EXPIRED = 'code_expired';

    public const CODE_WRONG = 'code_wrong';

    /** The last wrong try of a code: a new code has to be asked for. */
    public const CODE_SPENT = 'code_spent';

    public const PASSPHRASE_REQUIRED = 'passphrase_required';

    public const PASSPHRASE_WRONG = 'passphrase_wrong';

    /** The last wrong passphrase: the secret was destroyed by this attempt. */
    public const DESTROYED = 'destroyed';

    /** The stored file could not be read right now: nothing was counted or spent, the request can be repeated. */
    public const UNAVAILABLE = 'unavailable';

    /**
     * @param  resource|null  $file  the encrypted file, opened while the row was locked
     * @param  array{user_id: int, label: ?string, created_at: ?string, opens: int, max_opens: int, opened_at: string}|null  $notice  for the creator, when they asked to be told
     */
    public function __construct(
        public readonly string $status,
        public readonly ?int $attemptsLeft = null,
        public readonly ?string $payload = null,
        public readonly mixed $file = null,
        public readonly ?string $deleteFile = null,
        public readonly int $opensLeft = 0,
        public readonly ?array $notice = null,
    ) {}

    public static function failed(string $status, ?int $attemptsLeft = null): self
    {
        return new self($status, $attemptsLeft);
    }

    public function ok(): bool
    {
        return $this->status === self::OK;
    }
}
