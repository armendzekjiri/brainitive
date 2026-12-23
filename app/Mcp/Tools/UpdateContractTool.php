<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\InteractsWithContracts;
use App\Models\ContractCollection;
use App\Support\Contracts\Contracts;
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
#[Description('Change a contract or warranty: only the fields you pass change (an empty string clears a text or date field). Typical changes: a new end_date after a renewal, cancelled_at when the user cancelled, a new price, another reminder (changing the reminder or the notice period starts the series again). `collection` moves it: a collection by name or uuid, or "personal" (only the person who added it can make it personal). The kind (contract / warranty) cannot be changed, and no tool deletes an entry.')]
class UpdateContractTool extends Tool
{
    use InteractsWithContracts;

    public function handle(Request $request): Response|ResponseFactory
    {
        $v = $request->validate([
            'workspace' => 'required|string',
            'contract' => 'required|string|max:64',
            'collection' => 'sometimes|nullable|string|max:160',
        ]);
        $arguments = $request->all();
        $user = $request->user();

        return $this->guard(function () use ($user, $v, $arguments) {
            $workspace = $this->workspaceForUser($user, $v['workspace']);
            $contract = $this->contractFor($user, $workspace, $v['contract']);
            $this->authorizeFor($user, 'update', $contract);

            $input = $this->contractInput($arguments);
            $this->checkReminderInput($input, $contract);
            $data = Contracts::validatedInput($input, $contract);
            $changes = Arr::except($data, ['collection', 'document']);

            $target = trim((string) ($v['collection'] ?? ''));
            [$collections] = $target === '' ? [collect()] : $this->contractCollections($user, $workspace);
            if ($target !== '' && $this->meansNoCollection($collections, $target, 'personal')) {
                // personal means "only its creator": nobody else can make it that — and only someone who may add
                // entries of their own (a viewer invited to one collection as editor may not)
                if ($contract->created_by !== $user->id) {
                    throw new ToolError('Only the person who added an entry can make it personal.');
                }
                if ($contract->collection_id !== null) {
                    $this->authorizeFor($user, 'create', [ContractCollection::class, $workspace]);
                }
                $changes['collection_id'] = null;
            } elseif ($target !== '') {
                $changes['collection_id'] = $this->contractTarget($user, $collections, $target)->id;
            }
            if (array_key_exists('document', $data)) {
                $changes['document_id'] = $data['document'] === null ? null : Contracts::linkable($workspace, $user, $data['document'])->id;
            }

            // everything is resolved: now write
            Contracts::save($contract, $changes);

            $contract = $contract->fresh()->setRelation('workspace', $workspace);
            $contract->collection?->setRelation('workspace', $workspace);

            return Response::structured([
                'updated' => $changes !== [],
                'contract' => $this->contractSummaries($contract->newCollection([$contract]), $user, $workspace, withNotes: true)[0],
                'location' => ResourceLocator::locate($contract),
            ]);
        });
    }

    /** @return array<string, JsonSchema> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'updated' => $schema->boolean()->description('false when nothing to change was passed.'),
            'contract' => $this->contractSchema($schema),
            'location' => ResourceLocator::outputSchema($schema),
        ];
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
            'contract' => $schema->string()->description('The uuid of the contract or warranty (from list_contracts).')->required(),
            ...$this->contractArgs($schema, creating: false),
            'collection' => $schema->string()->description('Move it: a collection by name or uuid, or "personal".'),
        ];
    }
}
