<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\InteractsWithContracts;
use App\Models\Contract;
use App\Models\ContractCollection;
use App\Support\Contracts\Contracts;
use App\Support\Mcp\IdempotentRequest;
use App\Support\Mcp\ResourceLocator;
use App\Support\Mcp\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('Add a contract (something that runs and costs: a subscription, hosting, a domain, insurance, rent) or a warranty (a purchase covered until a day) to a workspace. kind is set once and never changes. Without `collection` the entry is personal: only the user sees it. A reminder is optional: reminder_amount + reminder_unit before the day to act (end_date minus notice_days; a warranty: its end), then every reminder_repeat_days, reminder_times in total — e.g. 3 months before, then every 3 days, 5 times; the user can stop a series. A warranty has no billing cycle, renewal, notice period, cancellation or payment method. request_id makes a retry safe: the same id returns the entry that was added (created false).')]
class CreateContractTool extends Tool
{
    use InteractsWithContracts;

    public function handle(Request $request): Response|ResponseFactory
    {
        $v = $request->validate([
            'workspace' => 'required|string',
            'kind' => 'required|string',
            'collection' => 'nullable|string|max:160',
            'request_id' => 'required|string|max:100',
        ]);
        $arguments = $request->all();
        $user = $request->user();

        return $this->guard(function () use ($user, $v, $arguments) {
            $workspace = $this->workspaceForUser($user, $v['workspace']);

            // where it goes decides who may add it: before anything else is looked at
            $target = trim((string) ($v['collection'] ?? ''));
            [$collections] = $this->contractCollections($user, $workspace);
            if ($target === '' || $this->meansNoCollection($collections, $target, 'personal')) {
                $this->authorizeFor($user, 'create', [ContractCollection::class, $workspace]);
                $collection = null;
            } else {
                $collection = $this->contractTarget($user, $collections, $target);
            }

            $input = $this->contractInput($arguments);
            $this->checkReminderInput($input);
            $data = Contracts::validatedInput(['kind' => $v['kind'], ...$input]);
            $document = isset($data['document']) ? Contracts::linkable($workspace, $user, $data['document']) : null;
            $attributes = [
                ...Arr::except($data, ['collection', 'document']),
                'workspace_id' => $workspace->id,
                'collection_id' => $collection?->id,
                'created_by' => $user->id,
                'document_id' => $document?->id,
            ];

            $run = IdempotentRequest::run($user, 'create_contract', $v['request_id'], $attributes,
                fn () => ['uuid' => Contract::create($attributes)->uuid]);

            $contract = Contract::query()->where('workspace_id', $workspace->id)->where('uuid', $run['result']['uuid'])->first();
            $contract?->setRelation('workspace', $workspace);
            $contract?->collection?->setRelation('workspace', $workspace);
            if (! $contract || ! $user->can('view', $contract)) {
                throw new ToolError('The entry this request_id added is no longer there. Use a new request_id to add it again.');
            }

            return Response::structured([
                'created' => ! $run['replayed'],
                'contract' => $this->contractSummaries($contract->newCollection([$contract]), $user, $workspace, withNotes: true)[0],
                'location' => ResourceLocator::locate($contract),
            ]);
        });
    }

    /** @return array<string, JsonSchema> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'created' => $schema->boolean()->description('false when this request_id had already added the entry.'),
            'contract' => $this->contractSchema($schema),
            'location' => ResourceLocator::outputSchema($schema),
        ];
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
            'kind' => $schema->string()->enum(['contract', 'warranty'])->required(),
            ...$this->contractArgs($schema, creating: true),
            'collection' => $schema->string()->description('A collection by name or uuid (see list_contracts). Leave out for a personal entry.'),
            'request_id' => $schema->string()->description('Unique id for this write; reuse only to retry it.')->required(),
        ];
    }
}
