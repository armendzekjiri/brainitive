<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\InteractsWithContracts;
use App\Models\Contract;
use App\Support\Contracts\Contracts;
use App\Support\Contracts\ContractTerms;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List the contracts (subscriptions, hosting, domains, insurance, rent: what runs and costs) and warranties (purchases covered until a day) of a workspace that the user may open, sorted by what needs a decision first. Narrow with `in` ("personal" = the user\'s own entries outside any collection, or a collection by name or uuid), `kind`, `status`, `q` (name, provider, reference, notes) and `attention_within_days` (only entries whose last day to act — the end date minus the notice period — falls within that many days: "what do I have to cancel or renew soon?"). Also returns the collections, and the running cost per month and year for each currency. Dates and "days to" are in the user\'s time zone.')]
class ListContractsTool extends Tool
{
    use InteractsWithContracts;

    private const DEFAULT_LIMIT = 50;

    public function handle(Request $request): Response|ResponseFactory
    {
        $v = $request->validate([
            'workspace' => 'required|string',
            'in' => 'nullable|string|max:160',
            'kind' => 'nullable|string|in:contract,warranty',
            'status' => 'nullable|string|in:active,cancelled,ended',
            'q' => 'nullable|string|max:200',
            'attention_within_days' => 'nullable|integer|min:0|max:1095',
            'limit' => 'nullable|integer|min:1|max:200',
        ]);
        $user = $request->user();

        return $this->guard(function () use ($user, $v) {
            $workspace = $this->workspaceForUser($user, $v['workspace']);
            [$collections, $access] = $this->contractCollections($user, $workspace);
            $today = ContractTerms::todayFor($user);

            $in = trim((string) ($v['in'] ?? ''));
            $personal = $in !== '' && $this->meansNoCollection($collections, $in, 'personal');
            $active = $in === '' || $personal ? null : $this->contractCollectionFor($collections, $in);
            $place = ['in' => $personal ? 'personal' : ''];
            $filters = $place + ['kind' => $v['kind'] ?? '', 'q' => trim((string) ($v['q'] ?? ''))];

            // only what decides the order and the filters; the ones that are answered are then loaded in full
            $slim = Contracts::listed($workspace, $user, $filters, $active)->get([...Contracts::COST_COLUMNS, 'notice_days', 'name']);
            if (($status = $v['status'] ?? null) !== null) {
                $slim = $slim->filter(fn (Contract $c) => ContractTerms::of($c, $today)->status() === $status)->values();
            }
            if (($days = $v['attention_within_days'] ?? null) !== null) {
                $slim = $slim->filter(fn (Contract $c) => ContractTerms::of($c, $today)->needsAttention((int) $days))->values();
            }
            $limit = (int) ($v['limit'] ?? self::DEFAULT_LIMIT);
            $shown = Contract::query()->whereIn('id', Contracts::mostUrgent($slim, $today, $limit))->get();
            $shown->each(fn (Contract $contract) => $contract->setRelation('workspace', $workspace));

            // the totals are about the open place (everything, personal, a collection), whatever the list is narrowed by
            $summary = Contracts::summarize(Contracts::listed($workspace, $user, $place, $active)->get(Contracts::COST_COLUMNS), $today);

            $counts = Contract::query()->where('workspace_id', $workspace->id)->visibleTo($user)->whereNotNull('collection_id')
                ->selectRaw('collection_id, count(*) as n')->groupBy('collection_id')->pluck('n', 'collection_id')->all();

            return Response::structured([
                'workspace' => $workspace->name,
                'today' => $today,
                'contracts' => $this->contractSummaries($shown, $user, $workspace),
                'count' => $shown->count(),
                'matching' => $slim->count(),
                'running_contracts' => (int) $summary['running'],
                'running_warranties' => (int) $summary['warranties'],
                'cost' => array_map(fn (array $total) => [
                    'currency' => (string) $total['currency'],
                    'monthly' => (float) $total['monthly'],
                    'yearly' => (float) $total['yearly'],
                    'contracts' => (int) $total['contracts'],
                ], $summary['totals']),
                'personal_entries' => Contract::query()->where('workspace_id', $workspace->id)->whereNull('collection_id')->where('created_by', $user->id)->count(),
                'collections' => $this->contractCollectionSummaries($collections, $access, $counts),
                'url' => route('contracts.index', $workspace->slug),
            ]);
        });
    }

    /** @return array<string, JsonSchema> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string(),
            'today' => $schema->string()->description('YYYY-MM-DD in the user\'s time zone: what "days to" count from.'),
            'contracts' => $schema->array()->items($this->contractSchema($schema)),
            'count' => $schema->integer()->description('Entries in this answer.'),
            'matching' => $schema->integer()->description('Entries that match; more than count = raise limit or narrow down.'),
            'running_contracts' => $schema->integer()->description('Contracts of this place that have not ended.'),
            'running_warranties' => $schema->integer(),
            'cost' => $schema->array()->items($schema->object([
                'currency' => $schema->string(),
                'monthly' => $schema->number(),
                'yearly' => $schema->number(),
                'contracts' => $schema->integer(),
            ]))->description('What the running, recurring contracts of this place cost, per currency (never converted).'),
            'personal_entries' => $schema->integer()->description('The user\'s own entries outside any collection.'),
            'collections' => $schema->array()->items($this->contractCollectionSchema($schema)),
            'url' => $schema->string()->description('The Contracts & warranties page in Brainitive.'),
        ];
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
            'in' => $schema->string()->description('"personal" or a collection by name or uuid. Leave out for everything the user may open.'),
            'kind' => $schema->string()->enum(['contract', 'warranty']),
            'status' => $schema->string()->enum(['active', 'cancelled', 'ended']),
            'q' => $schema->string()->description('Words in the name, provider, reference or notes.'),
            'attention_within_days' => $schema->integer()->description('Only entries whose last day to act is within this many days (0 = today).'),
            'limit' => $schema->integer()->description('How many entries, 1–200. Default 50, the most urgent first.'),
        ];
    }
}
