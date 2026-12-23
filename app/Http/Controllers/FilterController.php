<?php

namespace App\Http\Controllers;

use App\Models\SavedFilter;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Filters\FilterFields;
use App\Support\Filters\FilterOptions;
use App\Support\Filters\FilterParser;
use App\Support\Filters\FilterPrinter;
use App\Support\Filters\FilterSyntaxError;
use App\Support\Filters\IssueFilter;
use App\Support\Filters\IssueRows;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Filters (v1.56.0): search the issues of a workspace with the filter language, in a builder or as text, and
 * keep a query as a saved filter (for yourself or shared) that dashboard widgets can show.
 */
class FilterController extends Controller
{
    private const PER_PAGE = 50;

    /** Ready-made queries offered beside the saved ones. */
    public const STARTERS = [
        'my-open' => ['name' => 'My open issues', 'query' => 'assignee = me() AND statusCategory != done ORDER BY priority DESC, updated DESC'],
        'reported-by-me' => ['name' => 'Reported by me', 'query' => 'reporter = me() ORDER BY created DESC'],
        'due-this-week' => ['name' => 'Due this week', 'query' => 'due <= endOfWeek() AND statusCategory != done ORDER BY due'],
        'overdue' => ['name' => 'Overdue', 'query' => 'due < today() AND statusCategory != done ORDER BY due'],
        'unassigned' => ['name' => 'Unassigned', 'query' => 'assignee IS EMPTY AND statusCategory != done ORDER BY created DESC'],
        'created-recently' => ['name' => 'Created in the last 7 days', 'query' => 'created >= -7d ORDER BY created DESC'],
        'done-recently' => ['name' => 'Done in the last 7 days', 'query' => 'resolved >= -7d ORDER BY resolved DESC'],
        'all' => ['name' => 'All issues', 'query' => 'ORDER BY updated DESC'],
    ];

    public function index(Request $request, Workspace $workspace): Response
    {
        $this->authorize('view', $workspace);
        $user = $request->user();

        $active = null;
        if (is_string($uuid = $request->query('filter')) && $uuid !== '') {
            $active = Str::isUuid($uuid) ? SavedFilter::where('workspace_id', $workspace->id)->where('uuid', strtolower($uuid))->visibleTo($user)->first() : null;
            abort_if($active === null, 404);
        }
        // nothing asked for: the page opens on "My open issues"
        // `?q=` (present, empty) is a query too — everything — and not "no query": empty strings arrive as null
        $asked = $request->has('q') && ! is_array($request->query('q'));
        $starterKey = is_string($request->query('starter')) && isset(self::STARTERS[$request->query('starter')])
            ? $request->query('starter')
            : ($active === null && ! $asked ? 'my-open' : null);
        $starter = $starterKey !== null ? self::STARTERS[$starterKey] : null;
        // an edited (not yet saved) query in the URL wins over the stored one
        $text = $asked ? (string) $request->query('q') : ($active?->query ?? $starter['query'] ?? self::STARTERS['my-open']['query']);
        $page = max(1, min(200, (int) $request->query('page', 1)));

        $error = null;
        $result = ['rows' => [], 'total' => 0, 'warnings' => [], 'canonical' => $text, 'simple' => null];
        try {
            $filter = IssueFilter::for($user, $workspace, $text);
            $rows = IssueRows::of(clone $filter->query, $workspace, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $result = [
                // a first page that is not full is everything: no second run of the filter to count it
                'total' => $page === 1 && count($rows) < self::PER_PAGE ? count($rows) : $filter->query->toBase()->getCountForPagination(),
                'rows' => $rows,
                'warnings' => $filter->warnings,
                'canonical' => FilterPrinter::print($filter->parsed),
                'simple' => self::forBuilder($filter->parsed->simple(), $filter->parsed->order),
            ];
        } catch (FilterSyntaxError $e) {
            $error = ['message' => $e->getMessage(), 'position' => $e->position];
        } catch (QueryException $e) {
            // never a 500 for what someone typed; the report shows what the database did not take
            report($e);
            $error = ['message' => 'This query could not be run. Check its values.', 'position' => 0];
        }

        $saved = SavedFilter::where('workspace_id', $workspace->id)->visibleTo($user)->with('owner:id,name')->orderBy('name')->get();
        // once, not per filter: the list is this workspace's and already only what the reader may open
        $admin = in_array($user->workspaceRole($workspace), ['owner', 'admin'], true);

        return Inertia::render('Filters/Index', [
            'workspace' => $workspace->only(['id', 'name', 'slug']),
            'query' => $text,
            'page' => $page,
            'perPage' => self::PER_PAGE,
            'error' => $error,
            'result' => $result,
            'active' => $active ? self::present($active, $user, $admin) : null,
            'starter' => $starterKey,
            'saved' => $saved->map(fn (SavedFilter $f) => self::present($f, $user, $admin))->values(),
            'starters' => collect(self::STARTERS)->map(fn (array $s, string $key) => ['key' => $key, 'name' => $s['name'], 'query' => $s['query']])->values(),
            'language' => FilterFields::forFrontend(),
            'options' => FilterOptions::for($user, $workspace),
        ]);
    }

    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        $this->authorize('view', $workspace);
        $this->authorize('create', [SavedFilter::class, $workspace]);

        $filter = SavedFilter::create([...$this->validated($request), 'workspace_id' => $workspace->id, 'user_id' => $request->user()->id]);

        return redirect()->route('filters.index', [$workspace->slug, 'filter' => $filter->uuid])->with('success', 'Filter saved');
    }

    public function update(Request $request, Workspace $workspace, SavedFilter $filter): RedirectResponse
    {
        $this->mine($request, $workspace, $filter);
        $this->authorize('update', $filter);

        $filter->update($this->validated($request));

        return redirect()->route('filters.index', [$workspace->slug, 'filter' => $filter->uuid])->with('success', 'Filter saved');
    }

    public function destroy(Request $request, Workspace $workspace, SavedFilter $filter): RedirectResponse
    {
        $this->mine($request, $workspace, $filter);
        $this->authorize('delete', $filter);

        $filter->delete();

        return redirect()->route('filters.index', $workspace->slug)->with('success', 'Filter deleted');
    }

    /** Name, visibility and a query that can be read (stored as the user wrote it). */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'query' => ['present', 'nullable', 'string', 'max:'.FilterParser::MAX_LENGTH],
            'visibility' => ['required', Rule::in(SavedFilter::VISIBILITIES)],
        ]);
        $data['query'] = (string) ($data['query'] ?? '');
        try {
            FilterParser::parse($data['query']);
        } catch (FilterSyntaxError $e) {
            throw ValidationException::withMessages(['query' => $e->getMessage()]);
        }

        return $data;
    }

    /** 404 for a filter of another workspace or one the user may not open. */
    private function mine(Request $request, Workspace $workspace, SavedFilter $filter): void
    {
        $this->authorize('view', $workspace);
        abort_unless($filter->workspace_id === $workspace->id && $request->user()->can('view', $filter), 404);
    }

    /** `$admin`: the reader is an admin of the filter's workspace (may change shared filters). */
    public static function present(SavedFilter $filter, User $user, bool $admin): array
    {
        return [
            'uuid' => $filter->uuid,
            'name' => $filter->name,
            'query' => $filter->query,
            'visibility' => $filter->visibility,
            'mine' => $filter->user_id === $user->id,
            'owner' => $filter->owner ? ['id' => $filter->owner->id, 'name' => $filter->owner->name] : null,
            // SavedFilterPolicy::update for a filter the reader can already see
            'can' => ['update' => $filter->user_id === $user->id || ($admin && $filter->visibility === 'workspace')],
        ];
    }

    /**
     * The query as rows for the builder: every clause with its values as the text they print to.
     *
     * @param  array{match: string, clauses: list<array<string, mixed>>}|null  $simple
     */
    private static function forBuilder(?array $simple, array $order): ?array
    {
        if ($simple === null) {
            return null;
        }

        return [
            'match' => $simple['match'],
            'clauses' => array_map(fn (array $clause) => [
                'field' => $clause['field'],
                'op' => $clause['op'],
                'values' => array_map(fn (array $value) => $value['kind'] === 'text' ? (string) $value['value'] : FilterPrinter::value($value), $clause['values']),
            ], $simple['clauses']),
            'order' => $order,
        ];
    }
}
