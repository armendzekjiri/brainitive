<?php

namespace Tests\Feature\Contracts;

use App\Models\Contract;
use App\Support\Contracts\Contracts;
use App\Support\Contracts\ContractTerms;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * What follows from a contract's fields on a given day (v1.56.0): the end of the running term, the last day to
 * cancel, the status and the cost — at the day boundaries, and the overview built from them.
 */
class ContractTermsTest extends ContractsTestCase
{
    private function terms(array $attributes, string $today): ContractTerms
    {
        return ContractTerms::of(new Contract(['currency' => 'EUR', ...$attributes]), $today);
    }

    public function test_the_last_day_to_cancel_is_the_end_of_the_term_minus_the_notice_period(): void
    {
        $contract = ['end_date' => '2027-01-14', 'auto_renews' => true, 'notice_days' => 30, 'reminder_days' => 14];

        $terms = $this->terms($contract, '2026-12-01')->toArray();
        $this->assertSame(['active', '2027-01-14', '2026-12-15', '2026-12-01', 44, 14], [$terms['status'], $terms['end_date'], $terms['act_by'], $terms['remind_on'], $terms['days_to_end'], $terms['days_to_act']]);

        // without a notice period it is the end of the term itself
        $this->assertSame('2027-01-14', $this->terms(['end_date' => '2027-01-14'], '2026-12-01')->toArray()['act_by']);
        $this->assertSame('2027-01-14', $this->terms(['end_date' => '2027-01-14', 'notice_days' => 0], '2026-12-01')->toArray()['act_by']);
        // open-ended: nothing to act on, nothing to be reminded of
        $open = $this->terms(['auto_renews' => true, 'notice_days' => 30, 'reminder_days' => 14], '2026-12-01')->toArray();
        $this->assertSame(['active', null, null, null, null, null], [$open['status'], $open['end_date'], $open['act_by'], $open['remind_on'], $open['days_to_end'], $open['days_to_act']]);

        // "needs attention" counts the act-by day itself and stops the day after
        $this->assertFalse($this->terms($contract, '2026-10-15')->needsAttention(60));
        $this->assertTrue($this->terms($contract, '2026-10-16')->needsAttention(60));
        $this->assertTrue($this->terms($contract, '2026-12-15')->needsAttention(0));
        $this->assertFalse($this->terms($contract, '2026-12-16')->needsAttention(60));
        $this->assertSame(-1, $this->terms($contract, '2026-12-16')->toArray()['days_to_act']);

        // the reminder is due from its day until the act-by day
        $this->assertFalse($this->terms($contract, '2026-11-30')->reminderDue());
        $this->assertTrue($this->terms($contract, '2026-12-01')->reminderDue());
        $this->assertTrue($this->terms($contract, '2026-12-15')->reminderDue());
        $this->assertFalse($this->terms($contract, '2026-12-16')->reminderDue());
        $this->assertFalse($this->terms([...$contract, 'reminder_days' => null], '2026-12-10')->reminderDue());
        $this->assertTrue($this->terms([...$contract, 'reminder_days' => 0], '2026-12-15')->reminderDue());
        $this->assertFalse($this->terms([...$contract, 'reminder_days' => 0], '2026-12-14')->reminderDue());
    }

    public function test_a_contract_runs_on_its_last_day_and_has_ended_the_day_after(): void
    {
        $fixed = ['end_date' => '2026-12-31'];
        $this->assertSame('active', $this->terms($fixed, '2026-12-31')->status());
        $this->assertSame(0, $this->terms($fixed, '2026-12-31')->toArray()['days_to_end']);
        $this->assertSame('ended', $this->terms($fixed, '2027-01-01')->status());
        // nothing to act on once it is over
        $this->assertNull($this->terms($fixed, '2027-01-01')->actBy());
        $this->assertSame('2026-12-31', $this->terms($fixed, '2027-01-01')->toArray()['end_date']);

        // cancelled: still running until the end of the term, then over
        $cancelled = ['end_date' => '2027-01-31', 'auto_renews' => true, 'cycle_months' => 1, 'cancelled_at' => '2026-12-20', 'notice_days' => 14, 'reminder_days' => 7];
        $this->assertSame('cancelled', $this->terms($cancelled, '2026-12-23')->status());
        $this->assertSame('cancelled', $this->terms($cancelled, '2027-01-31')->status());
        $this->assertSame('ended', $this->terms($cancelled, '2027-02-01')->status());
        // a cancelled contract does not renew, and asks for nothing
        $this->assertSame('2027-01-31', $this->terms($cancelled, '2027-06-01')->endDate()->toDateString());
        $this->assertNull($this->terms($cancelled, '2026-12-23')->actBy());
        $this->assertFalse($this->terms($cancelled, '2027-01-12')->reminderDue());
        // cancelled without a known end: over
        $this->assertSame('ended', $this->terms(['cancelled_at' => '2026-12-20'], '2026-12-23')->status());

        // without an end it simply runs
        $this->assertSame('active', $this->terms([], '2099-01-01')->status());
    }

    public function test_an_auto_renewing_contract_never_ends_its_term_moves_on(): void
    {
        $monthly = ['end_date' => '2026-01-31', 'auto_renews' => true, 'cycle_months' => 1];
        $end = fn (array $contract, string $today) => $this->terms($contract, $today)->endDate()->toDateString();

        $this->assertSame('2026-01-31', $end($monthly, '2026-01-31'));
        $this->assertSame('2026-02-28', $end($monthly, '2026-02-01'));
        $this->assertSame('2026-02-28', $end($monthly, '2026-02-28'));
        // counted from the stored day, so the 31st comes back where the month has one
        $this->assertSame('2026-03-31', $end($monthly, '2026-03-01'));
        $this->assertSame('2026-04-30', $end($monthly, '2026-04-01'));
        $this->assertSame('2026-12-31', $end($monthly, '2026-12-23'));
        $this->assertSame('active', $this->terms($monthly, '2031-07-04')->status());
        $this->assertSame('2031-07-31', $end($monthly, '2031-07-04'));

        $this->assertSame('2027-02-15', $end(['end_date' => '2025-02-15', 'auto_renews' => true, 'cycle_months' => 12], '2026-12-23'));
        $this->assertSame('2026-12-23', $end(['end_date' => '2024-12-23', 'auto_renews' => true, 'cycle_months' => 24], '2026-12-23'));
        $this->assertSame('2028-12-23', $end(['end_date' => '2024-12-23', 'auto_renews' => true, 'cycle_months' => 24], '2026-12-24'));
        $this->assertSame('2027-01-15', $end(['end_date' => '2026-07-15', 'auto_renews' => true, 'cycle_months' => 3], '2026-12-23'));
        // paid once, or no cycle given: it renews yearly
        $this->assertSame('2027-06-01', $end(['end_date' => '2024-06-01', 'auto_renews' => true], '2026-12-23'));
        // a leap day stays the last day of February
        $this->assertSame('2027-02-28', $end(['end_date' => '2024-02-29', 'auto_renews' => true, 'cycle_months' => 12], '2026-12-23'));
        $this->assertSame('2028-02-29', $end(['end_date' => '2024-02-29', 'auto_renews' => true, 'cycle_months' => 12], '2027-03-01'));

        // the last day to cancel follows the running term
        $this->assertSame('2026-12-17', $this->terms([...$monthly, 'notice_days' => 14], '2026-12-23')->toArray()['act_by']);

        $this->assertSame('2027-01-31', ContractTerms::termEndOn(CarbonImmutable::parse('2026-01-31'), 1, CarbonImmutable::parse('2027-01-01'))->toDateString());
        $this->assertSame('2026-01-31', ContractTerms::termEndOn(CarbonImmutable::parse('2026-01-31'), 1, CarbonImmutable::parse('2025-06-01'))->toDateString());
    }

    public function test_cost_per_month_and_per_year_follow_the_billing_cycle(): void
    {
        $cost = fn (array $contract) => [$this->terms($contract, '2026-12-23')->toArray()['monthly_cost'], $this->terms($contract, '2026-12-23')->toArray()['yearly_cost']];

        $this->assertSame([12.9, 154.8], $cost(['amount' => '12.90', 'cycle_months' => 1]));
        $this->assertSame([10.0, 120.0], $cost(['amount' => 30, 'cycle_months' => 3]));
        $this->assertSame([16.67, 200.0], $cost(['amount' => 100, 'cycle_months' => 6]));
        $this->assertSame([1.25, 14.99], $cost(['amount' => '14.99', 'cycle_months' => 12]));
        $this->assertSame([10.0, 120.0], $cost(['amount' => 240, 'cycle_months' => 24]));
        $this->assertSame([0.0, 0.0], $cost(['amount' => 0, 'cycle_months' => 1]));
        // paid once, or no amount: neither
        $this->assertSame([null, null], $cost(['amount' => 500]));
        $this->assertSame([null, null], $cost(['cycle_months' => 12]));
    }

    public function test_what_happens_next_is_said_in_one_sentence(): void
    {
        $say = fn (array $contract, string $today = '2026-12-01') => $this->terms($contract, $today)->sentence();

        $this->assertSame('renews on 14 Jan 2027. Cancel by 15 Dec 2026.', $say(['end_date' => '2027-01-14', 'auto_renews' => true, 'notice_days' => 30]));
        $this->assertSame('renews on 14 Jan 2027.', $say(['end_date' => '2027-01-14', 'auto_renews' => true]));
        // too late to cancel this term: it only says what will happen
        $this->assertSame('renews on 14 Jan 2027.', $say(['end_date' => '2027-01-14', 'auto_renews' => true, 'notice_days' => 30], '2026-12-16'));
        $this->assertSame('ends on 14 Jan 2027.', $say(['end_date' => '2027-01-14']));
        $this->assertSame('ends on 14 Jan 2027. Act by 31 Dec 2026.', $say(['end_date' => '2027-01-14', 'notice_days' => 14]));
        $this->assertSame('is cancelled and ends on 14 Jan 2027.', $say(['end_date' => '2027-01-14', 'auto_renews' => true, 'cancelled_at' => '2026-11-30']));
        $this->assertSame('ended on 14 Jan 2026.', $say(['end_date' => '2026-01-14']));
        $this->assertSame('has no end date.', $say([]));
    }

    public function test_today_is_the_calendar_day_where_the_person_is(): void
    {
        Carbon::setTestNow('2026-12-31 23:30:00'); // UTC
        $this->editor->update(['timezone' => 'Europe/Berlin']);
        $this->colleague->update(['timezone' => 'America/New_York']);
        $this->viewer->update(['timezone' => 'Not/AZone']);

        $this->assertSame('2027-01-01', ContractTerms::todayFor($this->editor));
        $this->assertSame('2026-12-31', ContractTerms::todayFor($this->colleague));
        $this->assertSame('2026-12-31', ContractTerms::todayFor($this->viewer));
        $this->assertSame('2026-12-31', ContractTerms::todayFor(null));

        // the same contract, on the same moment: over in Berlin, on its last day in New York
        $collection = $this->collection($this->editor, 'workspace');
        $this->contract($this->editor, $collection, ['name' => 'Fireworks permit', 'end_date' => '2026-12-31', 'amount' => 20, 'cycle_months' => 1]);

        $berlin = $this->page($this->editor);
        $this->assertSame(['2027-01-01', 'ended', -1, 0], [$berlin['today'], $berlin['contracts'][0]['status'], $berlin['contracts'][0]['days_to_end'], $berlin['summary']['running']]);
        $this->assertSame([], $berlin['summary']['totals']);
        $newYork = $this->page($this->colleague);
        $this->assertSame(['2026-12-31', 'active', 0, 1], [$newYork['today'], $newYork['contracts'][0]['status'], $newYork['contracts'][0]['days_to_end'], $newYork['summary']['running']]);
        $this->assertSame('Fireworks permit', $newYork['summary']['upcoming'][0]['name']);
        $this->assertSame([], $berlin['summary']['upcoming']);
    }

    public function test_the_cost_summary_adds_up_per_currency_what_the_person_may_see(): void
    {
        $shared = $this->collection($this->editor);
        $this->contract($this->editor, null, ['name' => 'Spotify', 'amount' => 10, 'cycle_months' => 1]);
        $this->contract($this->editor, $shared, ['name' => 'Figma', 'amount' => 120, 'currency' => 'USD', 'cycle_months' => 12]);
        $this->contract($this->editor, $shared, ['name' => 'Accounting', 'amount' => '30.50', 'cycle_months' => 3]);
        $this->contract($this->editor, $shared, ['name' => 'Laptop', 'amount' => 500]); // paid once
        $this->contract($this->editor, null, ['name' => 'Old gym', 'amount' => 99, 'cycle_months' => 1, 'end_date' => '2026-12-22']); // ended yesterday
        $this->contract($this->editor, null, ['name' => 'Magazine', 'amount' => 5, 'cycle_months' => 1, 'end_date' => '2027-01-31', 'cancelled_at' => '2026-12-01']); // cancelled, still paid
        $this->contract($this->editor, null, ['name' => 'Renewed yearly', 'amount' => 12, 'cycle_months' => 12, 'end_date' => '2026-01-01', 'auto_renews' => true]); // its date passed: still running
        $this->contract($this->colleague, null, ['name' => 'Cora’s rent', 'amount' => 1000, 'cycle_months' => 1]);

        $mine = Contracts::costSummary($this->editor, $this->workspace);
        $this->assertSame('2026-12-23', $mine['today']);
        $this->assertSame(6, $mine['running']);
        $this->assertSame([
            ['currency' => 'EUR', 'monthly' => 26.17, 'yearly' => 314.0, 'contracts' => 4],
            ['currency' => 'USD', 'monthly' => 10.0, 'yearly' => 120.0, 'contracts' => 1],
        ], $mine['totals']);

        // the admin sees the collection, never the personal ones
        $admin = Contracts::costSummary($this->owner, $this->workspace);
        $this->assertSame(3, $admin['running']);
        $this->assertEqualsCanonicalizing([
            ['currency' => 'EUR', 'monthly' => 10.17, 'yearly' => 122.0, 'contracts' => 1],
            ['currency' => 'USD', 'monthly' => 10.0, 'yearly' => 120.0, 'contracts' => 1],
        ], $admin['totals']);
        $this->assertSame(['today' => '2026-12-23', 'running' => 0, 'totals' => []], Contracts::costSummary($this->viewer, $this->workspace));
        $this->assertSame([], Contracts::costSummary($this->outsider, $this->workspace)['totals']);

        // the page shows the summary of the open place, whatever the list is filtered by
        $this->assertSame($mine['totals'], $this->page($this->editor, ['q' => 'figma'])['summary']['totals']);
        $personal = $this->page($this->editor, ['in' => 'personal'])['summary'];
        $this->assertSame([[['currency' => 'EUR', 'monthly' => 16.0, 'yearly' => 192.0, 'contracts' => 3]], 3], [$personal['totals'], $personal['running']]);
        $this->assertSame($admin['totals'], $this->page($this->editor, ['in' => $shared->uuid, 'category' => 'domains'])['summary']['totals']);
    }

    public function test_upcoming_lists_what_needs_a_decision_soon_soonest_first(): void
    {
        $shared = $this->collection($this->editor);
        $this->contract($this->editor, $shared, ['name' => 'Hosting', 'end_date' => '2027-02-15', 'auto_renews' => true, 'notice_days' => 30]); // act by 16 Jan
        $this->contract($this->editor, null, ['name' => 'Domain', 'end_date' => '2026-12-30']); // ends in a week
        $this->contract($this->editor, null, ['name' => 'Today', 'end_date' => '2026-12-23', 'auto_renews' => true, 'cycle_months' => 1]);
        $this->contract($this->editor, null, ['name' => 'Far away', 'end_date' => '2027-06-01']);
        $this->contract($this->editor, null, ['name' => 'Too late to cancel', 'end_date' => '2027-01-05', 'auto_renews' => true, 'notice_days' => 30]);
        $this->contract($this->editor, null, ['name' => 'Cancelled', 'end_date' => '2026-12-28', 'cancelled_at' => '2026-12-01']);
        $this->contract($this->editor, null, ['name' => 'Ended', 'end_date' => '2026-12-22']);
        $this->contract($this->editor, null, ['name' => 'Open-ended']);
        // its stored day passed long ago: the running term ends on 10 Jan
        $this->contract($this->editor, null, ['name' => 'Rolled', 'end_date' => '2025-01-10', 'auto_renews' => true, 'cycle_months' => 12]);
        $this->contract($this->colleague, null, ['name' => 'Not mine', 'end_date' => '2026-12-24']);

        $upcoming = Contracts::upcoming($this->editor, $this->workspace, 60);
        $this->assertSame(['Today', 'Domain', 'Rolled', 'Hosting'], $upcoming->pluck('name')->all());
        $this->assertSame(['2026-12-23', '2026-12-30', '2027-01-10', '2027-01-16'], $upcoming->pluck('act_by')->all());
        $this->assertSame([0, 7, 18, 24], $upcoming->pluck('days_to_act')->all());
        $this->assertSame(route('contracts.show', [$this->workspace->slug, Contract::where('name', 'Domain')->value('uuid')]), $upcoming[1]['show_url']);

        $this->assertSame(['Today', 'Domain'], Contracts::upcoming($this->editor, $this->workspace, 7)->pluck('name')->all());
        $this->assertSame(['Today'], Contracts::upcoming($this->editor, $this->workspace, 0)->pluck('name')->all());
        $this->assertSame(['Hosting'], Contracts::upcoming($this->owner, $this->workspace, 60)->pluck('name')->all());
        $this->assertSame([], Contracts::upcoming($this->viewer, $this->workspace, 365)->all());

        $summary = $this->page($this->editor)['summary'];
        $this->assertSame([['Today', 'Domain', 'Rolled', 'Hosting'], 4, 60], [array_column($summary['upcoming'], 'name'), $summary['upcoming_count'], $summary['days']]);
        $this->assertSame(['Hosting'], array_column($this->page($this->editor, ['in' => $shared->uuid])['summary']['upcoming'], 'name'));
    }
}
