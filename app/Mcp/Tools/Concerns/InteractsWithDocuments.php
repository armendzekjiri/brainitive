<?php

namespace App\Mcp\Tools\Concerns;

use App\Http\Controllers\DocumentController;
use App\Models\Document;
use App\Models\DocumentCollection;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Mcp\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Shared bits of the MCP document tools (v1.56.2): find a collection or a document the user may open and
 * describe documents the same way everywhere. Who may do what is DocumentPolicy / DocumentCollectionPolicy,
 * as on the Documents page; something the user may not open answers like something that does not exist.
 */
trait InteractsWithDocuments
{
    use InteractsWithBrainitive;

    /**
     * The collections of the workspace the user may open, with their access (manager | editor | viewer).
     *
     * @return array{0: Collection<int, DocumentCollection>, 1: array<int, string>}
     */
    protected function documentCollections(User $user, Workspace $workspace): array
    {
        $collections = $workspace->documentCollections()->visibleTo($user)->orderBy('position')->orderBy('id')->get();
        $collections->each(fn (DocumentCollection $collection) => $collection->setRelation('workspace', $workspace));

        return [$collections, DocumentController::accessMap($workspace, $user, $collections)];
    }

    /**
     * A collection by uuid or name (any case) among the ones the user may open.
     *
     * @param  Collection<int, DocumentCollection>  $collections
     *
     * @throws ToolError
     */
    protected function documentCollectionFor(Collection $collections, string $reference): DocumentCollection
    {
        $reference = trim($reference);
        $found = Str::isUuid($reference)
            ? $collections->firstWhere('uuid', strtolower($reference))
            : $collections->first(fn (DocumentCollection $c) => $this->sameName($c->name, $reference));
        if (! $found) {
            $names = $collections->pluck('name')->map(fn ($name) => '"'.$name.'"')->implode(', ');

            throw new ToolError("No document collection \"{$reference}\" that you can open. ".($names === '' ? 'There are no collections yet: create_document_collection adds one.' : "Collections: {$names}."));
        }

        return $found;
    }

    /**
     * A document of the workspace by uuid that the user may open (DocumentPolicy::view), by default with its text.
     *
     * @throws ToolError
     */
    protected function documentFor(User $user, Workspace $workspace, string $uuid, bool $withText = true): Document
    {
        $uuid = strtolower(trim($uuid));
        // the read text can be megabytes: only the tool that answers it loads it
        $document = Str::isUuid($uuid) ? Document::query()->select($withText ? ['*'] : [...Document::LIST_COLUMNS, 'notes'])
            ->where('workspace_id', $workspace->id)->where('uuid', $uuid)->first() : null;
        if (! $document) {
            throw new ToolError('No document with that uuid in this workspace. Call list_documents to see the documents and their uuids.');
        }
        $document->setRelation('workspace', $workspace);
        $document->collection?->setRelation('workspace', $workspace);
        if (! $user->can('view', $document)) {
            throw new ToolError('No document with that uuid in this workspace. Call list_documents to see the documents and their uuids.');
        }

        return $document;
    }

    /**
     * What every tool says about a document (never its path, hash or read text).
     *
     * @return array<string, mixed>
     */
    protected function documentSummary(Document $document, Workspace $workspace): array
    {
        return [
            'uuid' => $document->uuid,
            'title' => $document->title,
            'document_date' => $document->document_date?->format('Y-m-d') ?? '',
            'sender' => $document->sender ?? '',
            'collection' => $document->collection?->name ?? '',
            'collection_uuid' => $document->collection?->uuid ?? '',
            'in_inbox' => $document->collection_id === null,
            'tags' => $document->tags->pluck('name')->values()->all(),
            'file_type' => Document::TYPES[$document->mime_type] ?? '',
            'file_name' => $document->original_filename ?? '',
            'size_bytes' => (int) $document->size,
            'pages' => (int) $document->page_count,
            'text_status' => $document->text_status ?? '',
            'added_at' => $document->created_at?->toIso8601String() ?? '',
            'added_by' => $document->creator?->name ?? '',
            'url' => route('documents.show', [$workspace->slug, $document->uuid]),
        ];
    }

    protected function documentSchema(JsonSchema $schema)
    {
        return $schema->object($this->documentFields($schema));
    }

    /** @return array<string, mixed> */
    protected function documentFields(JsonSchema $schema): array
    {
        return [
            'uuid' => $schema->string(),
            'title' => $schema->string(),
            'document_date' => $schema->string()->description('YYYY-MM-DD: the date on the document. Empty when not set.'),
            'sender' => $schema->string()->description('Who it is from. Empty when not set.'),
            'collection' => $schema->string()->description('Name of its collection. Empty in an inbox.'),
            'collection_uuid' => $schema->string(),
            'in_inbox' => $schema->boolean()->description('In the private inbox of the person who uploaded it: only they see it.'),
            'tags' => $schema->array()->items($schema->string()),
            'file_type' => $schema->string()->description('pdf | jpg | png | webp'),
            'file_name' => $schema->string()->description('The name of the uploaded file.'),
            'size_bytes' => $schema->integer(),
            'pages' => $schema->integer()->description('0 when unknown.'),
            'text_status' => $schema->string()->description('pending (being read) | ready | empty (nothing written on it) | unavailable (the server cannot read this file type) | failed'),
            'added_at' => $schema->string(),
            'added_by' => $schema->string(),
            'url' => $schema->string()->description('Opens the document in Brainitive (preview and download).'),
        ];
    }

    /**
     * @param  Collection<int, DocumentCollection>  $collections
     * @param  array<int, string>  $access
     * @param  array<int|string, int>  $counts  documents per collection id
     * @return list<array<string, mixed>>
     */
    protected function documentCollectionSummaries(Collection $collections, array $access, array $counts = []): array
    {
        return $collections->map(fn (DocumentCollection $collection) => [
            'uuid' => $collection->uuid,
            'name' => $collection->name,
            'description' => $collection->description ?? '',
            'visibility' => $collection->visibility,
            'access' => $access[$collection->id] ?? 'viewer',
            'documents' => (int) ($counts[$collection->id] ?? 0),
        ])->values()->all();
    }

    protected function documentCollectionSchema(JsonSchema $schema)
    {
        return $schema->object([
            'uuid' => $schema->string(),
            'name' => $schema->string(),
            'description' => $schema->string(),
            'visibility' => $schema->string()->description('private (its creator and the people invited) | workspace (every member)'),
            'access' => $schema->string()->description('What you may do: manager (rename, share, delete) | editor (add and change documents) | viewer'),
            'documents' => $schema->integer(),
        ]);
    }
}
