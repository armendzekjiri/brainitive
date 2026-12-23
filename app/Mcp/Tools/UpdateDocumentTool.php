<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\InteractsWithDocuments;
use App\Support\Documents\Documents;
use App\Support\Mcp\ResourceLocator;
use App\Support\Mcp\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('Change a document of the paperless archive: its title, the date on it, the sender, the notes, its tags (the list replaces the tags; unknown names become new tags) and where it lies (`collection`: a collection by name or uuid, or "inbox" to move it back to the inbox of the person who uploaded it). Only the fields you pass change; pass an empty string to clear the date, sender or notes. The file and its read text cannot be changed, and no tool deletes a document.')]
class UpdateDocumentTool extends Tool
{
    use InteractsWithDocuments;

    public function handle(Request $request): Response|ResponseFactory
    {
        $v = $request->validate([
            'workspace' => 'required|string',
            'document' => 'required|string|max:64',
            'collection' => 'sometimes|nullable|string|max:160',
        ]);
        $input = array_intersect_key($request->all(), array_flip(['title', 'document_date', 'sender', 'notes', 'tags']));
        $user = $request->user();

        return $this->guard(function () use ($user, $v, $input) {
            $workspace = $this->workspaceForUser($user, $v['workspace']);
            $document = $this->documentFor($user, $workspace, $v['document'], withText: false);
            $this->authorizeFor($user, 'update', $document);

            // what the page's request does before it validates: no spaces around a value, and an emptied field
            // (also one of spaces only) is cleared
            foreach (['title', 'document_date', 'sender', 'notes'] as $key) {
                if (is_string($input[$key] ?? null)) {
                    $input[$key] = trim($input[$key]) === '' ? null : trim($input[$key]);
                }
            }
            $data = Validator::make($input, Documents::editRules())->validate();
            $changes = array_intersect_key($data, array_flip(['title', 'document_date', 'sender', 'notes']));

            $target = trim((string) ($v['collection'] ?? ''));
            if ($target !== '') {
                [$collections] = $this->documentCollections($user, $workspace);
                if ($this->meansNoCollection($collections, $target, 'inbox')) {
                    // back to an inbox: only its uploader has one for it
                    if ($document->created_by !== $user->id) {
                        throw new ToolError('Only the person who uploaded a document can move it back to their inbox.');
                    }
                    $changes['collection_id'] = null;
                } else {
                    $collection = $this->documentCollectionFor($collections, $target);
                    $this->authorizeFor($user, 'contribute', $collection);
                    $changes['collection_id'] = $collection->id;
                }
            }

            // everything is resolved: now write
            if ($changes !== []) {
                $document->update($changes);
            }
            if (array_key_exists('tags', $data)) {
                Documents::syncTags($document, $data['tags']);
            }

            // same instance: every changed column is on it already, and the text is never read
            $document->unsetRelation('collection')->unsetRelation('tags');
            $document->load(['collection:id,uuid,name,workspace_id', 'tags', 'creator:id,name']);
            $document->collection?->setRelation('workspace', $workspace);

            return Response::structured([
                'updated' => $changes !== [] || array_key_exists('tags', $data),
                'document' => $this->documentSummary($document, $workspace),
                'location' => ResourceLocator::locate($document),
            ]);
        });
    }

    /** @return array<string, JsonSchema> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'updated' => $schema->boolean()->description('false when nothing to change was passed.'),
            'document' => $this->documentSchema($schema),
            'location' => ResourceLocator::outputSchema($schema),
        ];
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
            'document' => $schema->string()->description('The document uuid (from list_documents).')->required(),
            'title' => $schema->string()->description('New title (≤ 250 characters).'),
            'document_date' => $schema->string()->description('The date on the document, YYYY-MM-DD. Empty string clears it.'),
            'sender' => $schema->string()->description('Who it is from (≤ 160 characters). Empty string clears it.'),
            'notes' => $schema->string()->description('Notes (≤ 10000 characters). Empty string clears them.'),
            'tags' => $schema->array()->items($schema->string())->description('The tags by name, at most 20. Replaces the current tags; [] removes them all.'),
            'collection' => $schema->string()->description('Move it: a collection by name or uuid (see list_documents), or "inbox".'),
        ];
    }
}
