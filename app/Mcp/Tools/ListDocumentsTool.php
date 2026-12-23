<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\InteractsWithDocuments;
use App\Models\Document;
use App\Models\DocumentTag;
use App\Support\Documents\Documents;
use App\Support\Mcp\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List the documents of a workspace\'s paperless archive (uploaded or scanned PDFs and pictures: invoices, letters, receipts, scanned contracts) that the user may open, newest first. Narrow with `in` ("inbox" = the user\'s own unsorted uploads, or a collection by name or uuid), `tag` and `q` (words in the title, sender, notes, tags and the text read from the file). Also returns the collections with what the user may do in them, and the tags. Use get_document for the notes and the read text. Files are uploaded or scanned in the app: no tool uploads one.')]
class ListDocumentsTool extends Tool
{
    use InteractsWithDocuments;

    private const DEFAULT_LIMIT = 25;

    public function handle(Request $request): Response|ResponseFactory
    {
        $v = $request->validate([
            'workspace' => 'required|string',
            'in' => 'nullable|string|max:160',
            'tag' => 'nullable|string|max:80',
            'q' => 'nullable|string|max:200',
            'limit' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1|max:1000',
        ]);
        $user = $request->user();

        return $this->guard(function () use ($user, $v) {
            $workspace = $this->workspaceForUser($user, $v['workspace']);
            [$collections, $access] = $this->documentCollections($user, $workspace);

            $in = trim((string) ($v['in'] ?? ''));
            $inbox = $in !== '' && $this->meansNoCollection($collections, $in, 'inbox');
            $active = $in === '' || $inbox ? null : $this->documentCollectionFor($collections, $in);

            $tags = DocumentTag::query()->where('workspace_id', $workspace->id)->orderBy('name')->get(['id', 'name', 'slug']);
            $tagSlug = '';
            if (($tag = trim((string) ($v['tag'] ?? ''))) !== '') {
                $found = $tags->first(fn (DocumentTag $t) => $t->slug === $tag || $this->sameName($t->name, $tag));
                if (! $found) {
                    throw new ToolError("No tag \"{$tag}\" in this workspace.".($tags->isEmpty() ? ' There are no tags yet.' : ' Tags: '.$tags->pluck('name')->implode(', ').'.'));
                }
                $tagSlug = $found->slug;
            }

            $q = trim((string) ($v['q'] ?? ''));
            $limit = (int) ($v['limit'] ?? self::DEFAULT_LIMIT);
            $page = (int) ($v['page'] ?? 1);
            $filters = ['in' => $inbox ? 'inbox' : '', 'tag' => $tagSlug, 'q' => $q];

            $rows = Documents::listed($workspace, $user, $filters, $active, Documents::contentMatches($workspace, $user, $q))
                ->with(['collection:id,uuid,name', 'tags', 'creator:id,name'])
                ->latest('id')
                ->skip(($page - 1) * $limit)
                ->take($limit + 1)
                ->get();

            $visible = fn () => Document::query()->where('workspace_id', $workspace->id)->visibleTo($user);
            $counts = $visible()->whereNotNull('collection_id')->selectRaw('collection_id, count(*) as n')->groupBy('collection_id')->pluck('n', 'collection_id')->all();
            $inboxCount = Document::query()->where('workspace_id', $workspace->id)->whereNull('collection_id')->where('created_by', $user->id)->count();

            return Response::structured([
                'workspace' => $workspace->name,
                'documents' => $rows->take($limit)->map(fn (Document $document) => $this->documentSummary($document, $workspace))->values()->all(),
                'count' => min($rows->count(), $limit),
                'page' => $page,
                'has_more' => $rows->count() > $limit,
                'inbox_documents' => $inboxCount,
                'collections' => $this->documentCollectionSummaries($collections, $access, $counts),
                'tags' => $tags->pluck('name')->values()->all(),
                'url' => route('documents.index', $workspace->slug),
            ]);
        });
    }

    /** @return array<string, JsonSchema> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string(),
            'documents' => $schema->array()->items($this->documentSchema($schema)),
            'count' => $schema->integer()->description('Documents in this answer.'),
            'page' => $schema->integer(),
            'has_more' => $schema->boolean()->description('true: ask for the next page.'),
            'inbox_documents' => $schema->integer()->description('How many unsorted documents wait in the user\'s own inbox.'),
            'collections' => $schema->array()->items($this->documentCollectionSchema($schema)),
            'tags' => $schema->array()->items($schema->string())->description('Every tag of the workspace.'),
            'url' => $schema->string()->description('The Documents page in Brainitive.'),
        ];
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
            'in' => $schema->string()->description('"inbox" (the user\'s own unsorted uploads) or a collection by name or uuid. Leave out for everything the user may open.'),
            'tag' => $schema->string()->description('Only documents with this tag (its name).'),
            'q' => $schema->string()->description('Words to find in the title, sender, file name, notes, tags and the text read from the file.'),
            'limit' => $schema->integer()->description('Documents per page, 1–100. Default 25.'),
            'page' => $schema->integer()->description('Page number, from 1.'),
        ];
    }
}
