<?php

namespace App\Support\Search\Sources;

use App\Support\Search\SearchDocument;
use App\Support\Search\SearchText;
use App\Support\Search\SearchTypes;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Documents of the paperless archive (v1.56.0): title, sender, tags, file name, notes and the text read from
 * the file. Visible through their collection (`container_id`), or — without one — to their uploader only
 * (`owner_id`): TableSearchEngine::visibleEntries.
 */
class DocumentSource extends Source
{
    public function type(): string
    {
        return SearchTypes::DOCUMENT;
    }

    public function idColumn(): string
    {
        return 'documents.id';
    }

    protected function base(): Builder
    {
        return DB::table('documents')->select([
            'documents.id', 'documents.workspace_id', 'documents.collection_id', 'documents.created_by', 'documents.title',
            'documents.sender', 'documents.original_filename', 'documents.notes', 'documents.mime_type', 'documents.updated_at',
            // no more than the index keeps (SearchText::BODY_LIMIT): a rebuild must not load megabytes per row
            DB::raw('substr(documents.text, 1, '.SearchText::BODY_LIMIT.') as text'),
        ]);
    }

    protected function build(Collection $rows, array $ids): array
    {
        $tags = DB::table('document_document_tag as dt')
            ->join('document_tags as t', 't.id', '=', 'dt.document_tag_id')
            ->whereIn('dt.document_id', $ids)
            ->get(['dt.document_id', 't.name'])
            ->groupBy('document_id');

        $documents = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $documents[$id] = new SearchDocument(
                type: SearchTypes::DOCUMENT,
                sourceId: $id,
                title: (string) $row->title,
                workspaceId: (int) $row->workspace_id,
                containerId: self::int($row->collection_id),
                // the owner decides visibility only in an inbox. Left empty otherwise: `search_entries.owner_id`
                // is deleted with the account, and a filed document must stay findable when its uploader leaves
                ownerId: $row->collection_id === null ? self::int($row->created_by) : null,
                authorId: self::int($row->created_by),
                subtype: $row->mime_type === 'application/pdf' ? 'pdf' : 'image',
                keywords: self::join([$row->sender, $row->original_filename, ...($tags[$id] ?? collect())->pluck('name')->all()]),
                body: self::join([SearchText::plain($row->notes), $row->text]),
                updatedAt: self::time($row->updated_at),
            );
        }

        return $documents;
    }
}
