<?php

namespace App\Console\Commands;

use App\Models\Contract;
use App\Models\User;
use App\Notifications\ContractReminderNotification;
use App\Support\Contracts\Contracts;
use App\Support\Contracts\ContractTerms;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Contracts & warranties (v1.56.0), run every hour:
 *
 * - **Renewals.** An auto-renewing contract that is not cancelled and whose `end_date` has passed gets the end
 *   of the term that runs today: moved forward by whole cycles (12 months without a cycle), over as many missed
 *   terms as there are. Pages already show that day (ContractTerms); this stores it. Warranties never renew.
 * - **Reminders.** `contract_reminder` to the person who added the entry, as they designed it: the first one N
 *   days / weeks / months before the day to act, then every N days, so many in total (ContractTerms::reminderDays).
 *   From 08:00 where they are; each one once (`sent_item_reminders`, key `contract:<id>:<end of the term>:<n>`);
 *   at most one per entry and run — after days without a run only the latest one that is due, never a burst; none
 *   after the day to act, none once they chose "Stop reminding me" for the term, and only while they can still
 *   open the entry. A new term (after a renewal) starts the series again.
 *
 * Every day is a calendar day in that person's time zone (`User::localTimezone()`); the app runs in UTC. Running
 * it again changes and sends nothing new.
 */
class ProcessContracts extends Command
{
    protected $signature = 'app:process-contracts';

    protected $description = 'Move auto-renewing contracts to their next term and send contract reminders';

    /** Reminders go out from this local hour, not at midnight. */
    private const REMIND_FROM_HOUR = 8;

    public function handle(): int
    {
        $renewed = $this->renew();
        $reminded = $this->remind();

        $this->info("Renewed {$renewed} contract(s), sent {$reminded} contract reminder(s).");

        return self::SUCCESS;
    }

    private function renew(): int
    {
        $renewed = 0;
        Contract::query()
            ->where('kind', Contract::CONTRACT)
            ->where('auto_renews', true)
            ->whereNull('cancelled_at')
            // "passed" somewhere on earth: the exact day is decided per contract below
            ->where('end_date', '<=', now()->addDay()->toDateString())
            ->with('creator:id,timezone')
            ->lazyById(200)
            ->each(function (Contract $contract) use (&$renewed) {
                $stored = ContractTerms::day($contract->end_date);
                $next = ContractTerms::termEndOn($stored, $contract->cycle_months, ContractTerms::day(ContractTerms::todayFor($contract->creator)));
                if ($next->equalTo($stored)) {
                    return;
                }
                // only the day changes: no model event (search does not index it), and never over an edit made meanwhile
                $renewed += DB::table('contracts')->where('id', $contract->id)->where('end_date', $stored->toDateString())
                    ->update(['end_date' => $next->toDateString()]);
            });

        return $renewed;
    }

    private function remind(): int
    {
        $due = fn () => Contract::query()->whereNotNull('reminder_amount')->whereNotNull('end_date');
        // the earliest a first reminder can come before the end of a term, in days, over all entries (a month: 31
        // at most). Validation caps both parts (Contracts::rules), so one entry cannot widen this to decades.
        $horizon = (int) $due()->max(DB::raw("coalesce(notice_days, 0) + reminder_amount * (case reminder_unit when 'months' then 31 when 'weeks' then 7 else 1 end)"));

        $sent = 0;
        $due()
            // ±1 day covers every time zone; a term that is over needs no reminder
            ->whereBetween('end_date', [now()->subDay()->toDateString(), now()->addDays($horizon + 1)->toDateString()])
            ->with(['creator', 'workspace', 'collection.workspace', 'collection.creator'])
            ->lazyById(200)
            ->each(function (Contract $contract) use (&$sent) {
                if (! $contract->workspace) {
                    return;
                }
                foreach ($this->recipients($contract) as $user) {
                    $outcome = $this->remindOne($contract, $user);
                    if ($outcome === null) {
                        continue; // this person cannot open it: the next one in line
                    }
                    $sent += $outcome;

                    return;
                }
            });

        return $sent;
    }

    /**
     * Who is reminded, in order: the person who added the entry; when they are gone (left the workspace, deleted
     * their account, lost the collection), the collection's owner — a hand-over gives collections to the workspace
     * owner, so a shared entry is never left without anyone to remind.
     *
     * @return list<User>
     */
    private function recipients(Contract $contract): array
    {
        $people = array_filter([$contract->creator, $contract->collection?->creator]);

        return array_values(array_unique($people, SORT_REGULAR));
    }

    /** null: this person may not open the entry. Else how many reminders went out (0 or 1). */
    private function remindOne(Contract $contract, User $user): ?int
    {
        $localNow = now($user->localTimezone());
        $terms = ContractTerms::of($contract, $localNow);
        // the latest reminder whose day has come: one per run, whatever was missed before it
        $n = $terms->reminderDue();
        // cheap answers first — this runs every hour for every entry inside its reminder window
        if ($n === null || $localNow->hour < self::REMIND_FROM_HOUR || $terms->lastReminderNumber() >= $n + 1) {
            return 0;
        }
        // the name goes out in the notification: only to someone who can still open the entry
        if (! $user->can('view', $contract)) {
            return null;
        }
        $term = $terms->endDate()->toDateString();
        // by the reminder's day, not its place in the series: a series that was changed (another lead, another
        // notice period) has other days, and those remind again
        $key = "contract:{$contract->id}:{$term}:".$terms->reminderDays()[$n]->toDateString();
        // claim it first: two runs side by side send one reminder, not two
        $claimed = DB::table('sent_item_reminders')->insertOrIgnore(['user_id' => $user->id, 'reminder_key' => $key, 'created_at' => now()]) > 0;
        if ($claimed) {
            $user->notify(new ContractReminderNotification($contract, $contract->workspace, $terms->headline(), Contracts::costLine($contract), $n + 1, count($terms->reminderDays())));
        }
        // what the page says ("Reminder 2 of 5 sent"): a query update, the entry itself did not change
        DB::table('contracts')->where('id', $contract->id)->update(['last_reminder_for' => $term, 'last_reminder_number' => $n + 1]);

        return $claimed ? 1 : 0;
    }
}
