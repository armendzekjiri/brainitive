<?php

namespace App\Support\Filters;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * The names a filter can use in this workspace, for the builder's dropdowns and the editor's suggestions
 * (v1.56.0): only from projects the reader can open. Names are listed once however many projects have them
 * ("In Progress" exists on every board).
 */
final class FilterOptions
{
    private const LIMIT = 200;

    /** @return array<string, list<string>> field type => names */
    public static function for(User $user, Workspace $workspace): array
    {
        [$projectIds, $boards] = IssueFilter::scope($user, $workspace);
        $boardIds = $boards->pluck('id');
        $names = fn ($query, string $column = 'name') => $query->orderBy($column)->limit(self::LIMIT * 4)->pluck($column)
            ->unique(fn ($name) => mb_strtolower((string) $name))->take(self::LIMIT)->values()->all();

        return [
            'project' => DB::table('projects')->whereIn('id', $projectIds)->orderBy('name')->pluck('key')->filter()->values()->all(),
            'board' => $names(DB::table('boards')->whereIn('id', $boardIds)),
            'status' => $names(DB::table('board_columns')->whereIn('board_id', $boardIds)),
            'category' => array_map(fn (array $category) => $category['label'], array_values(FilterFields::CATEGORIES)),
            'type' => $names(DB::table('item_types')->whereIn('project_id', $projectIds)),
            'priority' => $names(DB::table('item_priorities')->whereIn('project_id', $projectIds)),
            'user' => $workspace->users()->orderBy('users.name')->limit(self::LIMIT)->pluck('users.name')->all(),
            'label' => $names(DB::table('labels')->whereIn('project_id', $projectIds)),
            'sprint' => $names(DB::table('sprints')->whereIn('board_id', $boardIds)->where('status', '!=', 'completed')),
            'release' => $names(DB::table('releases')->whereIn('project_id', $projectIds)),
        ];
    }
}
