<?php

namespace Tests\Feature\Tools;

use App\Models\ToolSecret;
use App\Models\User;
use App\Notifications\Channels\MobilePushChannel;
use App\Notifications\NotificationCatalog;
use App\Notifications\ToolSecretOpenedNotification;
use App\Support\Admin\UserDeletion;
use App\Support\Mail\EmailPreviews;
use App\Support\Privacy\PersonalDataArchive;
use App\Support\Tools\ToolSecrets;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia;
use NotificationChannels\WebPush\WebPushChannel;
use ZipArchive;

/**
 * Tools → one-time secret, the creator's side after creating: "My links", "Delete now", the notification when
 * a link is opened, the clean-up command, and what is left when an account goes.
 */
class ToolSecretLinksTest extends ToolSecretsTestCase
{
    public function test_my_links_shows_only_ones_own_with_their_state_and_never_content_or_key(): void
    {
        $this->travelTo('2026-12-23 10:00:00');
        [$openedId, $opened] = $this->secret(['label' => 'Opened once', 'max_opens' => 3, 'proof' => self::value('proof'), 'kdf_iterations' => 600000]);
        $this->reveal($openedId, ['proof' => self::value('proof')])->assertOk();
        [$usedId] = $this->secret(['label' => 'Used up']);
        $this->reveal($usedId)->assertOk();
        [, $deleted] = $this->secret(['label' => 'Deleted']);
        ToolSecrets::destroy($deleted);
        [$destroyedId] = $this->secret(['label' => 'Destroyed', 'proof' => self::value('proof'), 'kdf_iterations' => 600000]);
        foreach (range(1, 5) as $i) {
            $this->reveal($destroyedId, ['proof' => self::value('wrong')]);
        }
        $this->secret(['label' => 'Expired', 'expires_in' => '1h']);
        $this->travel(2)->hours();
        [, $waiting] = $this->secret(['label' => 'Waiting', 'recipient_email' => 'sam@example.com', 'file' => $this->blob(random_bytes(100))]);
        $this->secret(['label' => 'Someone else’s'], $this->other);

        $response = $this->actingAs($this->creator)->get(route('tools.secrets.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Tools/Secrets')
                ->has('links', 6)
                // what can still be opened first, each group newest first
                ->where('links.0.label', 'Waiting')->where('links.0.state', 'waiting')->where('links.0.can_delete', true)
                ->where('links.0.recipient', 'sam@example.com')->where('links.0.has_file', true)->where('links.0.has_passphrase', false)
                ->where('links.0.uuid', $waiting->uuid)->where('links.0.opens_count', 0)
                ->where('links.1.label', 'Opened once')->where('links.1.state', 'opened')->where('links.1.opens_count', 1)->where('links.1.max_opens', 3)
                ->where('links.1.has_passphrase', true)->where('links.1.can_delete', true)
                ->where('links.1.last_opened_at', '2026-12-23T10:00:00+00:00')
                ->where('links.2.label', 'Expired')->where('links.2.state', 'expired')->where('links.2.can_delete', false)
                ->where('links.3.label', 'Destroyed')->where('links.3.state', 'wrong_passphrase')->where('links.3.can_delete', false)
                ->where('links.4.label', 'Deleted')->where('links.4.state', 'deleted')->where('links.4.can_delete', false)
                ->where('links.5.label', 'Used up')->where('links.5.state', 'used_up')->where('links.5.opens_count', 1));

        // exactly these fields per link: no payload, no hash, no id, no path
        $links = $response->viewData('page')['props']['links'];
        $this->assertSame(
            ['uuid', 'label', 'state', 'opens_count', 'max_opens', 'has_file', 'has_passphrase', 'recipient', 'notify_on_open', 'created_at', 'expires_at', 'last_opened_at', 'ended_at', 'can_delete'],
            array_keys($links[0]),
        );
        $html = $response->getContent();
        foreach ([$opened->payload, $waiting->payload, $opened->token_hash, $opened->access_hash, $opened->salt, $openedId, $waiting->file_path, 'Someone else'] as $never) {
            $this->assertStringNotContainsString($never, $html);
        }

        $this->actingAs($this->other)->get(route('tools.secrets.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('links', 1)->where('links.0.label', 'Someone else’s'));
    }

    public function test_links_that_can_still_be_opened_never_fall_off_the_list_and_the_list_never_loads_a_payload(): void
    {
        [, $old] = $this->secret(['label' => 'Old but alive', 'expires_in' => '90d']);
        ToolSecret::factory()->count(5)->ended(ToolSecret::USED_UP)->create(['user_id' => $this->creator->id]);

        $listed = ToolSecrets::listFor($this->creator, 3);

        $this->assertCount(3, $listed);
        $this->assertSame($old->uuid, $listed[0]['uuid']);

        DB::enableQueryLog();
        ToolSecrets::listFor($this->creator);
        $sql = implode(' ', array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $this->assertStringNotContainsString('*', $sql);
        $this->assertStringNotContainsString('payload', $sql);
        $this->assertStringNotContainsString('_hash', $sql);
    }

    public function test_delete_now_ends_a_link_at_once_with_its_payload_and_file(): void
    {
        [$id, $secret] = $this->secret(['file' => $this->blob(random_bytes(300)), 'recipient_email' => 'sam@example.com']);
        $path = $secret->file_path;

        $this->actingAs($this->creator)->from(route('tools.secrets.index'))->delete(route('tools.secrets.destroy', $secret->uuid))
            ->assertRedirect(route('tools.secrets.index'))->assertSessionHas('success');
        $this->signOut();

        $secret->refresh();
        $this->assertSame(ToolSecret::DELETED, $secret->state());
        $this->assertNull($secret->payload);
        $this->assertNull($secret->file_path);
        $this->assertNull($secret->getRawOriginal('recipient_email'));
        Storage::disk('local')->assertMissing($path);
        $this->reveal($id)->assertNotFound();
        $this->get(route('tools.secrets.open', ['id' => $id]))->assertNotFound();

        // deleting again changes nothing (the reason stays)
        $this->actingAs($this->creator)->delete(route('tools.secrets.destroy', $secret->uuid))->assertRedirect();
        $this->assertSame(ToolSecret::DELETED, $secret->fresh()->ended_reason);
    }

    public function test_only_the_creator_can_delete_a_link_and_others_cannot_tell_it_exists(): void
    {
        [$id, $secret] = $this->secret();

        $this->actingAs($this->other)->delete(route('tools.secrets.destroy', $secret->uuid))->assertNotFound();
        $this->actingAs($this->other)->delete(route('tools.secrets.destroy', '00000000-0000-4000-8000-000000000000'))->assertNotFound();
        $this->actingAs($this->other)->delete('/tools/secrets/not-a-uuid')->assertNotFound();
        $this->signOut();
        $this->delete(route('tools.secrets.destroy', $secret->uuid))->assertRedirect(route('login'));

        $this->assertSame('waiting', $secret->fresh()->state());
        $this->reveal($id)->assertOk();

        $this->assertTrue($this->creator->can('delete', $secret));
        $this->assertTrue($this->creator->can('view', $secret));
        $this->assertFalse($this->other->can('delete', $secret));
        $this->assertFalse($this->other->can('view', $secret));
    }

    public function test_the_creator_is_told_when_a_link_is_opened_if_they_asked_for_it(): void
    {
        Notification::fake();
        $this->travelTo('2026-12-23 13:05:00');
        $this->creator->update(['timezone' => 'Europe/Berlin']);
        [$id, $secret] = $this->secret(['label' => 'Database password for Sam', 'max_opens' => 2, 'notify' => '1']);
        [$quiet] = $this->secret(['label' => 'Not asked']);

        $this->reveal($quiet)->assertOk();
        Notification::assertNothingSent();

        $this->reveal($id)->assertOk();
        Notification::assertSentToTimes($this->creator, ToolSecretOpenedNotification::class, 1);
        Notification::assertSentTo($this->creator, function (ToolSecretOpenedNotification $notification) use ($secret) {
            $data = $notification->toDatabase($this->creator);
            $this->assertSame(['type', 'title', 'body', 'url', 'actor_name', 'actor_avatar', 'project_name', 'subject_key'], array_keys($data));
            $this->assertSame('tool_secret_opened', $data['type']);
            $this->assertSame('Your secret link “Database password for Sam” was opened', $data['title']);
            // which link and when (in the creator's time zone), never anything about the content
            $this->assertSame('Opened on Dec 23, 2026 at 14:05 (Europe/Berlin), open 1 of 2. It can be opened 1 more time.', $data['body']);
            $this->assertSame(route('tools.secrets.index'), $data['url']);
            $this->assertNull($data['actor_name']);
            $this->assertStringNotContainsString($secret->payload, json_encode([$data, (array) $notification]));

            return true;
        });

        $this->reveal($id)->assertOk();
        Notification::assertSentToTimes($this->creator, ToolSecretOpenedNotification::class, 2);
        Notification::assertSentTo($this->creator, fn (ToolSecretOpenedNotification $n) => str_ends_with($n->toDatabase($this->creator)['body'], 'open 2 of 2. It is used up now and its content is deleted.'));
        // a failed attempt tells nobody
        $this->reveal($id)->assertNotFound();
        Notification::assertSentToTimes($this->creator, ToolSecretOpenedNotification::class, 2);
    }

    public function test_the_creator_opening_their_own_link_is_not_notified_and_a_wrong_passphrase_notifies_nobody(): void
    {
        Notification::fake();
        [$id] = $this->secret(['max_opens' => 2, 'notify' => '1', 'proof' => self::value('proof'), 'kdf_iterations' => 600000]);

        $this->reveal($id, ['proof' => self::value('wrong')])->assertStatus(422);
        $this->actingAs($this->creator)->postJson(route('tools.secrets.reveal', ['id' => $id]), ['access' => self::value('access'), 'proof' => self::value('proof')])->assertOk();
        Notification::assertNothingSent();

        // another signed-in person is "someone opened it"
        $this->actingAs($this->other)->postJson(route('tools.secrets.reveal', ['id' => $id]), ['access' => self::value('access'), 'proof' => self::value('proof')])->assertOk();
        Notification::assertSentToTimes($this->creator, ToolSecretOpenedNotification::class, 1);
        Notification::assertNotSentTo($this->other, ToolSecretOpenedNotification::class);
    }

    public function test_the_notification_is_a_catalog_type_that_follows_the_persons_channel_choice(): void
    {
        $notification = new ToolSecretOpenedNotification(null, '2026-12-22T09:30:00+00:00', 1, 1, '2026-12-23T13:05:00+00:00');

        $this->assertInstanceOf(ShouldQueue::class, $notification);
        $this->assertSame('tools', NotificationCatalog::category('tool_secret_opened'));
        $this->assertArrayHasKey('tools', NotificationCatalog::CATEGORIES);
        // no label: the link is named by when it was made
        $this->assertSame('Your secret link from Dec 22, 2026 at 09:30 was opened', $notification->toDatabase($this->creator)['title']);

        // defaults of the category: in-app, push and email
        $this->assertSame(['database', WebPushChannel::class, MobilePushChannel::class, 'mail'], $notification->via($this->creator));
        $this->creator->update(['notification_preferences' => ['tools' => ['in_app' => true, 'push' => false, 'email' => false]]]);
        $this->assertSame(['database'], $notification->via($this->creator->fresh()));
        $this->creator->update(['notification_preferences' => ['tools' => ['in_app' => false, 'push' => false, 'email' => false]]]);
        $this->assertSame([], $notification->via($this->creator->fresh()));

        // the branded member mail, with its preview entry
        $mail = EmailPreviews::render('tool-secret-opened');
        $this->assertStringContainsString('Database password for Sam', $mail['subject']);
        $this->assertStringContainsString('email is on for “Tools”', $mail['html']);
        $this->assertStringContainsString(route('tools.secrets.index'), $mail['html']);
    }

    /** The same checks Tests\Feature\Mail\EmailTemplatesTest runs on every entry of EmailPreviews, for the two of this tool. */
    public function test_both_emails_pass_the_checks_of_the_branded_layout(): void
    {
        config(['app.url' => 'https://brainitive.test', 'app.name' => 'Laravel']);
        URL::forceRootUrl('https://brainitive.test');
        URL::forceScheme('https');

        foreach (['tool-secret-opened' => 'member', 'tool-secret-code' => 'guest'] as $key => $group) {
            $this->assertSame($group, collect(EmailPreviews::list())->firstWhere('key', $key)['group']);
            ['subject' => $subject, 'html' => $html, 'text' => $text] = EmailPreviews::render($key);

            $this->assertNotSame('', trim($subject));
            $this->assertStringNotContainsStringIgnoringCase('laravel', $subject.$html.$text, $key);
            $this->assertStringContainsString('data-brand="brainitive"', $html);
            $this->assertStringContainsString('class="preheader"', $html);
            $this->assertStringNotContainsString('Regards,', $html);
            $this->assertStringNotContainsString('Hello!', $html);
            $this->assertSame(2, substr_count($html, '<img '), 'only the two logo variants');
            preg_match_all('/href="([^"]*)"/', $html, $links);
            $this->assertNotEmpty($links[1], $key);
            foreach ($links[1] as $link) {
                $this->assertStringStartsWith('https://', html_entity_decode($link), "{$key}: {$link}");
            }
            if ($group === 'member') {
                $this->assertStringContainsString('href="https://brainitive.test/profile#notifications"', $html);
                $this->assertStringContainsString('Manage notifications: https://brainitive.test/profile#notifications', $text);
            } else {
                $this->assertStringNotContainsString('Manage notifications', $html);
                $this->assertStringNotContainsString('/profile', $html);
            }
            $this->assertStringContainsString('You get this email because', $html);
            $this->assertNotSame('', trim($text));
            $this->assertStringNotContainsString('<table', $text);
            $this->assertStringNotContainsString('<p', $text);
        }
    }

    public function test_the_clean_up_deletes_expired_payloads_old_status_lines_and_stray_files(): void
    {
        [$expiringId, $expiring] = $this->secret(['expires_in' => '1h', 'file' => $this->blob(random_bytes(200))]);
        $expiringPath = $expiring->file_path;
        [, $kept] = $this->secret(['expires_in' => '90d', 'file' => $this->blob(random_bytes(200))]);
        [$usedId, $used] = $this->secret();
        $this->reveal($usedId)->assertOk();
        // files nobody points to: one of a row the database deleted by cascade, one just being uploaded
        Storage::disk('local')->put('tool-secrets/orphan.bin', 'x');

        $this->artisan('tools:prune-secrets')->expectsOutputToContain('Expired: 0 · status lines removed: 0 · stray files deleted: 0')->assertSuccessful();
        Storage::disk('local')->assertExists('tool-secrets/orphan.bin'); // younger than an hour: could be an upload in progress

        $this->travel(61)->minutes();
        $this->artisan('tools:prune-secrets')->expectsOutputToContain('Expired: 1 · status lines removed: 0 · stray files deleted: 1')->assertSuccessful();

        $expiring->refresh();
        $this->assertSame(ToolSecret::EXPIRED, $expiring->ended_reason);
        $this->assertNull($expiring->payload);
        $this->assertNull($expiring->file_path);
        Storage::disk('local')->assertMissing($expiringPath);
        Storage::disk('local')->assertMissing('tool-secrets/orphan.bin');
        Storage::disk('local')->assertExists($kept->file_path);
        $this->assertNotNull($kept->fresh()->payload);
        $this->reveal($expiringId)->assertNotFound();

        // status lines stay 30 days after they ended, then the rows go
        $this->travel(29)->days();
        $this->artisan('tools:prune-secrets')->assertSuccessful();
        $this->assertSame(3, ToolSecret::count());
        $this->travel(2)->days();
        $this->artisan('tools:prune-secrets')->expectsOutputToContain('status lines removed: 2')->assertSuccessful();
        $this->assertSame([$kept->id], ToolSecret::pluck('id')->all());
        $this->assertNull(ToolSecret::find($used->id));
        Storage::disk('local')->assertExists($kept->file_path);
    }

    public function test_the_clean_up_is_scheduled(): void
    {
        $events = collect(Schedule::events())->filter(fn ($event) => str_contains((string) $event->command, 'tools:prune-secrets'));

        $this->assertCount(1, $events);
        $this->assertSame('*/5 * * * *', $events->first()->expression);
    }

    public function test_deleting_the_account_removes_its_secrets_and_leaves_no_file(): void
    {
        [$id, $secret] = $this->secret(['file' => $this->blob(random_bytes(300))]);
        [, $used] = $this->secret(['file' => $this->blob(random_bytes(300))]);
        ToolSecrets::destroy($used);
        [, $others] = $this->secret(['file' => $this->blob(random_bytes(300))], $this->other);
        $this->assertCount(2, $this->storedFiles());

        UserDeletion::delete($this->creator);

        $this->assertSame(0, ToolSecret::where('user_id', $this->creator->id)->count());
        $this->assertNull(User::find($this->creator->id));
        Storage::disk('local')->assertMissing($secret->file_path);
        $this->assertSame([$others->file_path], $this->storedFiles());
        $this->reveal($id)->assertNotFound();
    }

    public function test_rows_that_go_by_database_cascade_leave_no_file_behind_for_long(): void
    {
        [, $secret] = $this->secret(['file' => $this->blob(random_bytes(300))]);
        [, $others] = $this->secret(['file' => $this->blob(random_bytes(300))], $this->other);

        // a delete that runs no model event (the e2e prune command, a database tool)
        DB::table('users')->where('id', $this->creator->id)->delete();
        $this->assertSame(0, ToolSecret::where('user_id', $this->creator->id)->count());
        Storage::disk('local')->assertExists($secret->file_path);

        $this->travel(61)->minutes();
        $this->artisan('tools:prune-secrets')->assertSuccessful();

        Storage::disk('local')->assertMissing($secret->file_path);
        $this->assertSame([$others->file_path], $this->storedFiles());

        // and the helper the account deletion uses: read the files first, forget them afterwards
        $files = ToolSecrets::filesOf([$this->other->id]);
        $this->assertSame([$others->file_path], $files);
        ToolSecrets::forgetFiles($files);
        Storage::disk('local')->assertExists($others->file_path); // its row is still there: kept
        DB::table('users')->where('id', $this->other->id)->delete();
        ToolSecrets::forgetFiles($files);
        $this->assertSame([], $this->storedFiles());
    }

    public function test_the_personal_data_export_lists_the_links_without_their_content(): void
    {
        [$id, $secret] = $this->secret(['label' => 'VPN key', 'max_opens' => 2, 'recipient_email' => 'sam@example.com', 'file' => $this->blob(random_bytes(100))]);
        $this->secret(['label' => 'Not mine'], $this->other);

        $zipPath = Storage::disk('local')->path('data-exports/test/export.zip');
        File::ensureDirectoryExists(dirname($zipPath));
        $counts = PersonalDataArchive::write($this->creator, $zipPath);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath));
        $links = json_decode((string) $zip->getFromName('secret_links.json'), true);
        $readme = (string) $zip->getFromName('README.txt');
        $everything = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $everything .= $zip->getFromIndex($i);
        }
        $zip->close();

        $this->assertSame(1, $counts['secret_links.json']);
        $this->assertCount(1, $links);
        $this->assertSame('VPN key', $links[0]['label']);
        $this->assertSame('waiting', $links[0]['state']);
        $this->assertSame('sam@example.com', $links[0]['recipient']);
        $this->assertSame(2, $links[0]['max_opens']);
        $this->assertTrue($links[0]['has_file']);
        $this->assertStringContainsString('secret_links.json', $readme);
        foreach ([$secret->payload, $secret->token_hash, $secret->access_hash, $secret->file_path, $id, 'Not mine'] as $never) {
            $this->assertStringNotContainsString($never, $everything);
        }
    }

    public function test_deleting_a_row_deletes_its_file(): void
    {
        [, $secret] = $this->secret(['file' => $this->blob(random_bytes(300))]);

        $secret->delete();

        $this->assertSame([], $this->storedFiles());
    }
}
