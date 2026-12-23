<?php

namespace App\Support\Contracts;

use App\Models\Contract;
use App\Models\ContractCollection;
use App\Models\Document;
use App\Models\User;
use App\Models\Workspace;
use App\Policies\ContractCollectionPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Contracts & warranties (v1.56.0): what runs in a workspace and when it ends. Lists, what a page shows of an
 * entry, the overview (what is running, what ends soon, what needs attention), validation and the hand-over when
 * someone leaves. Callers authorize first (ContractPolicy / ContractCollectionPolicy). Dates, reminders and money
 * are derived by ContractTerms, here they are only collected.
 *
 * For dashboard widgets: `upcoming()` and `costSummary()`, both limited to what the user may open.
 */
final class Contracts
{
    /** A list shows at most this many contracts (sorted in PHP: the order follows derived dates). */
    public const LIST_LIMIT = 500;

    /** "Needs attention": the act-by day is within this many days. */
    public const ATTENTION_DAYS = 60;

    /** Offered first in the currency list. */
    public const COMMON_CURRENCIES = ['EUR', 'USD', 'GBP', 'CHF'];

    /** ISO 4217 codes a contract may have. Amounts are never converted between them. */
    public const CURRENCIES = [
        'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BGN', 'BHD', 'BIF', 'BMD', 'BND',
        'BOB', 'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHF', 'CLP', 'CNY', 'COP', 'CRC', 'CUP', 'CVE', 'CZK', 'DJF',
        'DKK', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB', 'EUR', 'FJD', 'FKP', 'GBP', 'GEL', 'GHS', 'GIP', 'GMD', 'GNF', 'GTQ', 'GYD', 'HKD',
        'HNL', 'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IQD', 'IRR', 'ISK', 'JMD', 'JOD', 'JPY', 'KES', 'KGS', 'KHR', 'KMF', 'KPW', 'KRW',
        'KWD', 'KYD', 'KZT', 'LAK', 'LBP', 'LKR', 'LRD', 'LSL', 'LYD', 'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR',
        'MVR', 'MWK', 'MXN', 'MYR', 'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'OMR', 'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN',
        'PYG', 'QAR', 'RON', 'RSD', 'RUB', 'RWF', 'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP', 'SLE', 'SOS', 'SRD', 'SSP', 'STN',
        'SYP', 'SZL', 'THB', 'TJS', 'TMT', 'TND', 'TOP', 'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'UGX', 'USD', 'UYU', 'UZS', 'VES', 'VND',
        'VUV', 'WST', 'XAF', 'XCD', 'XOF', 'XPF', 'YER', 'ZAR', 'ZMW', 'ZWG',
    ];

    /** The fields of an entry a request may set (everything but its kind, where it lives and the linked document). */
    private const FIELDS = [
        'name', 'provider', 'reference', 'amount', 'currency', 'cycle_months', 'start_date', 'end_date', 'auto_renews',
        'notice_days', 'cancelled_at', 'url', 'payment_method', 'notes',
        'reminder_amount', 'reminder_unit', 'reminder_repeat_days', 'reminder_times',
    ];

    /** What a warranty does not have: kept empty whatever a request sends. */
    private const NOT_FOR_WARRANTIES = ['cycle_months' => null, 'auto_renews' => false, 'notice_days' => null, 'cancelled_at' => null, 'payment_method' => null];

    /** What the form offers when a reminder is switched on: 3 months before, then every 3 days, 5 in total. */
    public const REMINDER_DEFAULTS = ['reminder_amount' => 3, 'reminder_unit' => 'months', 'reminder_repeat_days' => 3, 'reminder_times' => 5];

    /** @return list<string> the common ones first, then the rest by code */
    public static function currencies(): array
    {
        return [...self::COMMON_CURRENCIES, ...array_values(array_diff(self::CURRENCIES, self::COMMON_CURRENCIES))];
    }

    /**
     * Validation of an entry's fields. `$partial`: an update that sends only what changes.
     *
     * @return array<string, list<mixed>>
     */
    /** The longest notice period, and the earliest first reminder per unit (three years). */
    public const MAX_NOTICE_DAYS = 730;

    public const MAX_REMINDER_LEAD = ['days' => 1095, 'weeks' => 156, 'months' => 36];

    public static function rules(bool $partial = false): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:160'],
            'provider' => ['nullable', 'string', 'max:160'],
            'reference' => ['nullable', 'string', 'max:120'],
            // what the column holds: 10 digits before the point, 2 after
            'amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'currency' => ['nullable', 'string', Rule::in(self::CURRENCIES)],
            'cycle_months' => ['nullable', 'integer', Rule::in(Contract::CYCLES)],
            // years a database can store and a person can mean (PostgreSQL has no year 0)
            'start_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:2200-01-01'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:2200-01-01'],
            'auto_renews' => ['boolean'],
            'notice_days' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_NOTICE_DAYS],
            'cancelled_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:2200-01-01'],
            // a link people click: web addresses only, never javascript: or data:
            'url' => ['nullable', 'string', 'max:2000', 'url:http,https'],
            'payment_method' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:5000'],
            // the first reminder: so many days / weeks / months before the day to act; empty = no reminder
            'reminder_amount' => ['nullable', 'integer', 'min:1', 'max:999'],
            'reminder_unit' => ['nullable', Rule::in(Contract::REMINDER_UNITS)],
            // then every N days (empty = only once), so many in total
            'reminder_repeat_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'reminder_times' => ['nullable', 'integer', 'min:1', 'max:20'],
            'collection' => ['nullable', 'uuid'],
            'document' => ['nullable', 'uuid'],
        ];

        return $partial
            ? array_map(fn (array $rule) => ['sometimes', ...$rule], $rules)
            // what an entry is, is said once, when it is created
            : [...$rules, 'kind' => ['required', Rule::in(Contract::KINDS)]];
    }

    /**
     * The validated fields of a new entry (with its `kind`), or the changes to `$contract` (never its kind).
     * `collection` and `document` (uuids) are returned as sent, for the controller to resolve against what the
     * user may open. A warranty never gets what it does not have (cycle, renewal, notice period, cancellation).
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validated(Request $request, ?Contract $contract = null): array
    {
        return self::validatedInput($request->all(), $contract);
    }

    /**
     * The same validation for input that is not an HTTP request (the MCP tools).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validatedInput(array $input, ?Contract $contract = null): array
    {
        if (is_string($input['currency'] ?? null)) {
            $input['currency'] = strtoupper(trim($input['currency']));
        }

        $validator = Validator::make($input, self::rules($contract !== null), [
            'url.url' => 'Enter a web address that starts with http:// or https://.',
            'currency.in' => 'Choose a currency from the list.',
            'kind.in' => 'Choose a contract or a warranty.',
            'cycle_months.in' => 'Choose a billing cycle from the list.',
            'reminder_unit.in' => 'Choose days, weeks or months.',
        ]);
        // the first reminder comes three years before at most (the hourly command looks that far ahead for everyone)
        $validator->after(function ($validator) use ($contract) {
            $data = $validator->getData();
            $amount = array_key_exists('reminder_amount', $data) ? $data['reminder_amount'] : $contract?->reminder_amount;
            $unit = (array_key_exists('reminder_unit', $data) ? $data['reminder_unit'] : $contract?->reminder_unit) ?? 'days';
            $most = self::MAX_REMINDER_LEAD[$unit] ?? null;
            if (! $validator->errors()->hasAny(['reminder_amount', 'reminder_unit']) && is_numeric($amount) && $most !== null && (int) $amount > $most) {
                $validator->errors()->add('reminder_amount', "The first reminder can be up to {$most} {$unit} before.");
            }
        });
        // the term cannot end before it started: against the stored day when only one of them is sent
        $validator->after(function ($validator) use ($contract) {
            if ($validator->errors()->hasAny(['start_date', 'end_date'])) {
                return;
            }
            $data = $validator->getData();
            $start = array_key_exists('start_date', $data) ? $data['start_date'] : $contract?->start_date?->toDateString();
            $end = array_key_exists('end_date', $data) ? $data['end_date'] : $contract?->end_date?->toDateString();
            if ($start && $end && $end < $start) {
                $validator->errors()->add('end_date', 'It cannot end before it started.');
            }
        });
        $data = $validator->validate();

        $fields = array_intersect_key($data, array_flip(self::FIELDS));
        if (array_key_exists('currency', $fields) && $fields['currency'] === null) {
            unset($fields['currency']); // the column is never empty: keep what is stored (or the default)
        }
        if (array_key_exists('auto_renews', $fields)) {
            $fields['auto_renews'] = (bool) $fields['auto_renews'];
        }
        $kind = $contract?->kind ?? $data['kind'];
        if ($kind === Contract::WARRANTY) {
            $fields = [...array_diff_key($fields, self::NOT_FOR_WARRANTIES), ...($contract ? array_intersect_key(self::NOT_FOR_WARRANTIES, $fields) : self::NOT_FOR_WARRANTIES)];
        }
        $fields = self::reminderFields($fields, $contract);

        return [...($contract ? [] : ['kind' => $kind]), ...$fields, ...array_intersect_key($data, array_flip(['collection', 'document']))];
    }

    /**
     * The four reminder columns as one consistent setting, from what was sent on top of what is stored: no amount =
     * no reminder at all; without "every N days" there is exactly one; a single reminder repeats nothing.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function reminderFields(array $fields, ?Contract $contract): array
    {
        $keys = ['reminder_amount', 'reminder_unit', 'reminder_repeat_days', 'reminder_times'];
        if (array_intersect_key($fields, array_flip($keys)) === [] && $contract !== null) {
            return $fields; // an update that is not about the reminder
        }
        $now = fn (string $key) => array_key_exists($key, $fields) ? $fields[$key] : $contract?->getAttribute($key);
        if ($now('reminder_amount') === null) {
            return [...$fields, 'reminder_amount' => null, 'reminder_unit' => null, 'reminder_repeat_days' => null, 'reminder_times' => 1];
        }
        $every = $now('reminder_repeat_days');
        $times = (int) ($now('reminder_times') ?? 1);
        $repeats = $every !== null && $times > 1;

        return [
            ...$fields,
            'reminder_amount' => (int) $now('reminder_amount'),
            'reminder_unit' => $now('reminder_unit') ?? 'days',
            'reminder_repeat_days' => $repeats ? (int) $every : null,
            'reminder_times' => $repeats ? $times : 1,
        ];
    }

    /**
     * The document a contract is linked to, by uuid: one of this workspace that the user may open. Anything else
     * is the same validation error, so the form never says whether a document exists.
     *
     * @throws ValidationException
     */
    public static function linkable(Workspace $workspace, User $user, string $uuid): Document
    {
        $document = Document::query()->select(['id', 'uuid', 'workspace_id', 'collection_id', 'created_by', 'title'])
            ->where('workspace_id', $workspace->id)->where('uuid', $uuid)->first();
        if (! $document || ! $user->can('view', $document)) {
            throw ValidationException::withMessages(['document' => 'Choose a document you can open.']);
        }

        return $document;
    }

    /**
     * Store changes to an entry (the web form and the MCP `update_contract`).
     *
     * Another reminder series (its lead, its rhythm, the notice period it counts from): what was sent of the old
     * one says nothing about this one. A changed end date is a new term anyway.
     *
     * @param  array<string, mixed>  $changes  columns, already validated and resolved
     */
    public static function save(Contract $contract, array $changes): void
    {
        if ($changes === []) {
            return;
        }
        $contract->fill($changes);
        if ($contract->isDirty(['notice_days', 'reminder_amount', 'reminder_unit', 'reminder_repeat_days', 'reminder_times'])) {
            $contract->forceFill(['last_reminder_for' => null, 'last_reminder_number' => null]);
        }
        $contract->save();
    }

    /**
     * "Stop reminding me": no more reminders for the term that runs today (the next term reminds again).
     * False when the entry has no end date: there is nothing to stop then.
     */
    public static function stopReminders(Contract $contract, User $user): bool
    {
        $end = ContractTerms::of($contract, ContractTerms::todayFor($user))->endDate();
        if ($end === null) {
            return false;
        }
        $contract->update(['reminders_stopped_for' => $end->toDateString()]);

        return true;
    }

    public static function resumeReminders(Contract $contract): void
    {
        $contract->update(['reminders_stopped_for' => null]);
    }

    /**
     * The entries of a view: `in` = "personal", a collection's uuid, or nothing (everything the user may see);
     * `kind` = contract | warranty, or nothing (both). `$collection` is one the caller already checked the user may
     * open. Words are matched in name, provider, reference and notes.
     *
     * @param  array{in?: ?string, kind?: ?string, q?: ?string}  $filters
     */
    public static function listed(Workspace $workspace, User $user, array $filters, ?ContractCollection $collection): Builder
    {
        $query = Contract::query()->where('workspace_id', $workspace->id);

        // the direct predicate where the place says who sees it (the planner then uses the place's index)
        if (($filters['in'] ?? null) === 'personal') {
            $query->whereNull('collection_id')->where('created_by', $user->id);
        } elseif ($collection) {
            $query->where('collection_id', $collection->id);
        } else {
            $query->visibleTo($user);
        }
        if (in_array($filters['kind'] ?? null, Contract::KINDS, true)) {
            $query->where('kind', $filters['kind']);
        }
        if (($q = trim((string) ($filters['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn ($w) => $w
                ->whereLike('name', $like)
                ->orWhereLike('provider', $like)
                ->orWhereLike('reference', $like)
                ->orWhereLike('notes', $like));
        }

        return $query;
    }

    /**
     * Contracts as the pages show them, in the order they matter: what needs a decision soonest first, then the
     * rest by the day their term ends, open-ended ones after that, ended ones last.
     *
     * @param  EloquentCollection<int, Contract>  $contracts  of one workspace, each one the user may open
     * @return list<array<string, mixed>>
     */
    public static function present(EloquentCollection $contracts, User $user, Workspace $workspace, ?string $today = null): array
    {
        if ($contracts->isEmpty()) {
            return [];
        }
        $today ??= ContractTerms::todayFor($user);
        $contracts->loadMissing(['collection:id,uuid,name,color,visibility,workspace_id,created_by', 'creator:id,name']);

        $access = self::accessMap($workspace, $user, $contracts->pluck('collection')->filter()->unique('id')->values());
        // linked documents are named only to people who may open them: one query for the whole list
        $documentIds = $contracts->pluck('document_id')->filter()->unique()->values();
        $documents = $documentIds->isEmpty() ? collect() : Document::query()->whereIn('id', $documentIds)
            ->where('workspace_id', $workspace->id)->visibleTo($user)->get(['id', 'uuid', 'title'])->keyBy('id');

        $rows = $contracts->map(function (Contract $contract) use ($user, $workspace, $today, $access, $documents) {
            $terms = ContractTerms::of($contract, $today)->toArray();
            $warranty = $contract->isWarranty();
            $collection = $contract->collection;
            $role = $collection ? ($access[$collection->id] ?? 'viewer') : ($contract->created_by === $user->id ? 'manager' : 'viewer');
            $document = $contract->document_id ? ($documents[$contract->document_id] ?? null) : null;

            return [
                'uuid' => $contract->uuid,
                'kind' => $warranty ? Contract::WARRANTY : Contract::CONTRACT,
                'name' => $contract->name,
                'provider' => $contract->provider,
                'reference' => $contract->reference,
                'amount' => $contract->amount === null ? null : (float) $contract->amount,
                'currency' => $contract->currency,
                'cycle_months' => $warranty ? null : $contract->cycle_months,
                'start_date' => $contract->start_date?->toDateString(),
                // the end of the term that runs today (an auto-renewing contract's stored day moved forward)
                'end_date' => $terms['end_date'],
                'auto_renews' => ! $warranty && $contract->auto_renews,
                'notice_days' => $warranty ? null : $contract->notice_days,
                'cancelled_at' => $warranty ? null : $contract->cancelled_at?->toDateString(),
                // the reminder as it is set; what this term's reminders are doing is `reminders`
                'reminder_amount' => $contract->reminder_amount,
                'reminder_unit' => $contract->reminder_unit,
                'reminder_repeat_days' => $contract->reminder_repeat_days,
                'reminder_times' => $contract->reminder_times,
                'reminders' => $terms['reminders'],
                'url' => self::safeUrl($contract->url),
                'payment_method' => $contract->payment_method,
                'notes' => $contract->notes,
                'status' => $terms['status'],
                'act_by' => $terms['act_by'],
                'days_to_end' => $terms['days_to_end'],
                'days_to_act' => $terms['days_to_act'],
                'monthly_cost' => $terms['monthly_cost'],
                'yearly_cost' => $terms['yearly_cost'],
                'collection' => $collection ? ['uuid' => $collection->uuid, 'name' => $collection->name, 'color' => $collection->color, 'visibility' => $collection->visibility] : null,
                'creator' => $contract->creator ? ['id' => $contract->creator->id, 'name' => $contract->creator->name] : null,
                'document' => $document ? ['uuid' => $document->uuid, 'title' => $document->title, 'url' => route('documents.show', [$workspace->slug, $document->uuid])] : null,
                // a scan is linked, but this reader may not open it: the page says so without naming it
                'document_hidden' => $contract->document_id !== null && $document === null,
                'can' => [
                    'update' => in_array($role, ['manager', 'editor'], true),
                    'personal' => $contract->created_by === $user->id,
                    // the reminders are the creator's: they stop them, and so does anyone who may change the entry
                    'stop' => $contract->created_by === $user->id || in_array($role, ['manager', 'editor'], true),
                ],
                'show_url' => route('contracts.show', [$workspace->slug, $contract->uuid]),
            ];
        })->all();

        usort($rows, self::order(...));

        return $rows;
    }

    /**
     * The ids of the first `$limit` entries in the order of the list, from rows that carry only what the order
     * needs (COST_COLUMNS, notice_days, name): for a place with more entries than the list shows.
     *
     * @param  EloquentCollection<int, Contract>  $slim
     * @return list<int>
     */
    public static function mostUrgent(EloquentCollection $slim, string $today, int $limit): array
    {
        $rows = $slim->map(fn (Contract $contract) => [...ContractTerms::of($contract, $today)->toArray(), 'id' => $contract->id, 'name' => (string) $contract->name])->all();
        usort($rows, self::order(...));

        return array_column(array_slice($rows, 0, $limit), 'id');
    }

    /** @param  array<string, mixed>  $a  @param  array<string, mixed>  $b */
    private static function order(array $a, array $b): int
    {
        $rank = fn (array $row) => match (true) {
            $row['status'] === ContractTerms::ENDED => 3,
            $row['end_date'] === null => 2,
            default => 1,
        };
        // running contracts by the next day that matters: the act-by day while it is ahead, else the end of the term
        $day = fn (array $row) => $row['status'] === ContractTerms::ENDED ? null
            : ($row['act_by'] !== null && $row['days_to_act'] >= 0 ? $row['act_by'] : $row['end_date']);

        return [$rank($a)] <=> [$rank($b)]
            ?: ($rank($a) === 3 ? strcmp((string) $b['end_date'], (string) $a['end_date']) : strcmp((string) $day($a), (string) $day($b)))
            ?: strcasecmp($a['name'], $b['name']);
    }

    /**
     * What needs attention next: running contracts and valid warranties the user may open whose day to act (the
     * last day to cancel, or the day they end) is within `$days` days, soonest first. Each entry is as `present()`
     * gives it (`kind`, name, provider, cost, `status`, `auto_renews`, `end_date`, `act_by`, `days_to_act`, `show_url`, …).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function upcoming(User $user, Workspace $workspace, int $days = self::ATTENTION_DAYS): Collection
    {
        $today = ContractTerms::todayFor($user);
        $due = Contract::query()->where('workspace_id', $workspace->id)->visibleTo($user)
            ->whereNotNull('end_date')
            // only what decides it; the few that need attention are then loaded in full
            ->get([...self::COST_COLUMNS, 'notice_days'])
            ->filter(fn (Contract $contract) => ContractTerms::of($contract, $today)->needsAttention($days))
            ->pluck('id');

        return collect(self::present(Contract::query()->whereIn('id', $due)->get(), $user, $workspace, $today))->sortBy([['act_by', 'asc'], ['name', 'asc']])->values();
    }

    /**
     * What is running among what the user may open, and what the running contracts cost per currency (never
     * converted): the ones with an amount and a billing cycle. Ended contracts, one-time payments and warranties
     * count in neither sum. `running` = contracts that are not over, `warranties` = warranties that still hold.
     *
     * @return array{today: string, running: int, warranties: int, totals: list<array{currency: string, monthly: float, yearly: float, contracts: int}>}
     */
    public static function costSummary(User $user, Workspace $workspace): array
    {
        return self::summarize(
            Contract::query()->where('workspace_id', $workspace->id)->visibleTo($user)->get(self::COST_COLUMNS),
            ContractTerms::todayFor($user),
        );
    }

    /** What the cost of an entry and its status are computed from. */
    public const COST_COLUMNS = ['id', 'kind', 'amount', 'currency', 'cycle_months', 'end_date', 'auto_renews', 'cancelled_at'];

    /**
     * @param  Collection<int, Contract>  $contracts
     * @return array{today: string, running: int, warranties: int, totals: list<array{currency: string, monthly: float, yearly: float, contracts: int}>}
     */
    public static function summarize(Collection $contracts, string $today): array
    {
        $running = 0;
        $warranties = 0;
        $totals = [];
        foreach ($contracts as $contract) {
            $terms = ContractTerms::of($contract, $today);
            if ($terms->status() === ContractTerms::ENDED) {
                continue;
            }
            if ($contract->isWarranty()) {
                $warranties++;

                continue;
            }
            $running++;
            if (! $terms->recurring()) {
                continue;
            }
            $totals[$contract->currency] ??= ['currency' => $contract->currency, 'monthly' => 0.0, 'yearly' => 0.0, 'contracts' => 0];
            $totals[$contract->currency]['monthly'] += $terms->monthlyCost();
            $totals[$contract->currency]['yearly'] += $terms->yearlyCost();
            $totals[$contract->currency]['contracts']++;
        }
        // the currency most contracts are in first
        usort($totals, fn (array $a, array $b) => [$b['contracts'], $a['currency']] <=> [$a['contracts'], $b['currency']]);

        return [
            'today' => $today,
            'running' => $running,
            'warranties' => $warranties,
            'totals' => array_map(fn (array $total) => [...$total, 'monthly' => round($total['monthly'], 2), 'yearly' => round($total['yearly'], 2)], $totals),
        ];
    }

    /**
     * Each collection's access for the user (manager | editor | viewer) in two queries, as
     * ContractCollection::accessOf() computes it one by one.
     *
     * @param  Collection<int, ContractCollection>  $collections
     * @return array<int, string>
     */
    public static function accessMap(Workspace $workspace, User $user, Collection $collections): array
    {
        if ($collections->isEmpty()) {
            return [];
        }
        $role = $user->workspaceRole($workspace);
        $admin = in_array($role, ContractCollectionPolicy::ADMIN_ROLES, true);
        $invited = DB::table('contract_collection_collaborators')->where('user_id', $user->id)
            ->whereIn('contract_collection_id', $collections->pluck('id'))->pluck('role', 'contract_collection_id');

        $map = [];
        foreach ($collections as $collection) {
            $map[$collection->id] = match (true) {
                $admin || $collection->created_by === $user->id => 'manager',
                ($invited[$collection->id] ?? null) === 'editor' => 'editor',
                $collection->visibility === 'workspace' && $role === 'editor' => 'editor',
                default => 'viewer',
            };
        }

        return $map;
    }

    /** Delete a collection with every contract in it. */
    public static function deleteCollection(ContractCollection $collection): void
    {
        // again until none is left: a contract added meanwhile must not become its creator's personal one when the
        // collection row goes (collection_id is set null then). Through the model, so the search index follows.
        do {
            $collection->contracts()->lazyById(200)->each(fn (Contract $contract) => $contract->delete());
        } while ($collection->contracts()->exists());
        $collection->delete();
    }

    /**
     * Someone leaves the workspace (removed, or their account is deleted): their collections and their personal
     * contracts go to the workspace owner, so nothing stays where nobody can open it.
     */
    public static function handOver(Workspace $workspace, int $fromUserId): void
    {
        $owner = (int) $workspace->owner_id;
        if ($owner === 0 || $owner === $fromUserId) {
            return;
        }
        $theirs = DB::table('contract_collections')->where('workspace_id', $workspace->id)->where('created_by', $fromUserId)->pluck('id');
        DB::table('contract_collections')->whereIn('id', $theirs)->update(['created_by' => $owner]);
        // the new owner of a collection is not also "invited" to it
        DB::table('contract_collection_collaborators')->whereIn('contract_collection_id', $theirs)->where('user_id', $owner)->delete();
        // only personal contracts change hands (through the model: the search index keeps who may find them);
        // contracts in a collection keep their creator's name
        Contract::where('workspace_id', $workspace->id)->where('created_by', $fromUserId)->whereNull('collection_id')
            ->lazyById(200)
            ->each(fn (Contract $contract) => $contract->update(['created_by' => $owner]));
        DB::table('contract_collection_collaborators')
            ->where('user_id', $fromUserId)
            ->whereIn('contract_collection_id', DB::table('contract_collections')->where('workspace_id', $workspace->id)->select('id'))
            ->delete();
    }

    /** How often a contract is paid, in words. */
    public const CYCLE_LABELS = [1 => 'monthly', 3 => 'quarterly', 6 => 'every 6 months', 12 => 'yearly', 24 => 'every 2 years'];

    /**
     * "Hetzner · 12.00 EUR monthly" for notifications (pages format money in the reader's locale); a warranty: where
     * it was bought and the price. null without both.
     */
    public static function costLine(Contract $contract): ?string
    {
        $cost = $contract->amount === null ? null
            : number_format((float) $contract->amount, 2, '.', ',').' '.$contract->currency.($contract->isWarranty() ? '' : ' '.(self::CYCLE_LABELS[$contract->cycle_months] ?? 'once'));
        $parts = array_filter([$contract->provider, $cost], fn (?string $part) => $part !== null && $part !== '');

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /** A stored link is only given to a page when it is a web address (rows written before a rule changed, imports). */
    private static function safeUrl(?string $url): ?string
    {
        return is_string($url) && preg_match('~^https?://~i', $url) ? $url : null;
    }
}
