<?php

namespace App\Support\Filters;

use App\Models\Item;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Issues of a workspace by a filter query (v1.56.0) — the one entry point for the Filters page and the
 * dashboard widgets. The base query is every issue the reader may open here (ItemPolicy::view = access to the
 * project; trashed issues, boards and projects are gone); the filter only ever narrows it.
 */
final class IssueFilter
{
    /** @var list<string> */
    public array $warnings = [];

    private function __construct(public readonly Builder $query, public readonly FilterQuery $parsed) {}

    /**
     * @throws FilterSyntaxError the text is no query
     */
    public static function for(User $user, Workspace $workspace, ?string $text): self
    {
        return self::of($user, $workspace, FilterParser::parse($text));
    }

    public static function of(User $user, Workspace $workspace, FilterQuery $parsed): self
    {
        [$projectIds, $boards] = self::scope($user, $workspace);

        $query = Item::query()->select('items.*')->whereIn('items.board_id', $boards->pluck('id'));
        $compiler = new FilterCompiler($user, $workspace, $projectIds, $boards);
        $compiler->apply($query, $parsed);

        $filter = new self($query, $parsed);
        $filter->warnings = $compiler->warnings();

        return $filter;
    }

    /**
     * The projects of the workspace the user can open, and their boards.
     *
     * @return array{0: list<int>, 1: Collection<int, object>}
     */
    public static function scope(User $user, Workspace $workspace): array
    {
        $projectIds = DB::table('projects')->where('workspace_id', $workspace->id)->whereNull('deleted_at')
            ->whereIn('id', $user->accessibleProjectIds())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $boards = DB::table('boards')->whereIn('project_id', $projectIds)->whereNull('deleted_at')->get(['id', 'project_id', 'name']);

        return [$projectIds, $boards];
    }
}
