<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\DocumentController;
use App\Mcp\Tools\Concerns\InteractsWithDocuments;
use App\Models\DocumentCollection;
use App\Support\Mcp\ResourceLocator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('Create a collection for documents in a workspace\'s paperless archive (like a folder: "Invoices", "Insurance"). visibility "private" (default: only the user and people they invite in the app) or "workspace" (every member reads it, editors add to it). A name the user can already open returns that collection unchanged (created false), so it is safe to repeat. Then move documents into it with update_document.')]
class CreateDocumentCollectionTool extends Tool
{
    use InteractsWithDocuments;

    public function handle(Request $request): Response|ResponseFactory
    {
        $v = $request->validate([
            'workspace' => 'required|string',
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:1000',
            'visibility' => 'nullable|string',
        ]);
        $user = $request->user();

        return $this->guard(function () use ($user, $v) {
            $workspace = $this->workspaceForUser($user, $v['workspace']);
            [$collections, $access] = $this->documentCollections($user, $workspace);

            $name = trim($v['name']);
            $existing = $collections->first(fn (DocumentCollection $c) => $this->sameName($c->name, $name));
            if ($existing) {
                return $this->result(false, $existing, $access[$existing->id] ?? 'viewer');
            }

            $this->authorizeFor($user, 'create', [DocumentCollection::class, $workspace]);
            $fields = Validator::make([
                'name' => $name,
                'description' => ($v['description'] ?? '') === '' ? null : $v['description'],
                'visibility' => $v['visibility'] ?? 'private',
            ], DocumentController::collectionRules())->validate();

            $collection = DocumentCollection::create([
                ...$fields,
                'workspace_id' => $workspace->id,
                'created_by' => $user->id,
                'position' => (int) $workspace->documentCollections()->max('position') + 1,
            ]);
            $collection->setRelation('workspace', $workspace);

            return $this->result(true, $collection, 'manager');
        });
    }

    private function result(bool $created, DocumentCollection $collection, string $access): Response|ResponseFactory
    {
        return Response::structured([
            'created' => $created,
            'collection' => $this->documentCollectionSummaries($collection->newCollection([$collection]), [$collection->id => $access], [$collection->id => $created ? 0 : $collection->documents()->count()])[0],
            'location' => ResourceLocator::locate($collection),
        ]);
    }

    /** @return array<string, JsonSchema> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'created' => $schema->boolean()->description('false when a collection with that name already existed (returned unchanged).'),
            'collection' => $this->documentCollectionSchema($schema),
            'location' => ResourceLocator::outputSchema($schema),
        ];
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
            'name' => $schema->string()->description('Collection name (≤ 120 characters).')->required(),
            'description' => $schema->string()->description('What belongs in it (≤ 1000 characters).'),
            'visibility' => $schema->string()->enum(['private', 'workspace'])->description('private (default) or workspace.'),
        ];
    }
}
