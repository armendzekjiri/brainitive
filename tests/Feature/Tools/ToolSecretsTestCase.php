<?php

namespace Tests\Feature\Tools;

use App\Models\ToolSecret;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * One-time secret links (Tools, v1.56.0). The server never decrypts anything, so these tests send made-up
 * "ciphertext": random base64url for the payload, and 43-character values where the browser would send the
 * access value and the passphrase proof (the real ones are checked in tests/js/secrets-crypto.test.mjs).
 * The private disk is faked.
 */
abstract class ToolSecretsTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $creator;

    protected User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(ToolSecret::DISK);

        $this->creator = User::factory()->create(['name' => 'Cleo Creator', 'email' => 'cleo@example.com']);
        $this->other = User::factory()->create(['name' => 'Otto Other']);
    }

    /** A 32-byte value as the browser sends it (43 base64url characters), the same for the same seed. */
    protected static function value(string $seed): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $seed, true)), '+/', '-_'), '=');
    }

    protected static function ciphertext(int $bytes = 120): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /** The fields of a valid "create" request. */
    protected function input(array $overrides = []): array
    {
        return array_merge([
            'payload' => self::ciphertext(),
            'salt' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            'access' => self::value('access'),
            'expires_in' => '7d',
            'max_opens' => 1,
        ], $overrides);
    }

    protected function store(array $overrides = [], ?User $as = null): TestResponse
    {
        $response = $this->actingAs($as ?? $this->creator)->post(route('tools.secrets.store'), $this->input($overrides), ['Accept' => 'text/html']);
        $this->signOut();

        return $response;
    }

    /**
     * Create a secret through the HTTP endpoint and sign out again. Returns the link's id and the row.
     *
     * @return array{0: string, 1: ToolSecret}
     */
    protected function secret(array $overrides = [], ?User $as = null): array
    {
        $response = $this->store($overrides, $as)->assertCreated();
        $id = basename((string) parse_url($response->json('url'), PHP_URL_PATH));

        return [$id, ToolSecret::where('uuid', $response->json('link.uuid'))->firstOrFail()];
    }

    /** The recipient has no account: forget who created the secret. */
    protected function signOut(): void
    {
        $this->app['auth']->forgetGuards();
    }

    protected function reveal(string $id, array $data = []): TestResponse
    {
        return $this->postJson(route('tools.secrets.reveal', ['id' => $id]), array_merge(['access' => self::value('access')], $data));
    }

    protected function askCode(string $id, array $data = []): TestResponse
    {
        return $this->postJson(route('tools.secrets.code', ['id' => $id]), array_merge(['access' => self::value('access')], $data));
    }

    /**
     * Split a reveal answer: uint32 header length ‖ header JSON ‖ encrypted file.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    protected function envelope(TestResponse $response): array
    {
        $response->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $body = $response->streamedContent();
        $length = unpack('N', substr($body, 0, 4))[1];
        $this->assertSame((int) $response->headers->get('Content-Length'), strlen($body));

        return [json_decode(substr($body, 4, $length), true, flags: JSON_THROW_ON_ERROR), substr($body, 4 + $length)];
    }

    /** An "encrypted file" as the browser uploads it: opaque bytes under a name the server must ignore. */
    protected function blob(string $content, string $name = 'salary.pdf.php'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /** @return list<string> */
    protected function storedFiles(): array
    {
        return Storage::disk(ToolSecret::DISK)->files(ToolSecret::DIRECTORY);
    }
}
