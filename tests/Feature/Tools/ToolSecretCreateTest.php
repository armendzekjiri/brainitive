<?php

namespace Tests\Feature\Tools;

use App\Models\ToolSecret;
use App\Models\User;
use App\Support\Legal\Analytics;
use App\Support\Sidebar\SidebarPreferences;
use App\Support\Tools\ToolSecrets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

/** Tools → one-time secret: the Tools page and creating a secret link (limits, caps, what is stored). */
class ToolSecretCreateTest extends ToolSecretsTestCase
{
    public function test_the_tools_pages_open_for_a_signed_in_person_without_any_workspace(): void
    {
        $this->assertSame(0, $this->creator->workspaces()->count());

        $this->actingAs($this->creator)->get(route('tools.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Tools/Index'));
        $this->actingAs($this->creator)->get(route('tools.secrets.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Tools/Secrets')
                ->where('links', [])
                ->where('limits.textChars', 10000)->where('limits.fileKb', 25600)->where('limits.maxOpens', 10)->where('limits.keepDays', 30)
                ->where('expiryOptions', ['1h', '1d', '7d', '30d', '90d'])->where('defaultExpiry', '7d'));
        // no workspace and no project anywhere in the addresses
        $this->assertSame('/tools', parse_url(route('tools.index'), PHP_URL_PATH));
        $this->assertSame('/tools/secrets', parse_url(route('tools.secrets.index'), PHP_URL_PATH));
    }

    public function test_guests_and_unverified_accounts_cannot_use_tools(): void
    {
        $this->get(route('tools.index'))->assertRedirect(route('login'));
        $this->get(route('tools.secrets.index'))->assertRedirect(route('login'));
        $this->post(route('tools.secrets.store'), $this->input())->assertRedirect(route('login'));
        $this->postJson(route('tools.secrets.store'), $this->input())->assertUnauthorized();
        $this->assertSame(0, ToolSecret::count());

        config(['app.require_email_verification' => true]);
        $unverified = User::factory()->unverified()->create();
        $this->actingAs($unverified)->postJson(route('tools.secrets.store'), $this->input())->assertForbidden();
        $this->assertSame(0, ToolSecret::count());
    }

    public function test_tools_is_a_sidebar_entry_only_the_web_app_has(): void
    {
        $this->assertContains('tools', SidebarPreferences::NAV);
        $this->assertContains('tools', SidebarPreferences::NAV_WEB_ONLY);
    }

    public function test_no_analytics_where_secrets_are_typed_or_opened(): void
    {
        config(['legal.analytics.hosts' => ['localhost'], 'legal.analytics.script' => 'https://stats.example/script.js', 'legal.analytics.website_id' => 'abc']);

        $this->assertTrue(Analytics::enabledFor(Request::create('http://localhost/pricing')));
        foreach (['/tools', '/tools/secrets', '/s/'.ToolSecrets::newId()] as $path) {
            $this->assertFalse(Analytics::enabledFor(Request::create('http://localhost'.$path)), $path);
        }
    }

    public function test_a_secret_is_stored_as_ciphertext_with_hashes_and_never_the_link_id(): void
    {
        $payload = self::ciphertext(300);
        $this->travelTo('2026-12-23 10:00:00');

        $response = $this->store(['payload' => $payload, 'label' => '  Database password for Sam  ', 'max_opens' => 3, 'expires_in' => '1d', 'notify' => '1'])
            ->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('link.label', 'Database password for Sam')
            ->assertJsonPath('link.state', 'waiting')
            ->assertJsonPath('link.opens_count', 0)
            ->assertJsonPath('link.max_opens', 3)
            ->assertJsonPath('link.has_passphrase', false)
            ->assertJsonPath('link.has_file', false)
            ->assertJsonPath('link.recipient', null)
            ->assertJsonPath('link.notify_on_open', true)
            ->assertJsonPath('link.can_delete', true);

        $url = $response->json('url');
        $id = basename(parse_url($url, PHP_URL_PATH));
        $this->assertMatchesRegularExpression('#^/s/1-[A-Za-z0-9_-]{32}$#', parse_url($url, PHP_URL_PATH));
        $this->assertTrue(ToolSecrets::validId($id));
        // the answer holds the link without a key, and nothing the browser sent
        $this->assertStringNotContainsString($payload, $response->getContent());
        $this->assertStringNotContainsString(self::value('access'), $response->getContent());

        $secret = ToolSecret::sole();
        $this->assertSame($this->creator->id, $secret->user_id);
        $this->assertSame(hash('sha256', $id), $secret->token_hash);
        $this->assertSame(hash('sha256', self::value('access')), $secret->access_hash);
        $this->assertSame($payload, $secret->payload);
        $this->assertSame(strlen($payload), $secret->payload_bytes);
        $this->assertNull($secret->proof_hash);
        $this->assertNull($secret->kdf_iterations);
        $this->assertNull($secret->file_path);
        $this->assertTrue($secret->expires_at->equalTo(now()->addDay()));
        // the id is in no column: only its hash
        $this->assertStringNotContainsString($id, json_encode(DB::table('tool_secrets')->first()));
        // and a serialized model gives nothing away
        $this->assertSame([], array_intersect(array_keys($secret->toArray()), ['token_hash', 'payload', 'file_path', 'salt', 'access_hash', 'proof_hash', 'recipient_email', 'code_hash']));
    }

    public function test_every_link_gets_its_own_long_random_id(): void
    {
        [$a] = $this->secret();
        [$b] = $this->secret();

        $this->assertNotSame($a, $b);
        // 24 random bytes = 192 bits behind the "1-" format prefix
        $this->assertSame(24, strlen(base64_decode(strtr(substr($a, 2), '-_', '+/'))));
    }

    public function test_a_passphrase_stores_only_a_hash_of_the_proof_and_the_address_is_encrypted(): void
    {
        [, $secret] = $this->secret(['proof' => self::value('proof'), 'kdf_iterations' => 600000, 'recipient_email' => 'Sam.Rivera@Example.com']);

        $this->assertSame(hash('sha256', self::value('proof')), $secret->proof_hash);
        $this->assertSame(600000, $secret->kdf_iterations);
        $this->assertSame('sam.rivera@example.com', $secret->recipient_email);

        $raw = DB::table('tool_secrets')->first();
        $this->assertStringNotContainsString('example.com', (string) $raw->recipient_email);
        $this->assertStringNotContainsString(self::value('proof'), json_encode($raw));
        $this->assertStringNotContainsString(self::value('access'), json_encode($raw));
    }

    public function test_the_encrypted_file_is_stored_privately_under_a_server_made_name(): void
    {
        $content = random_bytes(4096);

        [, $secret] = $this->secret(['file' => $this->blob($content, '../../evil.php')]);

        $this->assertTrue($secret->has_file);
        $this->assertSame(4096, $secret->file_bytes);
        $this->assertMatchesRegularExpression('#^tool-secrets/[0-9a-f-]{36}\.bin$#', $secret->file_path);
        $this->assertSame([$secret->file_path], $this->storedFiles());
        $this->assertSame($content, Storage::disk('local')->get($secret->file_path));
        // nothing of it on the public disk, nothing of the client's name anywhere
        Storage::fake('public');
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertStringNotContainsString('evil', json_encode(DB::table('tool_secrets')->first()));
    }

    public function test_validation_rejects_bad_input_with_json_and_without_echoing_or_flashing_it(): void
    {
        $bad = [
            'payload missing' => [['payload' => ''], 'payload'],
            'payload not base64url' => [['payload' => 'not base64 +/='], 'payload'],
            'salt of the wrong length' => [['salt' => 'abc'], 'salt'],
            'access missing' => [['access' => null], 'access'],
            'access of the wrong length' => [['access' => 'short'], 'access'],
            'proof of the wrong length' => [['proof' => 'short', 'kdf_iterations' => 600000], 'proof'],
            'proof without iterations' => [['proof' => self::value('proof')], 'kdf_iterations'],
            'too few iterations' => [['proof' => self::value('proof'), 'kdf_iterations' => 1000], 'kdf_iterations'],
            'absurd iterations' => [['proof' => self::value('proof'), 'kdf_iterations' => 50000000], 'kdf_iterations'],
            'no opens' => [['max_opens' => 0], 'max_opens'],
            'too many opens' => [['max_opens' => 11], 'max_opens'],
            'an expiry that is not offered' => [['expires_in' => '365d'], 'expires_in'],
            'no expiry' => [['expires_in' => null], 'expires_in'],
            'not an address' => [['recipient_email' => 'sam'], 'recipient_email'],
            'two addresses' => [['recipient_email' => 'a@example.com, b@example.com'], 'recipient_email'],
            'a label that is too long' => [['label' => str_repeat('x', 121)], 'label'],
        ];

        foreach ($bad as $case => [$overrides, $field]) {
            // sent like a plain form (Accept: text/html): still JSON, never a redirect that would flash the input
            $response = $this->store($overrides)->assertStatus(422)->assertJsonValidationErrors($field);
            $response->assertSessionMissing('_old_input');
            $response->assertSessionMissing('errors');
            foreach ($overrides as $value) {
                if (is_string($value) && strlen($value) > 12) {
                    $this->assertStringNotContainsString($value, $response->getContent(), $case);
                }
            }
        }
        $this->assertSame(0, ToolSecret::count());
        $this->assertSame([], $this->storedFiles());
    }

    public function test_the_size_limits_are_enforced_on_the_server(): void
    {
        // text: 10 000 characters → at most 10 000 × 6 + 4096 bytes of ciphertext, in base64url
        $limit = ToolSecrets::payloadLimit();
        $this->assertSame((int) ceil((10000 * 6 + 4096) * 4 / 3), $limit);
        $this->store(['payload' => str_repeat('A', $limit)])->assertCreated();
        $this->store(['payload' => str_repeat('A', $limit + 1)])->assertStatus(422)->assertJsonValidationErrors('payload')
            ->assertJsonPath('errors.payload.0', 'The secret is too long.');

        // file: the configured size plus the 29 bytes encryption adds
        config(['tools.secrets.max_file_kb' => 2]);
        $this->assertSame(2 * 1024 + 29, ToolSecrets::fileLimit());
        $this->store(['file' => $this->blob(str_repeat('x', 2 * 1024 + 29))])->assertCreated();
        $this->store(['file' => $this->blob(str_repeat('x', 2 * 1024 + 30))])->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'The file is larger than 2 KB.');
        // an "encrypted file" shorter than the encryption overhead cannot be one
        $this->store(['file' => $this->blob('tiny')])->assertStatus(422)->assertJsonValidationErrors('file');

        $this->assertSame(2, ToolSecret::count());
        $this->assertCount(1, $this->storedFiles());
    }

    public function test_a_person_can_hold_only_so_many_links_that_still_have_a_payload(): void
    {
        config(['tools.secrets.max_active' => 2]);
        [, $first] = $this->secret();
        $this->secret();

        $this->store()->assertStatus(422)->assertJsonValidationErrors('limit');
        // someone else's limit is their own
        $this->store([], $this->other)->assertCreated();

        // a link that ended makes room again …
        ToolSecrets::destroy($first);
        $this->store()->assertCreated();
        $this->store()->assertStatus(422);

        // … and so does one that expired, even before the clean-up ran
        $this->travel(8)->days();
        $this->store()->assertCreated();
        $this->assertSame(1, ToolSecret::where('user_id', $this->creator->id)->whereNotNull('payload')->count());
    }

    public function test_a_person_can_hold_only_so_many_bytes_of_payload(): void
    {
        config(['tools.secrets.max_active_bytes' => 5000]);
        $this->store(['payload' => str_repeat('A', 1000), 'file' => $this->blob(str_repeat('x', 3000))])->assertCreated();

        $response = $this->store(['payload' => str_repeat('A', 1001)])->assertStatus(422)->assertJsonValidationErrors('limit');
        $this->assertStringContainsString('limit', $response->json('message'));
        // the refused upload left no file behind
        $this->store(['payload' => str_repeat('A', 100), 'file' => $this->blob(str_repeat('x', 2000))])->assertStatus(422);
        $this->assertCount(1, $this->storedFiles());

        $this->store(['payload' => str_repeat('A', 1000)])->assertCreated();
    }

    public function test_the_routes_are_named_throttled_with_their_own_counters_and_do_not_shadow_share_links(): void
    {
        $middleware = fn (string $name) => Route::getRoutes()->getByName($name)->gatherMiddleware();

        $this->assertContains('throttle:30,1,tools.secrets.store', $middleware('tools.secrets.store'));
        $this->assertContains('throttle:60,1,tools.secrets.open', $middleware('tools.secrets.open'));
        $this->assertContains('throttle:6,1,tools.secrets.code', $middleware('tools.secrets.code'));
        $this->assertContains('throttle:12,1,tools.secrets.reveal', $middleware('tools.secrets.reveal'));
        foreach (['tools.index', 'tools.secrets.index', 'tools.secrets.store', 'tools.secrets.destroy'] as $name) {
            $this->assertContains('auth', $middleware($name), $name);
            $this->assertContains('verified', $middleware($name), $name);
        }

        // /s/ is also the doc / issue share link: each address reaches its own route
        $match = fn (string $path) => Route::getRoutes()->match(request()->create($path))->getName();
        $this->assertSame('tools.secrets.open', $match('/s/'.ToolSecrets::newId()));
        $this->assertSame('share.show', $match('/s/'.str_repeat('a', 40)));
        $this->assertSame('share.show', $match('/s/'.str_repeat('Z9', 16)));
        for ($i = 0; $i < 200; $i++) {
            $this->assertDoesNotMatchRegularExpression('/^[A-Za-z0-9]{20,64}$/', ToolSecrets::newId());
        }
    }
}
