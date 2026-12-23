<?php

namespace App\Support\Contracts;

use App\Models\Contract;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * What follows from a contract's stored fields on a given day (v1.56.0). The one place for it: the page, the
 * reminders, the renewal command and the summaries all ask here, so they cannot disagree.
 *
 * Everything is a calendar day. "Today" is the day where the person is (`todayFor()`): a contract that ends on
 * the 14th is still running on the 14th and over on the 15th — in their time zone, not the server's.
 *
 * - end date: the stored `end_date`. An auto-renewing contract that is not cancelled never "ends": once its date
 *   has passed, the end of the term running today is meant (whole cycles later; `app:process-contracts` stores it).
 * - act by: end date − `notice_days`, the last day to cancel (or to renew something that does not renew itself).
 * - status: `active`, `cancelled` (cancelled, the term still runs), `ended`.
 * - cost per month = amount / cycle months, per year = amount × 12 / cycle months. A one-time payment (no cycle)
 *   has neither.
 */
final class ContractTerms
{
    public const ACTIVE = 'active';

    public const CANCELLED = 'cancelled';

    public const ENDED = 'ended';

    /** An auto-renewing contract without a billing cycle renews yearly. */
    public const DEFAULT_CYCLE = 12;

    private ?CarbonImmutable $end;

    private function __construct(private readonly Contract $contract, private readonly CarbonImmutable $today)
    {
        $end = $contract->end_date ? self::day($contract->end_date) : null;
        if ($end && $contract->auto_renews && ! $contract->cancelled_at && $end->lt($today)) {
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
        $contract = $this->contract;
        if ($contract->cancelled_at) {
            // cancelled without a known end: there is nothing left to run
            return $this->end && $this->end->gte($this->today) ? self::CANCELLED : self::ENDED;
        }

        return $this->end && ! $contract->auto_renews && $this->end->lt($this->today) ? self::ENDED : self::ACTIVE;
    }

    /** The day the term running today ends (it expires or renews then); null = open-ended. */
    public function endDate(): ?CarbonImmutable
    {
        return $this->end;
    }

    /** The last day to cancel (or to act on something that ends by itself). Only while there is something to do. */
    public function actBy(): ?CarbonImmutable
    {
        if (! $this->end || $this->status() !== self::ACTIVE) {
            return null;
        }

        return $this->end->subDays((int) $this->contract->notice_days);
    }

    /** The day the reminder is due: `reminder_days` before the act-by day. */
    public function remindOn(): ?CarbonImmutable
    {
        $actBy = $this->actBy();

        return $actBy && $this->contract->reminder_days !== null ? $actBy->subDays((int) $this->contract->reminder_days) : null;
    }

    /** Is the act-by day within the next `$days` days (today counts)? */
    public function needsAttention(int $days): bool
    {
        $actBy = $this->actBy();

        return $actBy !== null && $actBy->gte($this->today) && $actBy->lte($this->today->addDays(max(0, $days)));
    }

    /** Is the reminder due today: from the reminder day to the act-by day, both included. */
    public function reminderDue(): bool
    {
        $remindOn = $this->remindOn();

        return $remindOn !== null && $remindOn->lte($this->today) && $this->actBy()->gte($this->today);
    }

    public function monthlyCost(): ?float
    {
        return $this->recurring() ? (float) $this->contract->amount / $this->contract->cycle_months : null;
    }

    public function yearlyCost(): ?float
    {
        return $this->recurring() ? (float) $this->contract->amount * 12 / $this->contract->cycle_months : null;
    }

    /** Does it cost something again and again (an amount and a cycle)? */
    public function recurring(): bool
    {
        return $this->contract->amount !== null && (int) $this->contract->cycle_months > 0;
    }

    /**
     * What happens next, as the rest of a sentence about the contract: "renews on 14 Jan 2027. Cancel by
     * 15 Dec 2026." (reminders; pages word it themselves from `toArray()`).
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
        $notice = (int) $this->contract->notice_days > 0 && $actBy->gte($this->today) ? self::written($actBy) : null;

        return $this->contract->auto_renews
            ? "renews on {$end}.".($notice ? " Cancel by {$notice}." : '')
            : "ends on {$end}.".($notice ? " Act by {$notice}." : '');
    }

    /**
     * For pages and widgets: days are Y-m-d, `days_to_*` count from today (0 = today, negative = past).
     *
     * @return array{status: string, end_date: ?string, act_by: ?string, remind_on: ?string, days_to_end: ?int, days_to_act: ?int, monthly_cost: ?float, yearly_cost: ?float}
     */
    public function toArray(): array
    {
        $actBy = $this->actBy();
        $round = fn (?float $value) => $value === null ? null : round($value, 2);

        return [
            'status' => $this->status(),
            'end_date' => $this->end?->toDateString(),
            'act_by' => $actBy?->toDateString(),
            'remind_on' => $this->remindOn()?->toDateString(),
            'days_to_end' => $this->end ? $this->daysTo($this->end) : null,
            'days_to_act' => $actBy ? $this->daysTo($actBy) : null,
            'monthly_cost' => $round($this->monthlyCost()),
            'yearly_cost' => $round($this->yearlyCost()),
        ];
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
