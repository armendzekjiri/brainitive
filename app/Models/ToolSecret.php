<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A one-time secret link (Tools, v1.56.0). The browser encrypted what is shared: `payload` and the file under
 * `file_path` are ciphertext this server cannot read. A secret that ended (used up, expired, destroyed after
 * wrong passphrases, deleted by its creator) has no payload and no file any more; the row stays as a status
 * line for "My links" until `tools:prune-secrets` removes it. All changes go through App\Support\Tools\ToolSecrets.
 */
class ToolSecret extends Model
{
    use HasFactory;

    /** The private disk: these files are never reachable by URL. */
    public const DISK = 'local';

    public const DIRECTORY = 'tool-secrets';

    public const USED_UP = 'used_up';

    public const EXPIRED = 'expired';

    public const WRONG_PASSPHRASE = 'wrong_passphrase';

    public const DELETED = 'deleted';

    protected $fillable = [
        'uuid', 'user_id', 'token_hash', 'label',
        'payload', 'payload_bytes', 'file_path', 'file_bytes', 'has_file',
        'salt', 'access_hash', 'kdf_iterations', 'proof_hash', 'passphrase_attempts',
        'recipient_email', 'code_hash', 'code_expires_at', 'code_attempts', 'code_sent_at', 'codes_sent',
        'notify_on_open', 'max_opens', 'opens_count', 'expires_at', 'last_opened_at', 'ended_at', 'ended_reason',
    ];

    /** The column defaults, so a row that was just created reads like one that was loaded. */
    protected $attributes = [
        'payload_bytes' => 0, 'file_bytes' => 0, 'has_file' => false, 'passphrase_attempts' => 0, 'code_attempts' => 0,
        'codes_sent' => 0, 'notify_on_open' => false, 'max_opens' => 1, 'opens_count' => 0,
    ];

    /** Nothing of this may reach a page or a log by accident; ToolSecrets::present() lists what "My links" shows. */
    protected $hidden = ['token_hash', 'payload', 'file_path', 'salt', 'access_hash', 'proof_hash', 'recipient_email', 'code_hash'];

    protected function casts(): array
    {
        return [
            'recipient_email' => 'encrypted',
            'has_file' => 'boolean',
            'notify_on_open' => 'boolean',
            'payload_bytes' => 'integer',
            'file_bytes' => 'integer',
            'kdf_iterations' => 'integer',
            'passphrase_attempts' => 'integer',
            'code_attempts' => 'integer',
            'codes_sent' => 'integer',
            'max_opens' => 'integer',
            'opens_count' => 'integer',
            'code_expires_at' => 'datetime',
            'code_sent_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_opened_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (ToolSecret $secret) {
            $secret->uuid ??= (string) Str::uuid();
        });

        // a row never goes without its file (rows that go by database cascade: ToolSecrets::forgetFiles / pruneOrphans)
        static::deleting(function (ToolSecret $secret) {
            if ($secret->file_path !== null) {
                Storage::disk(self::DISK)->delete($secret->file_path);
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** Anything but a uuid in the URL is no record: 404, not a database error (the column is a native uuid). */
    public function resolveRouteBinding($value, $field = null)
    {
        return is_string($value) && Str::isUuid($value) ? parent::resolveRouteBinding($value, $field) : null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Still holding a payload someone could open: not ended and not past its expiry. */
    public function scopeLive(Builder $query): void
    {
        $query->whereNull('ended_at')->where('expires_at', '>', now());
    }

    public function isLive(): bool
    {
        return $this->ended_at === null && $this->expires_at->isFuture();
    }

    public function opensLeft(): int
    {
        return max(0, $this->max_opens - $this->opens_count);
    }

    /**
     * What "My links" shows: waiting | opened | used_up | expired | wrong_passphrase | deleted. A secret past its
     * expiry counts as expired before the clean-up command got to it.
     */
    public function state(): string
    {
        if ($this->ended_at !== null) {
            return (string) $this->ended_reason;
        }
        if (! $this->expires_at->isFuture()) {
            return self::EXPIRED;
        }

        return $this->opens_count > 0 ? 'opened' : 'waiting';
    }
}
