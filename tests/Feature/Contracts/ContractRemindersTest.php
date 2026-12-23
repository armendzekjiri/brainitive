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
 * contract or warranty gets the reminders they designed — on their own calendar day, one at a time, until they
 * stop them.
 */
class ContractRemindersTest extends ContractsTestCase
{
    private function process(?string $at = null): void
    {
        if ($at !== null) {
            Carbon::setTestNow($at);
        }
        $this->artisan('app:process-contracts')->assertSuccessful();
    }

    private function endOf(Contract $contract): string
    {
        return $contract->fresh()->end_date->toDateString();
    }

    /** The texts of the reminders the user got, in the order they were sent. */
    private function got($user): array
    {
        return Notification::sent($user, ContractReminderNotification::class)->map(fn (ContractReminderNotification $n) => $n->toDatabase($user)['body'])->all();
    }

    /** @return list<string> the dedup keys of the reminders sent to the user */
    private function keys($user): array
    {
        return DB::table('sent_item_reminders')->where('user_id', $user->id)->orderBy('id')->pluck('reminder_key')->all();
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
        // a warranty never renews, whatever its columns say
        $warranty = $this->warranty($this->editor, null, ['end_date' => '2026-08-15', 'auto_renews' => true, 'cycle_months' => 1]);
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
        // still running today, in the future, cancelled, not renewing, a warranty, without a date: left alone
        $this->assertSame(['2026-12-23', '2027-03-01', '2026-08-15', '2026-08-15', '2026-08-15', null], [$this->endOf($today), $this->endOf($future), $this->endOf($cancelled), $this->endOf($fixed), $this->endOf($warranty), $open->fresh()->end_date]);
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
        $this->process('2026-12-23 02:00:00');
        $this->assertSame(['2026-12-22', '2027-01-22', '2026-12-23'], [$this->endOf($west), $this->endOf($east), $this->endOf($eastToday)]);

        // 12:00 UTC: the 24th has begun in Auckland (01:00), the 23rd in Los Angeles (04:00)
        $this->process('2026-12-23 12:00:00');
        $this->assertSame(['2027-01-22', '2027-01-22', '2027-01-23'], [$this->endOf($west), $this->endOf($east), $this->endOf($eastToday)]);
    }

    public function test_one_reminder_comes_once_from_eight_in_the_morning_where_the_creator_is(): void
    {
        Notification::fake();
        $this->editor->update(['timezone' => 'Europe/Berlin']);
        // act by 15 Dec (30 days before 14 Jan), one reminder two weeks before that: 1 Dec
        $contract = $this->contract($this->editor, null, [
            'name' => 'Hetzner server', 'provider' => 'Hetzner', 'amount' => '12.90', 'cycle_months' => 12,
            'end_date' => '2027-01-14', 'auto_renews' => true, 'notice_days' => 30, 'reminder_amount' => 2, 'reminder_unit' => 'weeks',
        ]);

        $this->process('2026-11-30 22:00:00'); // 23:00 in Berlin, the day before
        $this->process('2026-12-01 06:59:00'); // 07:59 in Berlin: the day, but not yet eight
        Notification::assertNothingSent();

        Carbon::setTestNow('2026-12-01 07:10:00'); // 08:10 in Berlin
        $this->artisan('app:process-contracts')->expectsOutput('Renewed 0 contract(s), sent 1 contract reminder(s).')->assertSuccessful();
        Notification::assertSentTo($this->editor, ContractReminderNotification::class, function (ContractReminderNotification $notification, array $channels) use ($contract) {
            return $notification->toDatabase($this->editor) === [
                'type' => 'contract_reminder',
                'title' => '“Hetzner server” renews on 14 Jan 2027. Cancel by 15 Dec 2026.',
                // one reminder: no "1 of 1", nothing to stop
                'body' => 'Hetzner · 12.90 EUR yearly',
                'url' => route('contracts.show', [$this->workspace->slug, $contract->uuid]),
                'actor_name' => null,
                'actor_avatar' => null,
                'project_name' => $this->workspace->name.' · Contracts',
                'subject_key' => null,
            ]
                // reminders: in the app and as a push by default, no email
                && $channels === ['database', WebPushChannel::class, MobilePushChannel::class];
        });

        // the same hour again, the next days, the day to act, the day after: still once
        foreach (['2026-12-01 07:10:00', '2026-12-02 09:00:00', '2026-12-15 12:00:00', '2026-12-16 12:00:00'] as $moment) {
            $this->process($moment);
        }
        Notification::assertSentToTimes($this->editor, ContractReminderNotification::class, 1);
        // one key per reminder day of a term
        $this->assertSame(["contract:{$contract->id}:2027-01-14:2026-12-01"], $this->keys($this->editor));
        $this->assertSame(['2027-01-14', 1], [$contract->fresh()->last_reminder_for->toDateString(), $contract->fresh()->last_reminder_number]);

        // the term renews (to 14 Jan 2028): the next one gets its own reminder, a year later
        $this->process('2027-01-15 09:00:00');
        $this->assertSame('2028-01-14', $this->endOf($contract));
        $this->process('2027-11-30 09:00:00'); // act by 15 Dec 2027, two weeks before: 1 Dec
        Notification::assertSentToTimes($this->editor, ContractReminderNotification::class, 1);
        $this->process('2027-12-01 09:00:00');
        Notification::assertSentToTimes($this->editor, ContractReminderNotification::class, 2);
        $this->assertSame(["contract:{$contract->id}:2027-01-14:2026-12-01", "contract:{$contract->id}:2028-01-14:2027-12-01"], $this->keys($this->editor));
    }

    public function test_a_series_comes_one_at_a_time_says_which_one_it_is_and_never_as_a_burst(): void
    {
        Notification::fake();
        // a warranty until 31 May 2027: the first reminder 3 months before (28 Feb, by the calendar), then every 3 days, 5 in total
        $warranty = $this->warranty($this->editor, null, [
            'name' => 'Bosch dishwasher', 'provider' => 'MediaMarkt', 'amount' => 499, 'start_date' => '2025-05-31', 'end_date' => '2027-05-31',
            'reminder_amount' => 3, 'reminder_unit' => 'months', 'reminder_repeat_days' => 3, 'reminder_times' => 5,
        ]);
        $state = fn () => $this->page($this->editor)['contracts'][0]['reminders'];

        $this->process('2027-02-27 12:00:00');
        Notification::assertNothingSent();
        $this->assertSame(['total' => 5, 'sent' => 0, 'first_on' => '2027-02-28', 'next_on' => '2027-02-28', 'stopped' => false], $state());

        // the first one; running the command all day sends nothing more
        foreach (['2027-02-28 08:00:00', '2027-02-28 09:00:00', '2027-02-28 23:00:00', '2027-03-01 12:00:00', '2027-03-02 12:00:00'] as $moment) {
            $this->process($moment);
        }
        Notification::assertSentTo($this->editor, ContractReminderNotification::class, fn (ContractReminderNotification $n) => $n->toDatabase($this->editor)['title'] === 'The warranty for “Bosch dishwasher” ends on 31 May 2027.');
        $this->assertSame(['Reminder 1 of 5 · MediaMarkt · 499.00 EUR · Open it to stop the reminders'], $this->got($this->editor));
        $this->assertSame(['total' => 5, 'sent' => 1, 'first_on' => '2027-02-28', 'next_on' => '2027-03-03', 'stopped' => false], $state());

        // the second, three days after the first
        $this->process('2027-03-03 12:00:00');
        $this->assertCount(2, $this->got($this->editor));
        $this->assertStringStartsWith('Reminder 2 of 5 · ', $this->got($this->editor)[1]);

        // the scheduler was down for a week: the 6th and the 9th were missed. One reminder — the latest that is
        // due (the 4th, of the 9th) — not three.
        $this->process('2027-03-10 12:00:00');
        $this->assertCount(3, $this->got($this->editor));
        $this->assertStringStartsWith('Reminder 4 of 5 · ', $this->got($this->editor)[2]);
        $this->process('2027-03-11 12:00:00');
        $this->assertCount(3, $this->got($this->editor));
        $this->assertSame(['sent' => 4, 'next_on' => '2027-03-12'], array_intersect_key($state(), ['sent' => 1, 'next_on' => 1]));

        // the last one says so and offers nothing to stop; after it the term is quiet
        $this->process('2027-03-12 12:00:00');
        $this->assertSame('Reminder 5 of 5 · MediaMarkt · 499.00 EUR', $this->got($this->editor)[3]);
        foreach (['2027-03-13 12:00:00', '2027-03-15 12:00:00', '2027-05-31 12:00:00', '2027-06-01 12:00:00'] as $moment) {
            $this->process($moment);
        }
        $this->assertCount(4, $this->got($this->editor));
        $id = $warranty->id;
        $this->assertSame(["contract:{$id}:2027-05-31:2027-02-28", "contract:{$id}:2027-05-31:2027-03-03", "contract:{$id}:2027-05-31:2027-03-09", "contract:{$id}:2027-05-31:2027-03-12"], $this->keys($this->editor));
        // the warranty did not renew: it is over
        $this->assertSame(['2027-05-31', 'ended'], [$this->endOf($warranty), $this->page($this->editor)['contracts'][0]['status']]);
    }

    public function test_reminders_stop_when_asked_and_start_again_with_the_next_term(): void
    {
        Notification::fake();
        $shared = $this->collection($this->owner, 'workspace', 'Office');
        // monthly, renews on the 20th; the first reminder 10 days before, then every 2 days, 4 in total: 10, 12, 14, 16
        $contract = $this->contract($this->editor, $shared, [
            'name' => 'Coffee', 'end_date' => '2027-01-20', 'auto_renews' => true, 'cycle_months' => 1,
            'reminder_amount' => 10, 'reminder_unit' => 'days', 'reminder_repeat_days' => 2, 'reminder_times' => 4,
        ]);
        $stop = route('contracts.reminders.stop', [$this->workspace->slug, $contract->uuid]);
        $resume = route('contracts.reminders.resume', [$this->workspace->slug, $contract->uuid]);
        $state = fn ($as) => collect($this->page($as)['contracts'])->firstWhere('name', 'Coffee')['reminders'];

        $this->process('2027-01-10 12:00:00');
        $this->assertCount(1, $this->got($this->editor));

        // who may stop them: not a reader, not someone outside; the creator, and whoever may change the entry
        $this->actingAs($this->viewer)->post($stop)->assertForbidden();
        $this->actingAs($this->outsider)->post($stop)->assertForbidden();
        // never by opening a link: there is no GET for it (the app answers 404 or 405), as the creator neither
        $this->assertContains($this->actingAs($this->editor)->get($stop)->status(), [404, 405]);
        $this->assertNull($contract->fresh()->reminders_stopped_for);
        $this->assertSame([true, true, false], [
            collect($this->page($this->editor)['contracts'])->firstWhere('name', 'Coffee')['can']['stop'],
            collect($this->page($this->colleague)['contracts'])->firstWhere('name', 'Coffee')['can']['stop'],
            collect($this->page($this->viewer)['contracts'])->firstWhere('name', 'Coffee')['can']['stop'],
        ]);

        $this->actingAs($this->editor)->from(route('contracts.index', $this->workspace->slug))->post($stop)->assertRedirect()->assertSessionHas('success', 'Reminders stopped for this term');
        $this->assertSame('2027-01-20', $contract->fresh()->reminders_stopped_for->toDateString());
        $this->assertSame(['total' => 4, 'sent' => 1, 'first_on' => '2027-01-10', 'next_on' => null, 'stopped' => true], $state($this->editor));
        foreach (['2027-01-12 12:00:00', '2027-01-14 12:00:00', '2027-01-16 12:00:00'] as $moment) {
            $this->process($moment);
        }
        $this->assertCount(1, $this->got($this->editor));

        // switched on again by a colleague who may edit the collection: the series goes on where it is, without catching up
        $this->actingAs($this->colleague)->post($resume)->assertRedirect();
        $this->assertNull($contract->fresh()->reminders_stopped_for);
        $this->process('2027-01-17 12:00:00');
        $this->assertSame(['Reminder 1 of 4 · Open it to stop the reminders', 'Reminder 4 of 4'], $this->got($this->editor));

        // stopped again, then the contract renews (to 20 Feb): the stop was for the old term
        $this->actingAs($this->owner)->post($stop)->assertRedirect();
        $this->process('2027-01-21 12:00:00');
        $this->assertSame('2027-02-20', $this->endOf($contract));
        $this->assertSame(['total' => 4, 'sent' => 0, 'first_on' => '2027-02-10', 'next_on' => '2027-02-10', 'stopped' => false], $state($this->editor));
        $this->process('2027-02-10 12:00:00');
        $this->assertCount(3, $this->got($this->editor));

        // the creator loses the right to change it (they only read the collection now): the reminders are still theirs to stop
        $shared->update(['visibility' => 'private']);
        $shared->collaborators()->attach($this->editor->id, ['role' => 'viewer']);
        $this->assertSame([false, true], [collect($this->page($this->editor)['contracts'])->firstWhere('name', 'Coffee')['can']['update'], collect($this->page($this->editor)['contracts'])->firstWhere('name', 'Coffee')['can']['stop']]);
        $this->actingAs($this->editor)->post($stop)->assertRedirect();
        $this->assertSame('2027-02-20', $contract->fresh()->reminders_stopped_for->toDateString());
        // and someone who can no longer open it gets 404, as for everything about it
        $this->actingAs($this->colleague)->post($resume)->assertNotFound();

        // nothing to stop without an end date
        $open = $this->contract($this->editor, null, ['name' => 'Open', 'reminder_amount' => 3, 'reminder_unit' => 'days']);
        $this->actingAs($this->editor)->post(route('contracts.reminders.stop', [$this->workspace->slug, $open->uuid]))->assertSessionHasErrors('reminders');
    }

    public function test_the_reminder_days_are_the_recipients_own(): void
    {
        Notification::fake();
        $this->editor->update(['timezone' => 'America/Los_Angeles']);
        $this->colleague->update(['timezone' => 'Pacific/Auckland']);
        // no notice period: act by the end of the term, one reminder a week before → 1 Dec
        $west = $this->contract($this->editor, null, ['name' => 'West', 'end_date' => '2026-12-08', 'reminder_amount' => 1, 'reminder_unit' => 'weeks']);
        $east = $this->contract($this->colleague, null, ['name' => 'East', 'end_date' => '2026-12-08', 'reminder_amount' => 1, 'reminder_unit' => 'weeks']);

        // 30 Nov 20:00 UTC: 1 Dec 09:00 in Auckland, 30 Nov noon in Los Angeles
        $this->process('2026-11-30 20:00:00');
        Notification::assertSentToTimes($this->colleague, ContractReminderNotification::class, 1);
        Notification::assertNotSentTo($this->editor, ContractReminderNotification::class);

        // 1 Dec 10:00 UTC: 02:00 in Los Angeles — the day, but people sleep
        $this->process('2026-12-01 10:00:00');
        Notification::assertNotSentTo($this->editor, ContractReminderNotification::class);

        // 1 Dec 16:30 UTC: 08:30 in Los Angeles
        $this->process('2026-12-01 16:30:00');
        Notification::assertSentTo($this->editor, ContractReminderNotification::class, fn (ContractReminderNotification $n) => $n->toDatabase($this->editor)['title'] === '“West” ends on 8 Dec 2026.'
            && $n->toDatabase($this->editor)['body'] === null);
        Notification::assertSentToTimes($this->colleague, ContractReminderNotification::class, 1);
        $this->assertSame([["contract:{$west->id}:2026-12-08:2026-12-01"], ["contract:{$east->id}:2026-12-08:2026-12-01"]], [$this->keys($this->editor), $this->keys($this->colleague)]);
    }

    public function test_only_what_still_needs_a_reminder_gets_one(): void
    {
        Notification::fake();
        $shared = $this->collection($this->owner, 'private', 'Admin only');
        $due = ['end_date' => '2027-01-10', 'reminder_amount' => 30, 'reminder_unit' => 'days'];
        $this->contract($this->editor, null, ['name' => 'No reminder asked', 'end_date' => '2027-01-10']);
        $this->contract($this->editor, null, ['name' => 'Cancelled', 'cancelled_at' => '2026-12-01', ...$due]);
        $this->contract($this->editor, null, ['name' => 'Too early', 'end_date' => '2027-06-01', 'reminder_amount' => 3, 'reminder_unit' => 'months']);
        $this->contract($this->editor, null, ['name' => 'Too late', 'end_date' => '2027-01-10', 'auto_renews' => true, 'notice_days' => 30, 'reminder_amount' => 5, 'reminder_unit' => 'days', 'reminder_repeat_days' => 1, 'reminder_times' => 20]); // act by 11 Dec
        $this->contract($this->editor, null, ['name' => 'Ended', 'end_date' => '2026-12-20', ...array_diff_key($due, ['end_date' => 1])]);
        $this->warranty($this->editor, null, ['name' => 'Expired warranty', 'end_date' => '2026-12-22', 'reminder_amount' => 1, 'reminder_unit' => 'months']);
        $this->contract($this->editor, null, ['name' => 'Open-ended', 'reminder_amount' => 30, 'reminder_unit' => 'days']);
        $this->contract($this->editor, null, ['name' => 'Stopped', 'reminders_stopped_for' => '2027-01-10', ...$due]);
        // a personal entry whose creator is gone has nobody to remind
        $this->contract($this->editor, null, ['name' => 'Orphan', ...$due])->forceFill(['created_by' => null])->save();

        $this->artisan('app:process-contracts')->expectsOutput('Renewed 0 contract(s), sent 0 contract reminder(s).')->assertSuccessful();
        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('sent_item_reminders')->count());

        // what is due: a contract, a warranty in three months (a long way ahead), and the admin's own
        $this->contract($this->editor, null, ['name' => 'Due', ...$due]);
        $this->warranty($this->editor, null, ['name' => 'Bike', 'end_date' => '2027-03-23', 'reminder_amount' => 3, 'reminder_unit' => 'months']);
        $this->contract($this->owner, $shared, ['name' => 'Admin’s', ...$due]);
        $this->artisan('app:process-contracts')->expectsOutput('Renewed 0 contract(s), sent 3 contract reminder(s).')->assertSuccessful();
        $titles = fn ($user) => Notification::sent($user, ContractReminderNotification::class)->map(fn ($n) => $n->toDatabase($user)['title'])->sort()->values()->all();
        $this->assertSame(['The warranty for “Bike” ends on 23 Mar 2027.', '“Due” ends on 10 Jan 2027.'], $titles($this->editor));
        $this->assertSame(['“Admin’s” ends on 10 Jan 2027.'], $titles($this->owner));
        Notification::assertCount(3);
    }

    public function test_a_shared_entry_whose_creator_is_gone_reminds_the_owner_of_its_collection(): void
    {
        Notification::fake();
        $shared = $this->collection($this->owner, 'private', 'Admin only');
        $due = ['end_date' => '2027-01-10', 'reminder_amount' => 30, 'reminder_unit' => 'days'];
        // added by the editor into a collection they cannot open (any more)
        $this->contract($this->editor, $shared, ['name' => 'Not theirs to see', ...$due]);
        // its creator deleted their account
        $this->contract($this->editor, $shared, ['name' => 'Nobody', ...$due])->forceFill(['created_by' => null])->save();
        // its creator left the workspace: their collection went to the owner, the entry keeps their name
        $gone = $this->contract($this->colleague, $this->collection($this->colleague, 'workspace', 'Office'), ['name' => 'Left', ...$due]);
        $this->workspace->removeUser($this->colleague);
        $this->assertSame($this->colleague->id, $gone->fresh()->created_by);

        $this->artisan('app:process-contracts')->expectsOutput('Renewed 0 contract(s), sent 3 contract reminder(s).')->assertSuccessful();
        Notification::assertNotSentTo($this->editor, ContractReminderNotification::class);
        Notification::assertNotSentTo($this->colleague, ContractReminderNotification::class);
        $titles = Notification::sent($this->owner, ContractReminderNotification::class)->map(fn ($n) => $n->toDatabase($this->owner)['title'])->sort()->values()->all();
        $this->assertSame(['“Left” ends on 10 Jan 2027.', '“Nobody” ends on 10 Jan 2027.', '“Not theirs to see” ends on 10 Jan 2027.'], $titles);

        // and once: the next hours send nothing more
        $this->process('2026-12-23 15:00:00');
        $this->process('2026-12-24 09:00:00');
        Notification::assertCount(3);
    }

    public function test_a_changed_reminder_reminds_again_and_the_page_starts_counting_anew(): void
    {
        Notification::fake();
        // ends 30 Jun 2027; one reminder three months before: 30 Mar
        $contract = $this->contract($this->editor, null, ['name' => 'Lease', 'end_date' => '2027-06-30', 'reminder_amount' => 3, 'reminder_unit' => 'months']);
        $this->process('2027-03-30 09:00:00');
        Notification::assertSentToTimes($this->editor, ContractReminderNotification::class, 1);
        $reminders = fn () => $this->page($this->editor)['contracts'][0]['reminders'];
        $this->assertSame([1, 1, null], [$reminders()['total'], $reminders()['sent'], $reminders()['next_on']]);

        // "remind me again closer to the day": two weeks before → 16 Jun. It is the first of a new series.
        $this->change($this->editor, $contract, ['reminder_amount' => 2, 'reminder_unit' => 'weeks'])->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$contract->fresh()->last_reminder_for, $contract->fresh()->last_reminder_number]);
        $this->assertSame([0, '2027-06-16'], [$reminders()['sent'], $reminders()['next_on']]);
        $this->process('2027-06-15 09:00:00');
        Notification::assertSentToTimes($this->editor, ContractReminderNotification::class, 1);
        $this->process('2027-06-16 09:00:00');
        Notification::assertSentToTimes($this->editor, ContractReminderNotification::class, 2);
        $this->assertSame(["contract:{$contract->id}:2027-06-30:2027-03-30", "contract:{$contract->id}:2027-06-30:2027-06-16"], $this->keys($this->editor));
        $this->assertSame([1, null], [$reminders()['sent'], $reminders()['next_on']]);

        // saving something else changes nothing about what was sent
        $this->change($this->editor, $contract, ['provider' => 'Landlord'])->assertSessionHasNoErrors();
        $this->assertSame(1, $contract->fresh()->last_reminder_number);
        // a corrected notice period moves the day to act and with it every reminder day: 2 weeks before 20 Jun is
        // 6 Jun — passed, never sent — so it comes now, once
        $this->change($this->editor, $contract, ['notice_days' => 10])->assertSessionHasNoErrors();
        $this->process('2027-06-16 10:00:00');
        $this->process('2027-06-16 11:00:00');
        Notification::assertSentToTimes($this->editor, ContractReminderNotification::class, 3);
        $this->assertSame("contract:{$contract->id}:2027-06-30:2027-06-06", last($this->keys($this->editor)));
    }

    public function test_the_first_reminder_and_the_dates_stay_within_what_can_be_meant(): void
    {
        $this->add($this->editor, ['end_date' => '2030-01-01', 'reminder_amount' => 37, 'reminder_unit' => 'months'])
            ->assertSessionHasErrors(['reminder_amount' => 'The first reminder can be up to 36 months before.']);
        $this->add($this->editor, ['end_date' => '2030-01-01', 'reminder_amount' => 157, 'reminder_unit' => 'weeks'])->assertSessionHasErrors('reminder_amount');
        $this->add($this->editor, ['end_date' => '2030-01-01', 'reminder_amount' => 999, 'reminder_unit' => 'days'])->assertSessionHasNoErrors();
        // against the stored unit when only the number is sent
        $contract = Contract::query()->latest('id')->first();
        $this->change($this->editor, $contract, ['reminder_unit' => 'months'])->assertSessionHasErrors('reminder_amount');
        $this->change($this->editor, $contract, ['reminder_amount' => 36, 'reminder_unit' => 'months'])->assertSessionHasNoErrors();
        $this->add($this->editor, ['notice_days' => 731])->assertSessionHasErrors('notice_days');
        // PostgreSQL has no year 0: refused as a mistake, not a server error
        foreach (['start_date' => '0000-01-01', 'end_date' => '2200-01-01', 'cancelled_at' => '1899-12-31'] as $field => $day) {
            $this->add($this->editor, [$field => $day])->assertSessionHasErrors($field);
        }
    }

    public function test_reminders_follow_the_persons_notification_choices(): void
    {
        Notification::fake();
        $this->contract($this->editor, null, ['name' => 'Mailed', 'end_date' => '2026-12-30', 'reminder_amount' => 2, 'reminder_unit' => 'weeks']);
        $this->contract($this->colleague, null, ['name' => 'Silent', 'end_date' => '2026-12-30', 'reminder_amount' => 2, 'reminder_unit' => 'weeks']);
        $this->editor->update(['notification_preferences' => ['reminders' => ['in_app' => false, 'push' => false, 'email' => true]]]);
        $this->colleague->update(['notification_preferences' => ['reminders' => ['in_app' => false, 'push' => false, 'email' => false]]]);

        $this->process();

        Notification::assertSentTo($this->editor, ContractReminderNotification::class, fn (ContractReminderNotification $n, array $channels) => $channels === ['mail']);
        Notification::assertNotSentTo($this->colleague, ContractReminderNotification::class);
    }

    public function test_the_reminder_lands_in_the_inbox_links_to_the_entry_and_says_how_to_stop(): void
    {
        $this->editor->update(['notification_preferences' => ['reminders' => ['in_app' => true, 'push' => false, 'email' => true]]]);
        $contract = $this->contract($this->editor, null, [
            'name' => 'example.com', 'provider' => 'INWX', 'amount' => 15, 'cycle_months' => 12, 'end_date' => '2026-12-30',
            'reminder_amount' => 1, 'reminder_unit' => 'weeks', 'reminder_repeat_days' => 2, 'reminder_times' => 3,
        ]);
        $url = route('contracts.show', [$this->workspace->slug, $contract->uuid]);

        $this->process();

        $stored = $this->editor->notifications()->sole();
        $this->assertSame(
            ['contract_reminder', '“example.com” ends on 30 Dec 2026.', 'Reminder 1 of 3 · INWX · 15.00 EUR yearly · Open it to stop the reminders', $url],
            [$stored->data['type'], $stored->data['title'], $stored->data['body'], $stored->data['url']],
        );
        // the link opens the page with that entry, where the stop button is: opening it changes nothing
        $this->actingAs($this->editor)->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->where('opened.uuid', $contract->uuid)->where('opened.days_to_act', 7)->where('opened.can.stop', true)
            ->where('opened.reminders', ['total' => 3, 'sent' => 1, 'first_on' => '2026-12-23', 'next_on' => '2026-12-25', 'stopped' => false]));
        $this->assertNull($contract->fresh()->reminders_stopped_for);

        $mail = fn (Contract $entry, int $number, int $total) => (new ContractReminderNotification($entry, $this->workspace, '“example.com” ends on 30 Dec 2026.', 'INWX · 15.00 EUR yearly', $number, $total))->toMail($this->editor);
        $first = $mail($contract, 1, 3);
        $this->assertSame(['“example.com” ends on 30 Dec 2026.', $url, 'Open the contract'], [$first->subject, $first->actionUrl, $first->actionText]);
        $this->assertSame(['This is reminder 1 of 3. To get no more of them, open the contract and choose “Stop reminding me”.'], $first->introLines);
        $this->assertSame(['This is reminder 3 of 3.'], $mail($contract, 3, 3)->introLines);
        $this->assertSame([], $mail($contract, 1, 1)->introLines);
        $warranty = $this->warranty($this->editor, null, ['name' => 'Bike']);
        $this->assertSame(['Open the warranty', ['This is reminder 2 of 5. To get no more of them, open the warranty and choose “Stop reminding me”.']], [$mail($warranty, 2, 5)->actionText, $mail($warranty, 2, 5)->introLines]);
    }
}
