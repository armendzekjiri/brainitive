<?php

namespace App\Support\Filters;

/**
 * A parsed filter query (v1.56.0): a tree of conditions and a sort order. Built by FilterParser, printed by
 * FilterPrinter, turned into SQL by FilterCompiler.
 *
 * Nodes:
 * - ['type' => 'and' | 'or', 'items' => [node, …]]
 * - ['type' => 'not', 'item' => node]
 * - ['type' => 'clause', 'field' => <FilterFields key>, 'op' => <FilterFields::OPS>, 'values' => [value, …]]
 *
 * Values: ['kind' => 'text', 'value' => string] | ['kind' => 'number', 'value' => float]
 *       | ['kind' => 'date', 'value' => 'Y-m-d'] | ['kind' => 'relative', 'value' => int, 'unit' => 'h|d|w|m|y']
 *       | ['kind' => 'func', 'value' => <FilterFields::FUNCTIONS key>]
 */
final class FilterQuery
{
    /**
     * @param  array<string, mixed>|null  $where
     * @param  list<array{field: string, dir: 'asc'|'desc'}>  $order
     */
    public function __construct(public readonly ?array $where = null, public readonly array $order = []) {}

    /** @return array{where: ?array<string, mixed>, order: list<array{field: string, dir: string}>} */
    public function toArray(): array
    {
        return ['where' => $this->where, 'order' => $this->order];
    }

    /**
     * The query as the builder can show it — plain clauses joined by only AND or only OR — or null when it
     * has brackets, NOT or mixed joins and must be edited as text.
     *
     * @return array{match: 'all'|'any', clauses: list<array<string, mixed>>}|null
     */
    public function simple(): ?array
    {
        if ($this->where === null) {
            return ['match' => 'all', 'clauses' => []];
        }
        if ($this->where['type'] === 'clause') {
            return ['match' => 'all', 'clauses' => [$this->where]];
        }
        if (! in_array($this->where['type'], ['and', 'or'], true)) {
            return null;
        }
        foreach ($this->where['items'] as $item) {
            if ($item['type'] !== 'clause') {
                return null;
            }
        }

        return ['match' => $this->where['type'] === 'and' ? 'all' : 'any', 'clauses' => array_values($this->where['items'])];
    }
}
