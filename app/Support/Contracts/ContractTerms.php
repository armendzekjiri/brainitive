<?php

namespace App\Support\Contracts;

use App\Models\Contract;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * What follows from the stored fields of a contract or warranty on a given day (v1.56.0). The one place for it:
 * the page, the reminders, the renewal command, the summaries and the dashboard widgets all ask here, so they
 * cannot disagree.
 *
 * Everything is a calendar day. "Today" is the day where the person is (`todayFor()`): an entry that ends on the
 * 14th is still running on the 14th and over on the 15th — in their time zone, not the server's.
 *
 * - end date: the stored `end_date`. An auto-renewing contract that is not cancelled never "ends": once its date
 *   has passed, the end of the term running today is meant (whole cycles later; `app:process-contracts` stores it).
 * - day to act: a contract's end date − `notice_days`, the last day to cancel (or to renew something that does not
 *   renew itself); a warranty's end date.
 * - status: `active`, `cancelled` (a cancelled contract whose term still runs), `ended` (a warranty: expired).
 * - reminders: the first one `reminder_amount` `reminder_unit` before the day to act, then every
 *   `reminder_repeat_days` days, `reminder_times` in total — never after the day to act.
 * - cost per month = amount / cycle months, per year = amount × 12 / cycle months. A one-time payment (no cycle,
 *   every warranty) has neither.
 *
 * A warranty has no renewal, notice period or cancellation: whatever those columns hold is ignored for it.
 */
final class ContractTerms
{
    public const ACTIVE = 'active';

    public const CANCELLED = 'cancelled';

    public const ENDED = 'ended';

    /** An auto-renewing contract without a billing cycle renews yearly. */
    public const DEFAULT_CYCLE = 12;

    private readonly bool $warranty;

    private readonly bool $renews;

    private readonly bool $cancelled;

    private readonly ?CarbonImmutable $end;

    private function __construct(private readonly Contract $contract, private readonly CarbonImmutable $today)
    {
        $this->warranty = $contract->kind === Contract::WARRANTY;
        $this->cancelled = ! $this->warranty && $contract->cancelled_at !== null;
        $this->renews = ! $this->warranty && (bool) $contract->auto_renews;

        $end = $contract->end_date ? self::day($contract->end_date) : null;
        if ($end && $this->renews && ! $this->cancelled && $end->lt($today)) {
            $end = self::termEndOn($end, $contract->cycle_months, $today);
        }
        $this->end = $end;
    }

    /** @param  CarbonInterface|string  $today  a Y-m-d day, or a moment in the person's time zone */
    public static function of(Contract $contract, CarbonInterface|string $today): self
    {
        return new self($contract, self::day($today));
    }

    /** Today's calendar day (Y-m-d) where the person is; the app's time zone without a person. */
    public static function todayFor(?User $user): string
    {
        return now($user?->localTimezone() ?? config('app.timezone'))->toDateString();
    }

    /**
     * The end of the term that runs on `$today`, for a term that ended on `$end` and renews every `$cycleMonths`:
     * `$end` moved forward by whole cycles until it is not in the past. Counted from `$end` each time (never from
     * the step before), so the 31st stays the 31st in the months that have one.
     */
    public static function termEndOn(CarbonImmutable $end, ?int $cycleMonths, CarbonImmutable $today): CarbonImmutable
    {
        $months = $cycleMonths && $cycleMonths > 0 ? $cycleMonths : self::DEFAULT_CYCLE;
        if ($end->gte($today)) {
            return $end;
        }
        // skip the cycles that are certainly over (a contract nobody opened for years), then step
        $cycles = max(1, intdiv((int) floor($end->diffInMonths($today)), $months) - 1);
        while (($next = $end->addMonthsNoOverflow($cycles * $months))->lt($today)) {
            $cycles++;
        }

        return $next;
    }

    public function status(): string
    {
        if ($this->cancelled) {
            // cancelled without a known end: there is nothing left to run
            return $this->end && $this->end->gte($this->today) ? self::CANCELLED : self::ENDED;
        }

        return $this->end && ! $this->renews && $this->end->lt($this->today) ? self::ENDED : self::ACTIVE;
    }

    /** The day the term running today ends (it expires or renews then); null = open-ended. */
    public function endDate(): ?CarbonImmutable
    {
        return $this->end;
    }

    /** The last day to cancel, or the day something ends by itself (a warranty). Only while there is something to do. */
    public function actBy(): ?CarbonImmutable
    {
        if (! $this->end || $this->status() !== self::ACTIVE) {
            return null;
        }

        return $this->end->subDays($this->noticeDays());
    }

    /** Is the day to act within the next `$days` days (today counts)? */
    public function needsAttention(int $days): bool
    {
        $actBy = $this->actBy();

        return $actBy !== null && $actBy->gte($this->today) && $actBy->lte($this->today->addDays(max(0, $days)));
    }

    /**
     * Does it stop running within the next `$days` days (today counts): a warranty, a contract that does not renew
     * itself, a cancelled one? An auto-renewing contract does not end, it renews.
     */
    public function endsWithin(int $days): bool
    {
        return $this->end !== null
            && $this->status() !== self::ENDED
            && ($this->cancelled || ! $this->renews)
            && $this->end->lte($this->today->addDays(max(0, $days)));
    }

    // ── reminders ────────────────────────────────────────────────────────────────────────────

    /** The day of the first reminder: `reminder_amount` `reminder_unit` before the day to act. Months by the calendar. */
    public function firstReminderOn(): ?CarbonImmutable
    {
        $actBy = $this->actBy();
        $amount = $this->contract->reminder_amount;
        if (! $actBy || $amount === null) {
            return null;
        }

        return match ($this->contract->reminder_unit) {
            'months' => $actBy->subMonthsNoOverflow($amount), // 31 May − 3 months = 28 / 29 Feb
            'weeks' => $actBy->subWeeks($amount),
            default => $actBy->subDays($amount),
        };
    }

    /**
     * The days of this term's reminders, in order: the first one, then every `reminder_repeat_days` days,
     * `reminder_times` in total — without the ones that would fall after the day to act.
     *
     * @return list<CarbonImmutable> index n = the (n + 1)-th reminder
     */
    public function reminderDays(): array
    {
        $first = $this->firstReminderOn();
        if (! $first) {
            return [];
        }
        $actBy = $this->actBy();
        $every = (int) $this->contract->reminder_repeat_days;
        $times = $every > 0 ? max(1, (int) $this->contract->reminder_times) : 1;

        $days = [];
        for ($n = 0; $n < $times; $n++) {
            $day = $first->addDays($n * $every);
            if ($day->gt($actBy)) {
                break;
            }
            $days[] = $day;
        }

        return $days;
    }

    /** Did the person stop the reminders of the term that runs today? Another term reminds again. */
    public function remindersStopped(): bool
    {
        $stoppedFor = $this->contract->reminders_stopped_for;

        return $stoppedFor !== null && $this->end !== null && self::day($stoppedFor)->equalTo($this->end);
    }

    /** Which of this term's reminders went out last (1-based); 0 = none yet. */
    public function lastReminderNumber(): int
    {
        $for = $this->contract->last_reminder_for;

        return $for !== null && $this->end !== null && self::day($for)->equalTo($this->end) ? (int) $this->contract->last_reminder_number : 0;
    }

    /**
     * The reminder that is due today: the index (0-based) of the latest one whose day has come. null when there is
     * none — no reminders, not their time yet, stopped, or the day to act has passed. Earlier ones that were missed
     * (the scheduler was down) are not caught up: one reminder, the latest.
     */
    public function reminderDue(): ?int
    {
        if ($this->remindersStopped()) {
            return null;
        }
        $due = null;
        foreach ($this->reminderDays() as $n => $day) {
            if ($day->gt($this->today)) {
                break;
            }
            $due = $n;
        }

        // reminderDays() ends on the day to act, and that is over when actBy() < today
        return $due !== null && $this->actBy()->gte($this->today) ? $due : null;
    }

    /** The day the next reminder goes out: today when one is due and has not been sent, else the next one ahead. */
    public function nextReminderOn(): ?CarbonImmutable
    {
        if ($this->remindersStopped()) {
            return null;
        }
        $due = $this->reminderDue();
        if ($due !== null && $due + 1 > $this->lastReminderNumber()) {
            return $this->today;
        }
        foreach ($this->reminderDays() as $day) {
            if ($day->gt($this->today)) {
                return $day;
            }
        }

        return null;
    }

    // ── cost ─────────────────────────────────────────────────────────────────────────────────

    public function monthlyCost(): ?float
    {
        return $this->recurring() ? (float) $this->contract->amount / $this->contract->cycle_months : null;
    }

    public function yearlyCost(): ?float
    {
        return $this->recurring() ? (float) $this->contract->amount * 12 / $this->contract->cycle_months : null;
    }

    /** Does it cost something again and again (a contract with an amount and a cycle)? */
    public function recurring(): bool
    {
        return ! $this->warranty && $this->contract->amount !== null && (int) $this->contract->cycle_months > 0;
    }

    // ── words ────────────────────────────────────────────────────────────────────────────────

    /**
     * What happens next, as the rest of a sentence about a contract: "renews on 14 Jan 2027. Cancel by
     * 15 Dec 2026." (pages word it themselves from `toArray()`).
     */
    public function sentence(): string
    {
        $end = $this->end ? self::written($this->end) : null;
        $status = $this->status();
        if ($status === self::ENDED) {
            return $end ? "ended on {$end}." : 'has ended.';
        }
        if ($status === self::CANCELLED) {
            return "is cancelled and ends on {$end}.";
        }
        if ($end === null) {
            return 'has no end date.';
        }
        $actBy = $this->actBy();
        $notice = $this->noticeDays() > 0 && $actBy->gte($this->today) ? self::written($actBy) : null;

        return $this->renews
            ? "renews on {$end}.".($notice ? " Cancel by {$notice}." : '')
            : "ends on {$end}.".($notice ? " Act by {$notice}." : '');
    }

    /**
     * The whole sentence, for reminders: "“Hetzner server” renews on 14 Jan 2027. Cancel by 15 Dec 2026." /
     * "The warranty for “Bosch dishwasher” ends on 14 Mar 2028."
     */
    public function headline(): string
    {
        $name = '“'.$this->contract->name.'”';
        if (! $this->warranty) {
            return $name.' '.$this->sentence();
        }
        if ($this->end === null) {
            return "The warranty for {$name} has no end date.";
        }

        return "The warranty for {$name} ".($this->status() === self::ENDED ? 'ended' : 'ends').' on '.self::written($this->end).'.';
    }

    /**
     * For pages and widgets: days are Y-m-d, `days_to_*` count from today (0 = today, negative = past).
     * `reminders` is null without a reminder; else what this term's reminders are doing.
     *
     * @return array{status: string, end_date: ?string, act_by: ?string, days_to_end: ?int, days_to_act: ?int, monthly_cost: ?float, yearly_cost: ?float, reminders: ?array{total: int, sent: int, first_on: ?string, next_on: ?string, stopped: bool}}
     */
    public function toArray(): array
    {
        $actBy = $this->actBy();
        $round = fn (?float $value) => $value === null ? null : round($value, 2);

        return [
            'status' => $this->status(),
            'end_date' => $this->end?->toDateString(),
            'act_by' => $actBy?->toDateString(),
            'days_to_end' => $this->end ? $this->daysTo($this->end) : null,
            'days_to_act' => $actBy ? $this->daysTo($actBy) : null,
            'monthly_cost' => $round($this->monthlyCost()),
            'yearly_cost' => $round($this->yearlyCost()),
            'reminders' => $this->contract->reminder_amount === null ? null : [
                // how many this term has (fewer than asked for when the day to act comes first); 0 = nothing to remind of
                'total' => count($this->reminderDays()),
                'sent' => $this->lastReminderNumber(),
                'first_on' => $this->firstReminderOn()?->toDateString(),
                'next_on' => $this->nextReminderOn()?->toDateString(),
                'stopped' => $this->remindersStopped(),
            ],
        ];
    }

    private function noticeDays(): int
    {
        return $this->warranty ? 0 : (int) $this->contract->notice_days;
    }

    private function daysTo(CarbonImmutable $day): int
    {
        return (int) round($this->today->diffInDays($day, false));
    }

    /** A calendar day without a time zone: the Y-m-d of the value, at midnight UTC. */
    public static function day(CarbonInterface|string $value): CarbonImmutable
    {
        $ymd = $value instanceof CarbonInterface ? $value->toDateString() : substr($value, 0, 10);

        return CarbonImmutable::createFromFormat('!Y-m-d', $ymd, 'UTC');
    }

    /** "14 Jan 2027" */
    public static function written(CarbonInterface $day): string
    {
        return $day->format('j M Y');
    }
}
