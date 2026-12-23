<?php

namespace App\Support\Filters;

use App\Models\Item;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Issues as rows for the Filters page and the dashboard's lists (v1.56.0): key, title, status with its
 * category, people, dates and the address of the issue — loaded in a fixed number of queries.
 */
final class IssueRows
{
    public const WITH = ['board:id,name,slug,project_id', 'board.project:id,name,slug,key,color', 'column:id,board_id,name,position,is_done_column', 'assignee:id,name', 'priority:id,name,color', 'itemType:id,name,color'];

    /** @return list<array<string, mixed>> */
    public static function of(Builder $query, Workspace $workspace, int $limit, int $offset = 0): array
    {
        return self::present($query->with(self::WITH)->offset($offset)->limit($limit)->get(), $workspace);
    }

    /**
     * @param  Collection<int, Item>  $items
     * @return list<array<string, mixed>>
     */
    public static function present(Collection $items, Workspace $workspace): array
    {
        // the first column of each board is its "to do" (as on the boards themselves)
        $first = DB::table('board_columns')->whereIn('board_id', $items->pluck('board_id')->unique())
            ->selectRaw('board_id, min(position) as position')->groupBy('board_id')->pluck('position', 'board_id');

        return $items->map(function (Item $item) use ($workspace, $first) {
            $project = $item->board?->project;
            $column = $item->column;
            $category = $column === null ? 'todo' : ($column->is_done_column ? 'done' : ((int) $column->position === (int) ($first[$item->board_id] ?? $column->position) ? 'todo' : 'in_progress'));

            return [
                'id' => $item->id,
                'key' => $item->key,
                'title' => $item->title,
                'url' => $project && $item->board ? route('boards.show', [$workspace->slug, $project->slug, $item->board->slug]).'#item-'.$item->id : null,
                'project' => $project ? ['key' => $project->key, 'name' => $project->name, 'color' => $project->color] : null,
                'status' => $column ? ['name' => $column->name, 'category' => $category] : null,
                'type' => $item->itemType ? ['name' => $item->itemType->name, 'color' => $item->itemType->color] : null,
                'priority' => $item->priority ? ['name' => $item->priority->name, 'color' => $item->priority->color] : null,
                'assignee' => $item->assignee ? ['id' => $item->assignee->id, 'name' => $item->assignee->name] : null,
                'points' => $item->story_points,
                'due_date' => $item->due_date?->format('Y-m-d'),
                'updated_at' => $item->updated_at?->toIso8601String(),
            ];
        })->values()->all();
    }
}
