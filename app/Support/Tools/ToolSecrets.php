<?php

namespace App\Support\Tools;

use App\Models\ToolSecret;
use App\Models\User;
use App\Notifications\ToolSecretCodeNotification;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * One-time secret links (Tools, v1.56.0): everything the server does with a secret it cannot read.
 *
 * The browser encrypts (resources/js/lib/secrets/crypto.ts; format in docs/ai/tasks/feat-tools.md). The server
 * keeps ciphertext, counts opens and enforces the limits. Rules of this class:
 *
 * - Nothing here is logged: no id, ciphertext, proof, code or address. Parameters that carry one are
 *   #[SensitiveParameter] (they never show in a stack trace), and a failed write is rethrown without its SQL.
 * - Every change of a secret happens on the locked row, so two requests can never both take the last open,
 *   and wrong attempts are counted exactly.
 * - Unknown, used up, expired and deleted look the same from outside: gone.
 */
class ToolSecrets
{
    /** The choices of "Expires after", in seconds. */
    public const EXPIRES = ['1h' => 3600, '1d' => 86400, '7d' => 604800, '30d' => 2592000, '90d' => 7776000];

    public const DEFAULT_EXPIRES = '7d';

    public const MAX_OPENS = 10;

    /** PBKDF2-SHA-256 rounds a browser may ask for: OWASP's minimum, and a cap so a link cannot freeze a phone. */
    public const MIN_ITERATIONS = 310000;

    public const MAX_ITERATIONS = 5000000;

    /** An encrypted file is this much longer than the file: version byte + 12-byte IV + 16-byte GCM tag. */
    public const FILE_OVERHEAD = 29;

    /**
     * The id in a link: "1-" (the link format) + 24 random bytes as base64url. The "-" keeps it apart from the
     * doc / issue share links, which live under /s/ too and are letters and digits only.
     */
    public const ID_PATTERN = '1-[A-Za-z0-9_-]{32}';

    /** What "My links" needs of a row: settings and state, no ciphertext and no hash. */
    private const LIST_COLUMNS = [
        'id', 'uuid', 'label', 'opens_count', 'max_opens', 'has_file', 'kdf_iterations', 'recipient_email', 'notify_on_open',
        'created_at', 'expires_at', 'last_opened_at', 'ended_at', 'ended_reason',
    ];

    /** A 32-byte value as base64url: the access value and the passphrase proof. */
    private const VALUE_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

    public static function newId(): string
    {
        return '1-'.rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }

    public static function validId(#[SensitiveParameter] mixed $id): bool
    {
        return is_string($id) && preg_match('/^'.self::ID_PATTERN.'$/', $id) === 1;
    }

    public static function hashId(#[SensitiveParameter] string $id): string
    {
        return hash('sha256', $id);
    }

    /**
     * The longest `payload` (base64url characters). The server cannot count the characters of an encrypted
     * text, so it bounds the bytes: JSON can turn one character into six bytes (a control character becomes
     * \u0000), plus room for the file's name and type, the JSON around it, the IV and the tag.
     */
    public static function payloadLimit(): int
    {
        $bytes = (int) config('tools.secrets.max_text_chars') * 6 + 4096;

        return (int) ceil($bytes * 4 / 3);
    }

    /** The largest encrypted file in bytes. */
    public static function fileLimit(): int
    {
        return (int) config('tools.secrets.max_file_kb') * 1024 + self::FILE_OVERHEAD;
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'label' => ['nullable', 'string', 'max:120'],
            'payload' => ['required', 'string', 'max:'.self::payloadLimit(), 'regex:/^[A-Za-z0-9_-]+$/'],
            'salt' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{22}$/'],
            'access' => ['required', 'string', 'regex:'.self::VALUE_PATTERN],
            'proof' => ['nullable', 'string', 'regex:'.self::VALUE_PATTERN],
            'kdf_iterations' => ['nullable', 'required_with:proof', 'integer', 'between:'.self::MIN_ITERATIONS.','.self::MAX_ITERATIONS],
            'expires_in' => ['required', Rule::in(array_keys(self::EXPIRES))],
            'max_opens' => ['required', 'integer', 'between:1,'.self::MAX_OPENS],
            'recipient_email' => ['nullable', 'string', 'email:rfc', 'max:254'],
            'notify' => ['nullable', 'boolean'],
            'file' => ['nullable', 'file'],
        ];
    }

    /**
     * Messages that never repeat a value: a validation answer must not carry ciphertext or a proof back.
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'payload.required' => 'Nothing to share: enter a text or choose a file.',
            'payload.max' => 'The secret is too long.',
            'payload.regex' => 'The encrypted secret arrived damaged. Please try again.',
            'salt.*' => 'The encrypted secret arrived damaged. Please try again.',
            'access.*' => 'The encrypted secret arrived damaged. Please try again.',
            'proof.*' => 'The encrypted secret arrived damaged. Please try again.',
            'kdf_iterations.*' => 'The encrypted secret arrived damaged. Please try again.',
            'expires_in.*' => 'Choose when the link expires.',
            'max_opens.*' => 'A link can be opened 1 to '.self::MAX_OPENS.' times.',
            'recipient_email.*' => 'Enter one valid email address.',
            'file.*' => 'The file could not be uploaded. It may be too large for this server.',
        ];
    }

    /**
     * Store a secret the browser encrypted. Returns the row and the id for its link; the id is not kept.
     *
     * @param  array<string, mixed>  $input  validated with rules()
     * @return array{0: ToolSecret, 1: string}
     *
     * @throws ToolSecretLimit a file too large, or the person's own limits
     */
    public static function create(User $user, #[SensitiveParameter] array $input, ?UploadedFile $file): array
    {
        $fileBytes = $file ? (int) $file->getSize() : 0;
        if ($file && ($fileBytes < self::FILE_OVERHEAD || $fileBytes > self::fileLimit())) {
            throw new ToolSecretLimit('file', $fileBytes > self::fileLimit()
                ? 'The file is larger than '.self::size((int) config('tools.secrets.max_file_kb') * 1024).'.'
                : 'The file could not be uploaded.');
        }
        $payloadBytes = strlen((string) $input['payload']);
        $withPassphrase = filled($input['proof'] ?? null);

        $id = self::newId();
        $path = null;

        try {
            $secret = DB::transaction(function () use ($user, $input, $file, $fileBytes, $payloadBytes, $withPassphrase, $id, &$path) {
                // one create at a time per person, so two requests cannot both squeeze under the limits
                DB::table('users')->where('id', $user->id)->lockForUpdate()->value('id');
                self::expireDue($user->id);

                $held = ToolSecret::where('user_id', $user->id)->whereNotNull('payload');
                if ((clone $held)->count() >= (int) config('tools.secrets.max_active')) {
                    throw new ToolSecretLimit('limit', 'You have '.config('tools.secrets.max_active').' links that can still be opened. Delete some under “My links”, or wait until they expire.');
                }
                $stored = (int) (clone $held)->sum(DB::raw('payload_bytes + file_bytes'));
                if ($stored + $payloadBytes + $fileBytes > (int) config('tools.secrets.max_active_bytes')) {
                    throw new ToolSecretLimit('limit', 'Your links hold '.self::size($stored).' already; with this one they would pass the limit of '.self::size((int) config('tools.secrets.max_active_bytes')).'. Delete some under “My links”, or wait until they expire.');
                }

                if ($file) {
                    // an opaque encrypted blob: a server-made name and .bin, nothing from the client, never the public disk
                    $path = $file->storeAs(ToolSecret::DIRECTORY, Str::uuid().'.bin', ToolSecret::DISK);
                    if (! is_string($path)) {
                        throw new RuntimeException('A tool secret file could not be stored.');
                    }
                }

                return ToolSecret::create([
                    'user_id' => $user->id,
                    'token_hash' => self::hashId($id),
                    'label' => filled($input['label'] ?? null) ? trim((string) $input['label']) : null,
                    'payload' => (string) $input['payload'],
                    'payload_bytes' => $payloadBytes,
                    'file_path' => $path,
                    'file_bytes' => $fileBytes,
                    'has_file' => $file !== null,
                    'salt' => (string) $input['salt'],
                    'access_hash' => hash('sha256', (string) $input['access']),
                    'kdf_iterations' => $withPassphrase ? (int) $input['kdf_iterations'] : null,
                    'proof_hash' => $withPassphrase ? hash('sha256', (string) $input['proof']) : null,
                    'recipient_email' => filled($input['recipient_email'] ?? null) ? Str::lower(trim((string) $input['recipient_email'])) : null,
                    'notify_on_open' => (bool) ($input['notify'] ?? false),
                    'max_opens' => (int) $input['max_opens'],
                    'expires_at' => now()->addSeconds(self::EXPIRES[$input['expires_in']]),
                ]);
            });
        } catch (Throwable $e) {
            if (is_string($path)) {
                Storage::disk(ToolSecret::DISK)->delete($path);
            }
            // a database error message carries the statement and its values (ciphertext, hashes): never rethrow it
            if ($e instanceof QueryException) {
                throw new RuntimeException('A tool secret could not be stored (database error '.$e->getCode().').');
            }
            throw $e;
        }

        return [$secret, $id];
    }

    /** The secret behind a link id, if it can still be opened. Reads only: looking never uses anything up. */
    public static function find(#[SensitiveParameter] mixed $id): ?ToolSecret
    {
        if (! self::validId($id)) {
            return null;
        }

        return ToolSecret::live()->where('token_hash', self::hashId($id))->first();
    }

    /**
     * What the recipient's page may know before anything is revealed: how to derive the keys and what to ask for.
     *
     * @return array{needs_passphrase: bool, needs_code: bool, salt: string, iterations: int|null, opens_left: int, max_opens: int, expires_at: string|null}
     */
    public static function describe(ToolSecret $secret): array
    {
        return [
            'needs_passphrase' => $secret->proof_hash !== null,
            'needs_code' => self::restricted($secret),
            'salt' => $secret->salt,
            'iterations' => $secret->kdf_iterations,
            'opens_left' => $secret->opensLeft(),
            'max_opens' => $secret->max_opens,
            'expires_at' => $secret->expires_at?->toIso8601String(),
        ];
    }

    /**
     * Email a new code to the address the creator named. Only for someone who has the whole link.
     *
     * @return array{status: string, retry_after?: int} status: sent | gone | key_wrong | not_needed | wait | limited | exhausted | failed
     */
    public static function sendCode(#[SensitiveParameter] mixed $id, #[SensitiveParameter] mixed $access): array
    {
        if (! self::validId($id)) {
            return ['status' => SecretReveal::GONE];
        }
        $resend = (int) config('tools.secrets.code_resend_seconds');

        $result = DB::transaction(function () use ($id, $access, $resend) {
            $secret = self::locked($id);
            if (! $secret) {
                return ['status' => SecretReveal::GONE];
            }
            if (! self::hasAccess($secret, $access)) {
                return ['status' => SecretReveal::KEY_WRONG];
            }
            if (! self::restricted($secret)) {
                return ['status' => 'not_needed'];
            }
            $wait = $secret->code_sent_at ? $resend - (int) $secret->code_sent_at->diffInSeconds(now()) : 0;
            if ($wait > 0) {
                return ['status' => 'wait', 'retry_after' => $wait];
            }
            if ($secret->codes_sent >= (int) config('tools.secrets.max_codes')) {
                return ['status' => 'exhausted'];
            }
            try {
                $email = $secret->recipient_email;
            } catch (DecryptException) {
                return ['status' => 'failed']; // stored with an older APP_KEY
            }
            // one address, however many secrets name it: a signed-in person cannot use this tool to flood a mailbox.
            // The limiter's key is an HMAC, so the cache never holds the address.
            $mailbox = 'tools:secret-code:'.hash_hmac('sha256', (string) $email, (string) config('app.key'));
            if (RateLimiter::tooManyAttempts($mailbox, (int) config('tools.secrets.code_mails_per_hour'))) {
                return ['status' => 'limited', 'retry_after' => RateLimiter::availableIn($mailbox)];
            }

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $secret->forceFill([
                'code_hash' => self::hashCode($secret, $code),
                'code_expires_at' => now()->addMinutes((int) config('tools.secrets.code_minutes')),
                'code_attempts' => 0,
                'code_sent_at' => now(),
                'codes_sent' => $secret->codes_sent + 1,
            ])->save();

            return ['status' => 'sent', 'email' => $email, 'code' => $code, 'secret' => $secret->id, 'hash' => $secret->code_hash, 'mailbox' => $mailbox];
        }, 3);

        if ($result['status'] !== 'sent') {
            return $result;
        }

        try {
            // at once and never queued: a queued job would keep the code in the jobs table
            Notification::route('mail', $result['email'])->notifyNow(new ToolSecretCodeNotification($result['code']));
        } catch (Throwable $e) {
            // not the exception itself: its trace holds the notification, and with it the code
            report(new RuntimeException('The code of a secret link could not be mailed ('.$e::class.').'));
            // nothing arrived: take the code back so it can be asked for again at once, and do not count it. On the
            // locked row, and only if this is still the current code (a slow mailer may have been overtaken)
            DB::transaction(function () use ($result) {
                $secret = ToolSecret::whereKey($result['secret'])->lockForUpdate()->first();
                if ($secret && $secret->code_hash !== null && hash_equals($secret->code_hash, $result['hash'])) {
                    $secret->forceFill([
                        'code_hash' => null, 'code_expires_at' => null, 'code_sent_at' => null, 'codes_sent' => max(0, $secret->codes_sent - 1),
                    ])->save();
                }
            }, 3);

            return ['status' => 'failed'];
        }
        // counted per address only when a mail really went out
        RateLimiter::hit($result['mailbox'], 3600);

        return ['status' => 'sent', 'retry_after' => $resend];
    }

    /**
     * Open a secret: check the link key, the emailed code and the passphrase, then spend one open. With the
     * last open the payload is deleted in the same transaction; the file is handed over as an open stream.
     */
    public static function reveal(#[SensitiveParameter] mixed $id, #[SensitiveParameter] mixed $access, #[SensitiveParameter] mixed $proof, #[SensitiveParameter] mixed $code): SecretReveal
    {
        if (! self::validId($id)) {
            return SecretReveal::failed(SecretReveal::GONE);
        }

        return DB::transaction(function () use ($id, $access, $proof, $code) {
            $secret = self::locked($id);
            if (! $secret) {
                return SecretReveal::failed(SecretReveal::GONE);
            }
            // someone with the id but not the key (a server log, a link preview): nothing is counted or spent
            if (! self::hasAccess($secret, $access)) {
                return SecretReveal::failed(SecretReveal::KEY_WRONG);
            }

            if (self::restricted($secret) && ($failed = self::checkCode($secret, $code))) {
                return $failed;
            }
            // only after the code: without the mailbox nobody gets to try passphrases
            if ($secret->proof_hash !== null && ($failed = self::checkProof($secret, $proof))) {
                return $failed;
            }

            $file = null;
            if ($secret->file_path !== null) {
                try {
                    // opened under the lock: a later last open may delete the file while this one is still being sent
                    $file = Storage::disk(ToolSecret::DISK)->readStream($secret->file_path);
                } catch (Throwable) {
                    $file = null;
                }
                // the disk does not answer (or the file is lost): spend nothing, the recipient can try again
                if (! is_resource($file)) {
                    return SecretReveal::failed(SecretReveal::UNAVAILABLE);
                }
            }

            $payload = (string) $secret->payload;
            $secret->forceFill([
                'opens_count' => $secret->opens_count + 1,
                'last_opened_at' => now(),
                'code_hash' => null,
                'code_expires_at' => null,
                'code_attempts' => 0,
            ]);
            $notice = $secret->notify_on_open ? [
                'user_id' => (int) $secret->user_id,
                'label' => $secret->label,
                'created_at' => $secret->created_at?->toIso8601String(),
                'opens' => (int) $secret->opens_count,
                'max_opens' => (int) $secret->max_opens,
                'opened_at' => now()->toIso8601String(),
            ] : null;

            $deleteFile = null;
            if ($secret->opens_count >= $secret->max_opens) {
                $deleteFile = self::end($secret, ToolSecret::USED_UP, deleteFile: false);
            } else {
                $secret->save();
            }

            return new SecretReveal(SecretReveal::OK, null, $payload, $file, $deleteFile, $secret->opensLeft(), $notice);
        }, 3);
    }

    /** "Delete now" by its creator. */
    public static function destroy(ToolSecret $secret): void
    {
        DB::transaction(function () use ($secret) {
            $locked = ToolSecret::whereKey($secret->id)->lockForUpdate()->first();
            if ($locked && $locked->ended_at === null) {
                self::end($locked, $locked->expires_at->isFuture() ? ToolSecret::DELETED : ToolSecret::EXPIRED);
            }
        });
    }

    /** Delete the payload of everything past its expiry (of one person, or of everyone). */
    public static function expireDue(?int $userId = null): int
    {
        $count = 0;
        ToolSecret::query()
            ->whereNull('ended_at')->where('expires_at', '<=', now())
            ->when($userId !== null, fn ($query) => $query->where('user_id', $userId))
            ->select('id')->lazyById(200)
            ->each(function (ToolSecret $due) use (&$count) {
                DB::transaction(function () use ($due, &$count) {
                    $secret = ToolSecret::whereKey($due->id)->lockForUpdate()->first();
                    if ($secret && $secret->ended_at === null && ! $secret->expires_at->isFuture()) {
                        self::end($secret, ToolSecret::EXPIRED);
                        $count++;
                    }
                });
            });

        return $count;
    }

    /**
     * The clean-up (tools:prune-secrets): expired payloads, status lines past their keeping time, stray files.
     *
     * @return array{expired: int, removed: int, files: int}
     */
    public static function prune(): array
    {
        $expired = self::expireDue();

        $removed = 0;
        ToolSecret::query()
            ->whereNotNull('ended_at')
            ->where('ended_at', '<', now()->subDays((int) config('tools.secrets.retention_days')))
            ->lazyById(200)
            ->each(function (ToolSecret $secret) use (&$removed) {
                $secret->delete();
                $removed++;
            });

        return ['expired' => $expired, 'removed' => $removed, 'files' => self::pruneOrphans()];
    }

    /**
     * Files no row points to: left by rows the database deleted on its own (a cascade), or by an upload whose
     * request died. A file younger than an hour may belong to a secret that is being created right now.
     */
    public static function pruneOrphans(): int
    {
        $disk = Storage::disk(ToolSecret::DISK);
        $known = ToolSecret::whereNotNull('file_path')->pluck('file_path')->flip();
        $deleted = 0;

        foreach ($disk->files(ToolSecret::DIRECTORY) as $path) {
            if (! $known->has($path) && $disk->lastModified($path) < now()->subHour()->getTimestamp()) {
                $disk->delete($path);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * The files of these people's secrets. Read them BEFORE the accounts are deleted (the rows go by cascade,
     * without model events) and pass them to forgetFiles() afterwards.
     *
     * @param  iterable<int>  $userIds
     * @return list<string>
     */
    public static function filesOf(iterable $userIds): array
    {
        return ToolSecret::whereIn('user_id', collect($userIds)->all())->whereNotNull('file_path')->pluck('file_path')->all();
    }

    /** @param  list<string>  $paths */
    public static function forgetFiles(array $paths): void
    {
        foreach ($paths as $path) {
            // a row that survived (the deletion was rolled back) keeps its file
            if (str_starts_with($path, ToolSecret::DIRECTORY.'/') && ! ToolSecret::where('file_path', $path)->exists()) {
                Storage::disk(ToolSecret::DISK)->delete($path);
            }
        }
    }

    /**
     * A person's links for "My links": the ones that can still be opened first, each group newest first. State and
     * settings, never the payload or anything of the key. $limit null = all of them (the personal data export).
     *
     * @return list<array<string, mixed>>
     */
    public static function listFor(User $user, ?int $limit = 300): array
    {
        return ToolSecret::where('user_id', $user->id)
            // never the payload (up to ~85 KB a row), and nothing present() does not read
            ->select(self::LIST_COLUMNS)
            // links that can still be opened first: they count against the person's limit and must stay deletable here
            ->orderByRaw('ended_at is not null')->latest('id')
            ->when($limit !== null, fn ($query) => $query->limit($limit))
            ->get()
            ->map(fn (ToolSecret $secret) => self::present($secret))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(ToolSecret $secret): array
    {
        $state = $secret->state();
        $open = in_array($state, ['waiting', 'opened'], true);
        try {
            $recipient = $open ? $secret->recipient_email : null;
        } catch (DecryptException) {
            $recipient = null;
        }

        return [
            'uuid' => $secret->uuid,
            'label' => $secret->label,
            'state' => $state,
            'opens_count' => $secret->opens_count,
            'max_opens' => $secret->max_opens,
            'has_file' => $secret->has_file,
            'has_passphrase' => $secret->kdf_iterations !== null,
            'recipient' => $recipient,
            'notify_on_open' => $secret->notify_on_open,
            'created_at' => $secret->created_at?->toIso8601String(),
            'expires_at' => $secret->expires_at?->toIso8601String(),
            'last_opened_at' => $secret->last_opened_at?->toIso8601String(),
            'ended_at' => $secret->ended_at?->toIso8601String(),
            'can_delete' => $open,
        ];
    }

    // ── on the locked row ───────────────────────────────────────────────────────────────────

    /** The row behind an id, locked, if it can still be opened. An expired one loses its payload right here. */
    private static function locked(#[SensitiveParameter] string $id): ?ToolSecret
    {
        $secret = ToolSecret::where('token_hash', self::hashId($id))->lockForUpdate()->first();
        if (! $secret || $secret->ended_at !== null) {
            return null;
        }
        if (! $secret->expires_at->isFuture()) {
            self::end($secret, ToolSecret::EXPIRED);

            return null;
        }

        return $secret;
    }

    private static function hasAccess(ToolSecret $secret, #[SensitiveParameter] mixed $access): bool
    {
        return is_string($access) && preg_match(self::VALUE_PATTERN, $access) === 1
            && hash_equals((string) $secret->access_hash, hash('sha256', $access));
    }

    /** Is the secret only for one email address? (The raw column: no need to decrypt it to know.) */
    private static function restricted(ToolSecret $secret): bool
    {
        return $secret->getRawOriginal('recipient_email') !== null;
    }

    /** Null when the code is right; otherwise why not. A wrong try is counted on the locked row. */
    private static function checkCode(ToolSecret $secret, #[SensitiveParameter] mixed $code): ?SecretReveal
    {
        if ($secret->code_hash === null) {
            return SecretReveal::failed(SecretReveal::CODE_REQUIRED);
        }
        if ($secret->code_expires_at === null || ! $secret->code_expires_at->isFuture()) {
            $secret->forceFill(['code_hash' => null, 'code_expires_at' => null, 'code_attempts' => 0])->save();

            return SecretReveal::failed(SecretReveal::CODE_EXPIRED);
        }
        if (! is_string($code) || preg_match('/^\d{6}$/', $code) !== 1) {
            return SecretReveal::failed(SecretReveal::CODE_REQUIRED);
        }
        if (hash_equals((string) $secret->code_hash, self::hashCode($secret, $code))) {
            return null;
        }

        $left = (int) config('tools.secrets.code_max_attempts') - ($secret->code_attempts + 1);
        if ($left <= 0) {
            $secret->forceFill(['code_hash' => null, 'code_expires_at' => null, 'code_attempts' => 0])->save();

            return SecretReveal::failed(SecretReveal::CODE_SPENT, 0);
        }
        $secret->forceFill(['code_attempts' => $secret->code_attempts + 1])->save();

        return SecretReveal::failed(SecretReveal::CODE_WRONG, $left);
    }

    /** Null when the passphrase proof is right. The last wrong attempt destroys the secret. */
    private static function checkProof(ToolSecret $secret, #[SensitiveParameter] mixed $proof): ?SecretReveal
    {
        if (! is_string($proof) || preg_match(self::VALUE_PATTERN, $proof) !== 1) {
            return SecretReveal::failed(SecretReveal::PASSPHRASE_REQUIRED);
        }
        if (hash_equals((string) $secret->proof_hash, hash('sha256', $proof))) {
            return null;
        }

        $left = (int) config('tools.secrets.max_passphrase_attempts') - ($secret->passphrase_attempts + 1);
        if ($left <= 0) {
            $secret->passphrase_attempts = $secret->passphrase_attempts + 1;
            self::end($secret, ToolSecret::WRONG_PASSPHRASE);

            return SecretReveal::failed(SecretReveal::DESTROYED, 0);
        }
        $secret->forceFill(['passphrase_attempts' => $secret->passphrase_attempts + 1])->save();

        return SecretReveal::failed(SecretReveal::PASSPHRASE_WRONG, $left);
    }

    /**
     * End a secret on its locked row: the payload, the hashes and the address go now; the file once the
     * transaction is through (or, with $deleteFile false, its path is returned to the caller, who still has
     * to send the file and then deletes it).
     */
    private static function end(ToolSecret $secret, string $reason, bool $deleteFile = true): ?string
    {
        $path = $secret->file_path;

        $secret->forceFill([
            'payload' => null,
            'payload_bytes' => 0,
            'file_path' => null,
            'file_bytes' => 0,
            'proof_hash' => null,
            'recipient_email' => null,
            'code_hash' => null,
            'code_expires_at' => null,
            'code_attempts' => 0,
            'ended_at' => now(),
            'ended_reason' => $reason,
        ])->save();

        if ($path !== null && $deleteFile) {
            DB::afterCommit(fn () => Storage::disk(ToolSecret::DISK)->delete($path));

            return null;
        }

        return $path;
    }

    private static function hashCode(ToolSecret $secret, #[SensitiveParameter] string $code): string
    {
        // keyed with APP_KEY: six digits hashed plainly could be guessed back from a copy of the database
        return hash_hmac('sha256', $secret->id.':'.$code, (string) config('app.key'));
    }

    private static function size(int $bytes): string
    {
        return Number::fileSize($bytes, maxPrecision: 1);
    }
}
