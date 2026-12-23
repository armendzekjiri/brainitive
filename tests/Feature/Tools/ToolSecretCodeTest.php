<?php

namespace Tests\Feature\Tools;

use App\Models\ToolSecret;
use App\Notifications\ToolSecretCodeNotification;
use App\Support\Mail\EmailPreviews;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;

/**
 * Tools → one-time secret: "only for one email address". The recipient asks for a code, it is mailed to the
 * address the creator named (and nowhere else), and the reveal needs it.
 */
class ToolSecretCodeTest extends ToolSecretsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function restricted(array $overrides = []): array
    {
        return $this->secret($overrides + ['recipient_email' => 'sam@example.com']);
    }

    /** The codes mailed so far, oldest first, each with the address it went to. */
    private function mailed(): array
    {
        $sent = [];
        Notification::assertSentOnDemand(ToolSecretCodeNotification::class, function (ToolSecretCodeNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$sent) {
            $this->assertSame(['mail'], $channels);
            preg_match('/\b(\d{6})\b/', (string) $notification->toMail($notifiable)->headline, $match);
            $sent[] = ['to' => $notifiable->routes['mail'], 'code' => $match[1]];

            return true;
        });

        return $sent;
    }

    private function wrong(string $code): string
    {
        return $code === '000000' ? '111111' : '000000';
    }

    public function test_the_code_goes_only_to_the_stored_address_and_opens_the_secret(): void
    {
        [$id, $secret] = $this->restricted();

        // whatever the request says about an address is ignored
        $this->askCode($id, ['email' => 'mallory@example.net', 'recipient_email' => 'mallory@example.net'])
            ->assertOk()->assertExactJson(['state' => 'sent', 'retry_after' => 60]);

        $mailed = $this->mailed();
        $this->assertCount(1, $mailed);
        $this->assertSame('sam@example.com', $mailed[0]['to']);
        Notification::assertSentOnDemandTimes(ToolSecretCodeNotification::class, 1);

        // only an HMAC of the code is kept
        $secret->refresh();
        $this->assertNotNull($secret->code_hash);
        $this->assertStringNotContainsString($mailed[0]['code'], json_encode(DB::table('tool_secrets')->first()));
        $this->assertNotSame(hash('sha256', $mailed[0]['code']), $secret->code_hash);
        $this->assertTrue($secret->code_expires_at->equalTo($secret->code_sent_at->copy()->addMinutes(10)));

        [$header] = $this->envelope($this->reveal($id, ['code' => $mailed[0]['code']]));
        $this->assertSame($secret->payload, $header['payload']);
        $this->assertSame(ToolSecret::USED_UP, $secret->fresh()->state());
        $this->assertNull($secret->fresh()->getRawOriginal('recipient_email'), 'the address goes with the payload');
    }

    public function test_the_code_mail_is_sent_at_once_and_never_queued(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, new ToolSecretCodeNotification('123456'));

        $mail = EmailPreviews::render('tool-secret-code');
        $this->assertStringContainsString('482913', $mail['html']);
        $this->assertStringContainsString('You get this email because someone shared a secret with this address', $mail['html']);
        $this->assertStringNotContainsString('482913', $mail['subject']);
    }

    public function test_a_reveal_without_a_code_is_refused(): void
    {
        [$id, $secret] = $this->restricted();

        $this->reveal($id)->assertStatus(422)->assertExactJson(['state' => 'code_required', 'attempts_left' => null]);
        $this->reveal($id, ['code' => '123456'])->assertStatus(422)->assertJsonPath('state', 'code_required');

        $this->askCode($id)->assertOk();
        foreach ([null, '', '12345', '1234567', 'abcdef', ['123456']] as $notACode) {
            $this->reveal($id, ['code' => $notACode])->assertStatus(422)->assertJsonPath('state', 'code_required');
        }
        $this->assertSame(0, $secret->fresh()->code_attempts);
        $this->assertSame(0, $secret->fresh()->opens_count);
    }

    public function test_a_wrong_code_is_counted_and_the_fifth_one_spends_the_code_not_the_secret(): void
    {
        [$id, $secret] = $this->restricted();
        $this->askCode($id)->assertOk();
        $code = $this->mailed()[0]['code'];

        foreach ([4, 3, 2, 1] as $left) {
            $this->reveal($id, ['code' => $this->wrong($code)])->assertStatus(422)->assertExactJson(['state' => 'code_wrong', 'attempts_left' => $left]);
        }
        $this->reveal($id, ['code' => $this->wrong($code)])->assertStatus(422)->assertExactJson(['state' => 'code_spent', 'attempts_left' => 0]);
        // the right code no longer works: a new one is needed
        $this->reveal($id, ['code' => $code])->assertStatus(422)->assertJsonPath('state', 'code_required');

        $secret->refresh();
        $this->assertNull($secret->code_hash);
        $this->assertNotNull($secret->payload);
        $this->assertSame('waiting', $secret->state());

        $this->travel(61)->seconds();
        $this->askCode($id)->assertOk();
        $this->reveal($id, ['code' => $this->mailed()[1]['code']])->assertOk();
    }

    public function test_a_code_expires_after_ten_minutes(): void
    {
        [$id, $secret] = $this->restricted();
        $this->askCode($id)->assertOk();
        $code = $this->mailed()[0]['code'];

        $this->travel(11)->minutes();
        $this->reveal($id, ['code' => $code])->assertStatus(422)->assertExactJson(['state' => 'code_expired', 'attempts_left' => null]);

        $this->assertNull($secret->fresh()->code_hash);
        $this->assertSame(0, $secret->fresh()->opens_count);
    }

    public function test_a_new_code_at_most_once_a_minute_and_only_so_many_per_secret(): void
    {
        config(['tools.secrets.max_codes' => 3]);
        [$id, $secret] = $this->restricted(['max_opens' => 5]);

        $this->askCode($id)->assertOk();
        $this->travel(20)->seconds();
        $this->askCode($id)->assertStatus(429)->assertExactJson(['state' => 'wait', 'retry_after' => 40]);
        Notification::assertSentOnDemandTimes(ToolSecretCodeNotification::class, 1);

        $this->travel(41)->seconds();
        $this->askCode($id)->assertOk();
        // the older code is replaced
        [$first, $second] = $this->mailed();
        if ($first['code'] !== $second['code']) {
            $this->reveal($id, ['code' => $first['code']])->assertStatus(422)->assertJsonPath('state', 'code_wrong');
        }

        $this->travel(61)->seconds();
        $this->askCode($id)->assertOk();
        $this->travel(61)->seconds();
        $this->askCode($id)->assertStatus(429)->assertExactJson(['state' => 'exhausted', 'retry_after' => null]);
        Notification::assertSentOnDemandTimes(ToolSecretCodeNotification::class, 3);
        $this->assertSame(3, $secret->fresh()->codes_sent);
    }

    public function test_one_address_gets_only_so_many_code_mails_an_hour_however_many_secrets_name_it(): void
    {
        config(['tools.secrets.code_mails_per_hour' => 2]);
        [$first] = $this->restricted();
        [$second] = $this->restricted(['recipient_email' => 'SAM@example.com'], $this->other);
        [$third, $row] = $this->restricted();
        [$elsewhere] = $this->secret(['recipient_email' => 'kim@example.com']);

        $this->askCode($first)->assertOk();
        $this->askCode($second)->assertOk();
        $this->askCode($third)->assertStatus(429)->assertJsonPath('state', 'limited');
        $this->assertGreaterThan(3000, $this->askCode($third)->json('retry_after'));
        Notification::assertSentOnDemandTimes(ToolSecretCodeNotification::class, 2);
        $this->assertNull($row->fresh()->code_hash);
        $this->assertSame(0, $row->fresh()->codes_sent);

        // another address is not held back, and after the hour this one is free again
        $this->askCode($elsewhere)->assertOk();
        $this->travel(61)->minutes();
        $this->askCode($third)->assertOk();
    }

    public function test_a_code_is_only_sent_to_someone_with_the_whole_link_and_only_when_it_is_needed(): void
    {
        [$id] = $this->restricted();
        $this->askCode($id, ['access' => self::value('another key')])->assertStatus(422)->assertExactJson(['state' => 'key_wrong', 'retry_after' => null]);
        $this->postJson(route('tools.secrets.code', ['id' => $id]), [])->assertStatus(422)->assertJsonPath('state', 'key_wrong');

        [$open] = $this->secret();
        $this->askCode($open)->assertStatus(422)->assertExactJson(['state' => 'not_needed', 'retry_after' => null]);

        Notification::assertNothingSent();
    }

    public function test_each_open_of_a_secret_needs_its_own_code(): void
    {
        [$id] = $this->restricted(['max_opens' => 2]);
        $this->askCode($id)->assertOk();
        $code = $this->mailed()[0]['code'];

        $this->reveal($id, ['code' => $code])->assertOk();
        $this->reveal($id, ['code' => $code])->assertStatus(422)->assertJsonPath('state', 'code_required');
        $this->assertSame(1, ToolSecret::sole()->opens_count);
    }

    public function test_with_a_passphrase_too_the_code_comes_first_and_a_wrong_passphrase_keeps_the_code(): void
    {
        [$id, $secret] = $this->restricted(['proof' => self::value('proof'), 'kdf_iterations' => 600000]);
        $this->askCode($id)->assertOk();
        $code = $this->mailed()[0]['code'];

        // without the mailbox nobody gets to try passphrases
        $this->reveal($id, ['code' => $this->wrong($code), 'proof' => self::value('wrong')])->assertStatus(422)->assertJsonPath('state', 'code_wrong');
        $this->assertSame(0, $secret->fresh()->passphrase_attempts);

        $this->reveal($id, ['code' => $code, 'proof' => self::value('wrong')])->assertStatus(422)->assertExactJson(['state' => 'passphrase_wrong', 'attempts_left' => 4]);
        $this->assertNotNull($secret->fresh()->code_hash);

        $this->reveal($id, ['code' => $code, 'proof' => self::value('proof')])->assertOk();
    }

    public function test_a_mail_that_cannot_be_sent_is_reported_without_the_code_and_can_be_tried_again(): void
    {
        [$id, $secret] = $this->restricted();
        Notification::swap(new class extends NotificationFake
        {
            public function sendNow($notifiables, $notification, ?array $channels = null)
            {
                throw new \RuntimeException('SMTP down');
            }
        });

        $this->askCode($id)->assertStatus(503)->assertExactJson(['state' => 'failed', 'retry_after' => null]);

        $secret->refresh();
        $this->assertNull($secret->code_hash);
        $this->assertNull($secret->code_sent_at, 'no minute to wait after a failure');
        // a mail that never arrived uses up neither the secret's codes nor the address's hour
        $this->assertSame(0, $secret->codes_sent);
        config(['tools.secrets.code_mails_per_hour' => 1, 'tools.secrets.max_codes' => 1]);
        $this->askCode($id)->assertStatus(503);
        $this->askCode($id)->assertStatus(503);
        Notification::fake();
        $this->askCode($id)->assertOk();
        $this->assertSame(1, $secret->fresh()->codes_sent);
    }
}
