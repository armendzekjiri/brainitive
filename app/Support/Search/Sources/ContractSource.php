<?php

namespace App\Support\Search\Sources;

use App\Support\Contracts\ContractCategories;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchText;
use App\Support\Search\SearchTypes;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Contracts and subscriptions (v1.56.0): name, provider, category, customer / contract number and notes. Visible
 * through their collection (`container_id`), or — personal, without one — to their creator only (`owner_id`):
 * TableSearchEngine::visibleEntries.
 */
class ContractSource extends Source
{
    public function type(): string
    {
        return SearchTypes::CONTRACT;
    }

    public function idColumn(): string
    {
        return 'contracts.id';
    }

    protected function base(): Builder
    {
        return DB::table('contracts')->select([
            'contracts.id', 'contracts.workspace_id', 'contracts.collection_id', 'contracts.created_by', 'contracts.name',
            'contracts.provider', 'contracts.category', 'contracts.reference', 'contracts.notes', 'contracts.updated_at',
        ]);
    }

    protected function build(Collection $rows, array $ids): array
    {
        $documents = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $documents[$id] = new SearchDocument(
                type: SearchTypes::CONTRACT,
                sourceId: $id,
                title: (string) $row->name,
                workspaceId: (int) $row->workspace_id,
                containerId: self::int($row->collection_id),
                // the owner decides visibility only for a personal contract. Left empty otherwise:
                // `search_entries.owner_id` is deleted with the account, and a contract in a collection must stay
                // findable when the person who added it leaves
                ownerId: $row->collection_id === null ? self::int($row->created_by) : null,
                authorId: self::int($row->created_by),
                subtype: (string) $row->category,
                keywords: self::join([$row->provider, ContractCategories::label($row->category), $row->reference]),
                body: SearchText::plain($row->notes),
                updatedAt: self::time($row->updated_at),
            );
        }

        return $documents;
    }
}
