<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Contract;
use App\Models\ContractCollection;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Contracts\Contracts;
use App\Support\Contracts\ContractTerms;
use App\Support\Mcp\ToolError;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Shared bits of the MCP tools for contracts and warranties (v1.56.2): find a collection or an entry the user
 * may open and describe entries the same way everywhere. Everything derived (status, the day to act, cost,
 * the reminder series) comes from `Contracts::present()` / `ContractTerms`, as on the page; who may do what is
 * ContractPolicy / ContractCollectionPolicy. Something the user may not open answers like something that does
 * not exist.
 */
trait InteractsWithContracts
{
    use InteractsWithBrainitive;

    /**
     * The collections of the workspace the user may open, with their access (manager | editor | viewer).
     *
     * @return array{0: Collection<int, ContractCollection>, 1: array<int, string>}
     */
    protected function contractCollections(User $user, Workspace $workspace): array
    {
        $collections = $workspace->contractCollections()->visibleTo($user)->orderBy('position')->orderBy('id')->get();
        $collections->each(fn (ContractCollection $collection) => $collection->setRelation('workspace', $workspace));

        return [$collections, Contracts::accessMap($workspace, $user, $collections)];
    }

    /**
     * A collection by uuid or name (any case) among the ones the user may open.
     *
     * @param  Collection<int, ContractCollection>  $collections
     *
     * @throws ToolError
     */
    protected function contractCollectionFor(Collection $collections, string $reference): ContractCollection
    {
        $reference = trim($reference);
        $found = Str::isUuid($reference)
            ? $collections->firstWhere('uuid', strtolower($reference))
            : $collections->first(fn (ContractCollection $c) => $this->sameName($c->name, $reference));
        if (! $found) {
            $names = $collections->pluck('name')->map(fn ($name) => '"'.$name.'"')->implode(', ');

            throw new ToolError("No contract collection \"{$reference}\" that you can open. ".($names === '' ? 'There are no collections yet: create_contract_collection adds one.' : "Collections: {$names}."));
        }

        return $found;
    }

    /**
     * A contract or warranty of the workspace by uuid that the user may open (ContractPolicy::view).
     *
     * @throws ToolError
     */
    protected function contractFor(User $user, Workspace $workspace, string $uuid): Contract
    {
        $uuid = strtolower(trim($uuid));
        $contract = Str::isUuid($uuid) ? Contract::query()->where('workspace_id', $workspace->id)->where('uuid', $uuid)->first() : null;
        if ($contract) {
            $contract->setRelation('workspace', $workspace);
            $contract->collection?->setRelation('workspace', $workspace);
        }
        if (! $contract || ! $user->can('view', $contract)) {
            throw new ToolError('No contract or warranty with that uuid in this workspace. Call list_contracts to see them and their uuids.');
        }

        return $contract;
    }

    /**
     * Entries as the tools describe them, in the page's order (what needs a decision first).
     *
     * @param  EloquentCollection<int, Contract>  $contracts
     * @return list<array<string, mixed>>
     */
    protected function contractSummaries(EloquentCollection $contracts, User $user, Workspace $workspace, bool $withNotes = false): array
    {
        $today = ContractTerms::todayFor($user);
        $headlines = $contracts->mapWithKeys(fn (Contract $contract) => [$contract->uuid => ContractTerms::of($contract, $today)->headline()]);

        return array_map(function (array $row) use ($headlines, $withNotes) {
            $reminders = $row['reminders'];

            return [
                'uuid' => $row['uuid'],
                'kind' => $row['kind'],
                'name' => $row['name'],
                'summary' => (string) ($headlines[$row['uuid']] ?? ''),
                'status' => $row['status'],
                'provider' => $row['provider'] ?? '',
                'reference' => $row['reference'] ?? '',
                'amount' => $row['amount'],
                'currency' => $row['currency'] ?? '',
                'billing' => $row['kind'] === Contract::WARRANTY || $row['amount'] === null ? '' : (Contracts::CYCLE_LABELS[$row['cycle_months']] ?? 'once'),
                'monthly_cost' => $row['monthly_cost'],
                'yearly_cost' => $row['yearly_cost'],
                'start_date' => $row['start_date'] ?? '',
                'end_date' => $row['end_date'] ?? '',
                'auto_renews' => (bool) $row['auto_renews'],
                'notice_days' => $row['notice_days'],
                'act_by' => $row['act_by'] ?? '',
                'days_to_act' => $row['days_to_act'],
                'days_to_end' => $row['days_to_end'],
                'cancelled_at' => $row['cancelled_at'] ?? '',
                'reminder' => [
                    'set' => $row['reminder_amount'] !== null,
                    'first' => $row['reminder_amount'] === null ? '' : $row['reminder_amount'].' '.$row['reminder_unit'].' before',
                    'repeat_every_days' => (int) ($row['reminder_repeat_days'] ?? 0),
                    'times' => $row['reminder_amount'] === null ? 0 : (int) $row['reminder_times'],
                    'sent' => (int) ($reminders['sent'] ?? 0),
                    'of' => (int) ($reminders['total'] ?? 0),
                    'next_on' => $reminders['next_on'] ?? '',
                    'stopped' => (bool) ($reminders['stopped'] ?? false),
                ],
                'collection' => $row['collection']['name'] ?? '',
                'collection_uuid' => $row['collection']['uuid'] ?? '',
                'personal' => $row['collection'] === null,
                'link' => $row['url'] ?? '',
                'payment_method' => $row['payment_method'] ?? '',
                'document' => $row['document']['title'] ?? '',
                'document_uuid' => $row['document']['uuid'] ?? '',
                'notes' => $withNotes ? ($row['notes'] ?? '') : '',
                'added_by' => $row['creator']['name'] ?? '',
                'can_update' => (bool) $row['can']['update'],
                'can_stop_reminders' => (bool) $row['can']['stop'],
                'url' => $row['show_url'],
            ];
        }, Contracts::present($contracts, $user, $workspace, $today));
    }

    protected function contractSchema(JsonSchema $schema)
    {
        return $schema->object([
            'uuid' => $schema->string(),
            'kind' => $schema->string()->description('contract (runs, costs, can renew) | warranty (a purchase covered until a day)'),
            'name' => $schema->string(),
            'summary' => $schema->string()->description('One sentence: what happens when, e.g. "“Hetzner server” renews on 14 Jan 2027. Cancel by 15 Dec 2026."'),
            'status' => $schema->string()->description('active | cancelled (ends at the end of the term) | ended'),
            'provider' => $schema->string()->description('The company, or where it was bought. Empty when not set.'),
            'reference' => $schema->string()->description('Contract / customer / serial number.'),
            'amount' => $schema->number()->nullable()->description('Price per billing period (a warranty: the purchase price). null when not set.'),
            'currency' => $schema->string(),
            'billing' => $schema->string()->description('monthly | quarterly | every 6 months | yearly | every 2 years | once. Empty for warranties and entries without a price.'),
            'monthly_cost' => $schema->number()->nullable(),
            'yearly_cost' => $schema->number()->nullable(),
            'start_date' => $schema->string()->description('YYYY-MM-DD, or empty.'),
            'end_date' => $schema->string()->description('YYYY-MM-DD: the day the term that runs today ends (an auto-renewing contract: its next renewal). Empty = no end.'),
            'auto_renews' => $schema->boolean(),
            'notice_days' => $schema->integer()->nullable()->description('Notice period in days. null for warranties and when not set.'),
            'act_by' => $schema->string()->description('YYYY-MM-DD: the last day to act (end date minus the notice period). Empty without an end date.'),
            'days_to_act' => $schema->integer()->nullable()->description('Days until act_by; negative = passed.'),
            'days_to_end' => $schema->integer()->nullable(),
            'cancelled_at' => $schema->string()->description('YYYY-MM-DD the contract was cancelled on, or empty.'),
            'reminder' => $schema->object([
                'set' => $schema->boolean(),
                'first' => $schema->string()->description('e.g. "3 months before" the day to act.'),
                'repeat_every_days' => $schema->integer()->description('0 = only once.'),
                'times' => $schema->integer()->description('How many reminders the series has.'),
                'sent' => $schema->integer()->description('How many of this term were sent.'),
                'of' => $schema->integer()->description('How many this term gets (fewer than times when the day to act comes first).'),
                'next_on' => $schema->string()->description('YYYY-MM-DD of the next reminder, or empty.'),
                'stopped' => $schema->boolean()->description('Stopped for the running term ("Stop reminding me").'),
            ]),
            'collection' => $schema->string()->description('Name of its collection. Empty for a personal entry.'),
            'collection_uuid' => $schema->string(),
            'personal' => $schema->boolean()->description('In no collection: only the person who added it sees it.'),
            'link' => $schema->string()->description('The web address stored with it (customer portal, product page).'),
            'payment_method' => $schema->string(),
            'document' => $schema->string()->description('Title of the linked document (the scanned contract or receipt), when the user may open it.'),
            'document_uuid' => $schema->string()->description('For get_document.'),
            'notes' => $schema->string()->description('Only in get_contract and after a write.'),
            'added_by' => $schema->string()->description('The reminders go to this person.'),
            'can_update' => $schema->boolean(),
            'can_stop_reminders' => $schema->boolean(),
            'url' => $schema->string()->description('Opens the entry in Brainitive.'),
        ]);
    }

    /**
     * @param  Collection<int, ContractCollection>  $collections
     * @param  array<int, string>  $access
     * @param  array<int|string, int>  $counts  entries per collection id
     * @return list<array<string, mixed>>
     */
    protected function contractCollectionSummaries(Collection $collections, array $access, array $counts = []): array
    {
        return $collections->map(fn (ContractCollection $collection) => [
            'uuid' => $collection->uuid,
            'name' => $collection->name,
            'description' => $collection->description ?? '',
            'visibility' => $collection->visibility,
            'access' => $access[$collection->id] ?? 'viewer',
            'entries' => (int) ($counts[$collection->id] ?? 0),
        ])->values()->all();
    }

    protected function contractCollectionSchema(JsonSchema $schema)
    {
        return $schema->object([
            'uuid' => $schema->string(),
            'name' => $schema->string(),
            'description' => $schema->string(),
            'visibility' => $schema->string()->description('private (its creator and the people invited) | workspace (every member)'),
            'access' => $schema->string()->description('What you may do: manager (rename, share, delete) | editor (add and change entries) | viewer'),
            'entries' => $schema->integer()->description('Contracts and warranties in it.'),
        ]);
    }

    /** Tool argument → column of an entry (`link` is the stored web address; `url` is the entry's own page). */
    private const CONTRACT_INPUT = [
        'name', 'provider', 'reference', 'amount', 'currency', 'cycle_months', 'start_date', 'end_date', 'auto_renews', 'notice_days',
        'cancelled_at', 'link', 'payment_method', 'notes', 'reminder_amount', 'reminder_unit', 'reminder_repeat_days', 'reminder_times', 'document',
    ];

    private const ZERO_IS_NONE = ['cycle_months', 'reminder_amount', 'reminder_repeat_days'];

    /**
     * The entry fields of a tool call as `Contracts::validatedInput()` reads them: only the passed ones, an empty
     * string = cleared (as an emptied form field on the page).
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function contractInput(array $arguments): array
    {
        $input = [];
        foreach (self::CONTRACT_INPUT as $key) {
            if (array_key_exists($key, $arguments)) {
                $value = is_string($arguments[$key]) ? trim($arguments[$key]) : $arguments[$key];
                // numbers have no empty string: 0 says "none" where 0 means nothing else
                $none = $value === '' || (in_array($key, self::ZERO_IS_NONE, true) && ($value === 0 || $value === '0'));
                $input[$key === 'link' ? 'url' : $key] = $none ? null : $value;
            }
        }

        return $input;
    }

    /** @return array<string, mixed> */
    protected function contractArgs(JsonSchema $schema, bool $creating): array
    {
        $clear = $creating ? '' : ' Empty string clears it.';

        return [
            'name' => $creating ? $schema->string()->description('What it is, e.g. "Hetzner server", "Bosch dishwasher" (≤ 160 characters).')->required() : $schema->string()->description('New name (≤ 160 characters).'),
            'provider' => $schema->string()->description('The company, or where it was bought (≤ 160 characters).'.$clear),
            'reference' => $schema->string()->description('Contract / customer / serial number (≤ 120 characters).'.$clear),
            'amount' => $schema->number()->description('Price per billing period; for a warranty the purchase price. At most 2 decimals.'),
            'currency' => $schema->string()->description('ISO code, e.g. EUR, USD, CHF. Default: EUR.'),
            'cycle_months' => $schema->integer()->description('Contracts only: months between two payments: 1 (monthly), 3, 6, 12 (yearly) or 24. 0 or left out = paid once.'),
            'start_date' => $schema->string()->description('YYYY-MM-DD: start of the contract, or the day of purchase.'.$clear),
            'end_date' => $schema->string()->description('YYYY-MM-DD: the day the current term ends (the next renewal), or the last day of the warranty.'.$clear),
            'auto_renews' => $schema->boolean()->description('Contracts only: it renews itself for another billing cycle unless cancelled.'),
            'notice_days' => $schema->integer()->description('Contracts only: notice period in days (0–730). The day to act is end_date minus this.'),
            'cancelled_at' => $schema->string()->description('Contracts only: YYYY-MM-DD it was cancelled on; it then ends at end_date.'.$clear),
            'link' => $schema->string()->description('A web address (https://…): customer portal, product page.'.$clear),
            'payment_method' => $schema->string()->description('Contracts only, e.g. "Visa …4242", "SEPA" (≤ 80 characters).'.$clear),
            'notes' => $schema->string()->description('Notes (≤ 5000 characters).'.$clear),
            'reminder_amount' => $schema->integer()->description('The first reminder comes this many reminder_unit before the day to act.'.($creating ? ' Leave out for no reminder.' : ' 0 switches the reminder off.')),
            'reminder_unit' => $schema->string()->enum(['days', 'weeks', 'months'])->description('Unit of reminder_amount. Default days.'),
            'reminder_repeat_days' => $schema->integer()->description('Then again every this many days (1–90). 0 or left out = one reminder only.'),
            'reminder_times' => $schema->integer()->description('How many reminders in total (1–20), with reminder_repeat_days.'),
            'document' => $schema->string()->description('uuid of a document of this workspace (list_documents): the scanned contract or the receipt.'.($creating ? '' : ' Empty string removes the link.')),
        ];
    }

    /**
     * Where a new or moved entry goes: a collection the user may add to (ContractCollectionPolicy::contribute).
     *
     * @param  Collection<int, ContractCollection>  $collections  the ones the user may open
     *
     * @throws ToolError|AuthorizationException
     */
    protected function contractTarget(User $user, Collection $collections, string $reference): ContractCollection
    {
        $collection = $this->contractCollectionFor($collections, $reference);
        $this->authorizeFor($user, 'contribute', $collection);

        return $collection;
    }

    /**
     * A reminder that is only half said is refused. The page always sends the whole design; a tool call sends some
     * of it, and `Contracts::validatedInput()` would quietly make "every 3 days" one reminder, or none.
     *
     * @param  array<string, mixed>  $input  from contractInput()
     *
     * @throws ToolError
     */
    protected function checkReminderInput(array $input, ?Contract $contract = null): void
    {
        $now = fn (string $key) => array_key_exists($key, $input) ? $input[$key] : $contract?->getAttribute($key);
        $said = fn (string $key) => ($input[$key] ?? null) !== null;

        if ($now('reminder_amount') === null) {
            if ($said('reminder_unit') || $said('reminder_repeat_days') || $said('reminder_times')) {
                throw new ToolError('There is no reminder to shape: pass reminder_amount (how many reminder_unit before the day to act the first reminder comes) too.');
            }

            return;
        }
        $repeats = $now('reminder_repeat_days') !== null;
        $times = (int) ($now('reminder_times') ?? 1);
        if ($said('reminder_repeat_days') && $times < 2) {
            throw new ToolError('reminder_repeat_days needs reminder_times (2–20): how many reminders in total. For one reminder only, leave reminder_repeat_days out.');
        }
        if ($said('reminder_times') && (int) $input['reminder_times'] > 1 && ! $repeats) {
            throw new ToolError('reminder_times needs reminder_repeat_days (1–90): how many days lie between two reminders.');
        }
    }
}
