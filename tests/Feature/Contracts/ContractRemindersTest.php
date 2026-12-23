<?php

namespace Tests\Feature\Contracts;

use App\Models\Contract;
use App\Notifications\Channels\MobilePushChannel;
use App\Notifications\ContractReminderNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use NotificationChannels\WebPush\WebPushChannel;

/**
 * `app:process-contracts` (v1.56.0): auto-renewing contracts move to their next term, and the person who added a
 * contract is reminded once per term, on their own calendar day.
 */
class ContractRemindersTest extends ContractsTestCase
{
    private function run_(): void
    {
        $this->artisan('app:process-contracts')->assertSuccessful();
    }

    private function endOf(Contract $contract): string
    {
        return $contract->fresh()->end_date->toDateString();
    }

    public function test_auto_renewing_contracts_move_to_the_term_that_runs_today(): void
    {
        $monthly = $this->contract($this->editor, null, ['end_date' => '2026-08-15', 'auto_renews' => true, 'cycle_months' => 1]); // four terms missed
        $monthEnd = $this->contract($this->editor, null, ['end_date' => '2026-08-31', 'auto_renews' => true, 'cycle_months' => 1]);
        $yearly = $this->contract($this->editor, null, ['end_date' => '2024-06-01', 'auto_renews' => true]); // no cycle: yearly
        $yesterday = $this->contract($this->editor, null, ['end_date' => '2026-12-22', 'auto_renews' => true, 'cycle_months' => 3]);
        $today = $this->contract($this->editor, null, ['end_date' => '2026-12-23', 'auto_renews' => true, 'cycle_months' => 12]);
        $future = $this->contract($this->editor, null, ['end_date' => '2027-03-01', 'auto_renews' => true, 'cycle_months' => 12]);
        $cancelled = $this->contract($this->editor, null, ['end_date' => '2026-08-15', 'auto_renews' => true, 'cycle_months' => 1, 'cancelled_at' => '2026-08-01']);
        $fixed = $this->contract($this->editor, null, ['end_date' => '2026-08-15', 'cycle_months' => 1]);
        $open = $this->contract($this->editor, null, ['auto_renews' => true, 'cycle_months' => 1]);
        $orphan = $this->contract($this->editor, $this->collection($this->editor), ['end_date' => '2026-11-30', 'auto_renews' => true, 'cycle_months' => 6]);
        $orphan->forceFill(['created_by' => null])->save();
        $before = $monthly->fresh()->updated_at;
        Carbon::setTestNow('2026-12-23 12:30:00');

        $this->artisan('app:process-contracts')->expectsOutput('Renewed 5 contract(s), sent 0 contract reminder(s).')->assertSuccessful();

        $this->assertSame('2027-01-15', $this->endOf($monthly));
        // counted from the stored day: the last day of the month stays the last day
        $this->assertSame('2026-12-31', $this->endOf($monthEnd));
        $this->assertSame('2027-06-01', $this->endOf($yearly));
        $this->assertSame('2027-03-22', $this->endOf($yesterday));
        $this->assertSame('2027-05-30', $this->endOf($orphan));
        // still running today, in the future, cancelled, not renewing, without a date: left alone
        $this->assertSame(['2026-12-23', '2027-03-01', '2026-08-15', '2026-08-15', null], [$this->endOf($today), $this->endOf($future), $this->endOf($cancelled), $this->endOf($fixed), $open->fresh()->end_date]);
        // only the day changed: nothing else, not even "last changed"
        $this->assertTrue($before->equalTo($monthly->fresh()->updated_at));

        // again: nothing left to do
        $this->artisan('app:process-contracts')->expectsOutput('Renewed 0 contract(s), sent 0 contract reminder(s).')->assertSuccessful();
        $this->assertSame('2027-01-15', $this->endOf($monthly));
    }

    public function test_a_term_is_over_when_the_day_has_passed_where_the_creator_is(): void
    {
        $this->editor->update(['timezone' => 'America/Los_Angeles']);
        $this->colleague->update(['timezone' => 'Pacific/Auckland']);
        $west = $this->contract($this->editor, null, ['end_date' => '2026-12-22', 'auto_renews' => true, 'cycle_months' => 1]);
        $east = $this->contract($this->colleague, null, ['end_date' => '2026-12-22', 'auto_renews' => true, 'cycle_months' => 1]);
        $eastToday = $this->contract($this->colleague, null, ['end_date' => '2026-12-23', 'auto_renews' => true, 'cycle_months' => 1]);

        // 02:00 UTC on the 23rd: still the 22nd in Los Angeles, already the 23rd in Auckland
        Carbon::setTestNow('2026-12-23 02:00:00');
        $this->run_();
        $this->assertSame(['2026-12-22', '2027-01-22', '2026-12-23'], [$this->endOf($west), $this->endOf($east), $this->endOf($eastToday)]);

        // 12:00 UTC: the 24th has begun in Auckland (01:00), the 23rd in Los Angeles (04:00)
        Carbon::setTestNow('2026-12-23 12:00:00');
        $this->run_();
        $this->assertSame(['2027-01-22', '2027-01-22', '2027-01-23'], [$this->endOf($west), $this->endOf($east), $this->endOf($eastToday)]);
    }

    public function test_the_creator_is_reminded_once_per_term_from_eight_in_the_morning_where_they_are(): void
    {
        Notification::fake();
        $this->editor->update(['timezone' => 'Europe/Berlin']);
        // act by 15 Dec (30 days before 14 Jan), reminder 14 days before that: 1 Dec
        $contract = $this->contract($this->editor, null, [
            'name' => 'Hetzner server', 'provider' => 'Hetzner', 'amount' => '12.90', 'cycle_months' => 1,
            'end_date' => '2027-01-14', 'auto_renews' => true, 'notice_days' => 30, 'reminder_days' => 14,
        ]);

        Carbon::setTestNow('2026-11-30 22:00:00'); // 23:00 in Berlin, the day before
        $this->run_();
        Carbon::setTestNow('2026-12-01 06:59:00'); // 07:59 in Berlin: the day, but not yet eight
        $this->run_();
        Notification::assertNothingSent();

        Carbon::setTestNow('2026-12-01 07:10:00'); // 08:10 in Berlin
        $this->artisan('app:process-contracts')->expectsOutput('Renewed 0 contract(s), sent 1 contract reminder(s).')->assertSuccessful();
        Notification::assertSentToTimes($this->editor, ContractReminderNotification::class, 1);
        Notification::assertSentTo($this->editor, ContractReminderNotification::class, function (ContractReminderNotification $notification, array $channels) use ($contract) {
            $data = $notification->toDatabase($this->editor);

            return $data === [
                'type' => 'contract_reminder',
                'title' => '“Hetzner server” renews on 14 Jan 2027. Cancel by 15 Dec 2026.',
                'body' => 'Hetzner · 12.90 EUR monthly',
                'url' => route('contracts.show', [$this->workspace->slug, $contract->uuid]),
                'actor_name' => null,
                'actor_avatar' => null,
                'project_name' => $this->workspace->name.' · Contracts',
                'subject_key' => null,
            ]
                // reminders: in the app and as a push by default, no email
                && $channels === ['database', WebPushChannel::class, MobilePushChannel::class];
        });

        // the same hour again, the next days, the act-by day: still once
        foreach (['2026-12-01 07:10:00', '2026-12-02 09:00:00', '2026-12-15 12:00:00', '2026-12-16 12:00:00'] as $moment) {
            Carbon::setTestNow($moment);
            $this->run_();
        }
        Notification::assertSentToTimes($this->editor, ContractReminderNotification::class, 1);
        $this->assertSame(["contract:{$contract->id}:2027-01-14"], DB::table('sent_item_reminders')->where('user_id', $this->editor->id)->pluck('reminder_key')->all());

        // the term renews: the next one has its own last day to cancel (15 Jan, the day it renewed) and its own reminder
        Carbon::setTestNow('2027-01-15 09:00:00');
        $this->artisan('app:process-contracts')->expectsOutput('Renewed 1 contract(s), sent 1 contract reminder(s).')->assertSuccessful();
        $this->assertSame('2027-02-14', $this->endOf($contract));
        Notification::assertSentToTimes($this->editor, ContractReminderNotification::class, 2);
        Notification::assertSentTo($this->editor, ContractReminderNotification::class, fn (ContractReminderNotification $n) => $n->toDatabase($this->editor)['title'] === '“Hetzner server” renews on 14 Feb 2027. Cancel by 15 Jan 2027.');
        $this->run_();
        Notification::assertSentToTimes($this->editor, ContractReminderNotification::class, 2);
    }

    public function test_the_reminder_day_is_the_recipients_own(): void
    {
        Notification::fake();
        $this->editor->update(['timezone' => 'America/Los_Angeles']);
        $this->colleague->update(['timezone' => 'Pacific/Auckland']);
        // no notice period: act by the end of the term, reminder 7 days before → 1 Dec
        $west = $this->contract($this->editor, null, ['name' => 'West', 'end_date' => '2026-12-08', 'reminder_days' => 7]);
        $east = $this->contract($this->colleague, null, ['name' => 'East', 'end_date' => '2026-12-08', 'reminder_days' => 7]);

        // 30 Nov 20:00 UTC: 1 Dec 09:00 in Auckland, 30 Nov noon in Los Angeles
        Carbon::setTestNow('2026-11-30 20:00:00');
        $this->run_();
        Notification::assertSentToTimes($this->colleague, ContractReminderNotification::class, 1);
        Notification::assertNotSentTo($this->editor, ContractReminderNotification::class);

        // 1 Dec 10:00 UTC: 02:00 in Los Angeles — the day, but people sleep
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->run_();
        Notification::assertNotSentTo($this->editor, ContractReminderNotification::class);

        // 1 Dec 16:30 UTC: 08:30 in Los Angeles
        Carbon::setTestNow('2026-12-01 16:30:00');
        $this->run_();
        Notification::assertSentTo($this->editor, ContractReminderNotification::class, fn (ContractReminderNotification $n) => $n->toDatabase($this->editor)['title'] === '“West” ends on 8 Dec 2026.'
            && $n->toDatabase($this->editor)['body'] === null);
        Notification::assertSentToTimes($this->colleague, ContractReminderNotification::class, 1);
        $this->assertSame(2, DB::table('sent_item_reminders')->whereIn('reminder_key', ["contract:{$west->id}:2026-12-08", "contract:{$east->id}:2026-12-08"])->count());
    }

    public function test_only_what_still_needs_a_reminder_gets_one(): void
    {
        Notification::fake();
        $shared = $this->collection($this->owner, 'private', 'Admin only');
        $due = ['end_date' => '2027-01-10', 'reminder_days' => 30];
        $this->contract($this->editor, null, ['name' => 'No reminder asked', 'end_date' => '2027-01-10']);
        $this->contract($this->editor, null, ['name' => 'Cancelled', 'cancelled_at' => '2026-12-01', ...$due]);
        $this->contract($this->editor, null, ['name' => 'Too early', 'end_date' => '2027-03-01', 'reminder_days' => 30]);
        $this->contract($this->editor, null, ['name' => 'Too late', 'end_date' => '2027-01-10', 'auto_renews' => true, 'notice_days' => 30, 'reminder_days' => 5]); // act by 11 Dec
        $this->contract($this->editor, null, ['name' => 'Ended', 'end_date' => '2026-12-20', 'reminder_days' => 30]);
        $this->contract($this->editor, null, ['name' => 'Open-ended', 'reminder_days' => 30]);
        // added by the editor into a collection they cannot open (any more)
        $this->contract($this->editor, $shared, ['name' => 'Not theirs to see', ...$due]);
        $nobody = $this->contract($this->editor, $shared, ['name' => 'Nobody', ...$due]);
        $nobody->forceFill(['created_by' => null])->save();
        // someone who left the workspace keeps no reminders
        $gone = $this->contract($this->colleague, $this->collection($this->colleague, 'workspace', 'Office'), ['name' => 'Left', ...$due]);
        $this->workspace->removeUser($this->colleague);
        $this->assertSame($this->colleague->id, $gone->fresh()->created_by);

        $this->artisan('app:process-contracts')->expectsOutput('Renewed 0 contract(s), sent 0 contract reminder(s).')->assertSuccessful();
        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('sent_item_reminders')->count());

        // the same day, one that is due: on the day itself with reminder_days 0, and a personal one
        $this->contract($this->editor, null, ['name' => 'Today', 'end_date' => '2026-12-23', 'reminder_days' => 0]);
        $this->contract($this->owner, $shared, ['name' => 'Admin’s', ...$due]);
        $this->artisan('app:process-contracts')->expectsOutput('Renewed 0 contract(s), sent 2 contract reminder(s).')->assertSuccessful();
        Notification::assertSentTo($this->editor, ContractReminderNotification::class, fn (ContractReminderNotification $n) => $n->contract->name === 'Today');
        Notification::assertSentTo($this->owner, ContractReminderNotification::class, fn (ContractReminderNotification $n) => $n->contract->name === 'Admin’s');
        Notification::assertCount(2);
    }

    public function test_reminders_follow_the_persons_notification_choices(): void
    {
        Notification::fake();
        $this->contract($this->editor, null, ['name' => 'Mailed', 'end_date' => '2026-12-30', 'reminder_days' => 14]);
        $this->contract($this->colleague, null, ['name' => 'Silent', 'end_date' => '2026-12-30', 'reminder_days' => 14]);
        $this->editor->update(['notification_preferences' => ['reminders' => ['in_app' => false, 'push' => false, 'email' => true]]]);
        $this->colleague->update(['notification_preferences' => ['reminders' => ['in_app' => false, 'push' => false, 'email' => false]]]);

        $this->run_();

        Notification::assertSentTo($this->editor, ContractReminderNotification::class, fn (ContractReminderNotification $n, array $channels) => $channels === ['mail']);
        Notification::assertNotSentTo($this->colleague, ContractReminderNotification::class);
    }

    public function test_the_reminder_lands_in_the_inbox_and_links_to_the_contract(): void
    {
        $this->editor->update(['notification_preferences' => ['reminders' => ['in_app' => true, 'push' => false, 'email' => true]]]);
        $contract = $this->contract($this->editor, null, ['name' => 'example.com', 'provider' => 'INWX', 'category' => 'domains', 'amount' => 15, 'cycle_months' => 12, 'end_date' => '2026-12-30', 'reminder_days' => 14]);

        $this->run_();

        $stored = $this->editor->notifications()->sole();
        $this->assertSame(
            ['contract_reminder', '“example.com” ends on 30 Dec 2026.', 'INWX · 15.00 EUR yearly', route('contracts.show', [$this->workspace->slug, $contract->uuid])],
            [$stored->data['type'], $stored->data['title'], $stored->data['body'], $stored->data['url']],
        );
        // the link opens the page with that contract
        $this->actingAs($this->editor)->get($stored->data['url'])->assertOk()->assertInertia(fn ($page) => $page->where('opened.uuid', $contract->uuid)->where('opened.days_to_act', 7));

        $mail = (new ContractReminderNotification($contract, $this->workspace, 'ends on 30 Dec 2026.', 'INWX · 15.00 EUR yearly'))->toMail($this->editor);
        $this->assertSame('“example.com” ends on 30 Dec 2026.', $mail->subject);
        $this->assertSame(route('contracts.show', [$this->workspace->slug, $contract->uuid]), $mail->actionUrl);
    }
}
