<?php

namespace App\Console\Commands;

use App\Models\Contract;
use App\Notifications\ContractReminderNotification;
use App\Support\Contracts\Contracts;
use App\Support\Contracts\ContractTerms;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Contracts (v1.56.0), run every hour:
 *
 * - **Renewals.** An auto-renewing contract that is not cancelled and whose `end_date` has passed gets the end
 *   of the term that runs today: moved forward by whole cycles (12 months without a cycle), over as many missed
 *   terms as there are. Pages already show that day (ContractTerms); this stores it.
 * - **Reminders.** `contract_reminder` to the person who added the contract, from 08:00 on the reminder day
 *   (act-by day − `reminder_days`) until the act-by day, once per contract and term (`sent_item_reminders`,
 *   key `contract:<id>:<end of the term>`). Only while they can still open the contract.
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
        $due = fn () => Contract::query()->whereNotNull('reminder_days')->whereNull('cancelled_at')->whereNotNull('end_date')->whereNotNull('created_by');
        // the earliest a reminder can be due before the end of a term, over all contracts
        $horizon = (int) $due()->max(DB::raw('coalesce(notice_days, 0) + reminder_days'));

        $sent = 0;
        $due()
            // ±1 day covers every time zone; a term that is over needs no reminder
            ->whereBetween('end_date', [now()->subDay()->toDateString(), now()->addDays($horizon + 1)->toDateString()])
            ->with(['creator', 'workspace', 'collection.workspace'])
            ->lazyById(200)
            ->each(function (Contract $contract) use (&$sent) {
                $user = $contract->creator;
                $workspace = $contract->workspace;
                if (! $user || ! $workspace) {
                    return;
                }
                $localNow = now($user->localTimezone());
                $terms = ContractTerms::of($contract, $localNow);
                if ($localNow->hour < self::REMIND_FROM_HOUR || ! $terms->reminderDue()) {
                    return;
                }
                // the name goes out in the notification: only to someone who can still open the contract
                if (! $user->can('view', $contract)) {
                    return;
                }
                $key = "contract:{$contract->id}:{$terms->endDate()->toDateString()}";
                if (DB::table('sent_item_reminders')->where('user_id', $user->id)->where('reminder_key', $key)->exists()) {
                    return;
                }

                $user->notify(new ContractReminderNotification($contract, $workspace, $terms->sentence(), Contracts::costLine($contract)));
                DB::table('sent_item_reminders')->insertOrIgnore(['user_id' => $user->id, 'reminder_key' => $key, 'created_at' => now()]);
                $sent++;
            });

        return $sent;
    }
}
