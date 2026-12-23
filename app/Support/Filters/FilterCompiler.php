<?php

namespace App\Support\Filters;

use App\Models\Item;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Search\SearchIndexer;
use App\Support\Search\SearchTypes;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns a FilterQuery into SQL on an `items` query (v1.56.0). Everything is one query: no issue is loaded to
 * be tested in PHP, so counts, pages and charts agree.
 *
 * Names in the query (projects, people, statuses …) are looked up only inside the projects the reader can open
 * in this workspace — a name from elsewhere simply does not exist here. They are matched in PHP, without case
 * (`mb_strtolower`), and become ids: the SQL never calls `lower()` on a name, which no database folds the same
 * way for "Über". A name that matches nothing makes its condition match nothing and is reported in warnings(),
 * not thrown: a filter saved last month must still run after a label was renamed.
 *
 * "Not" conditions include empty values (`assignee != me()` finds unassigned issues too, and so does
 * `NOT assignee = me()`): the opposite of "mine" is "not mine", whatever SQL thinks of NULL.
 */
final class FilterCompiler
{
    /**
     * field => [what ORDER BY sorts on, can it be empty, the join it needs]. Constants only: nothing from the
     * query text ends up in SQL. Related names are joined (once), not looked up per row in a subquery.
     */
    private const ORDER = [
        'key' => ['items.id', false, null],
        'created' => ['items.created_at', false, null],
        'updated' => ['items.updated_at', false, null],
        'title' => ['lower(items.title)', false, null],
        'due' => ['items.due_date', true, null],
        'start' => ['items.start_date', true, null],
        'resolved' => ['items.completed_at', true, null],
        'points' => ['items.story_points', true, null],
        // priorities are listed most important first: "priority DESC" must mean the most important on top
        'priority' => ['-f_priority."order"', true, 'priority'],
        'status' => ['f_status.position', false, 'status'],
        'assignee' => ['lower(f_assignee.name)', true, 'assignee'],
        'project' => ['lower(f_project.name)', false, 'project'],
        'type' => ['lower(f_type.name)', true, 'type'],
    ];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, mixed> */
    private array $cache = [];

    /**
     * @param  list<int>  $projectIds  projects of the workspace the reader can open
     * @param  Collection<int, object>  $boards  their boards (id, project_id, name)
     */
    public function __construct(
        private readonly User $user,
        private readonly Workspace $workspace,
        private readonly array $projectIds,
        private readonly Collection $boards,
    ) {}

    /** @return list<string> */
    public function warnings(): array
    {
        return array_values(array_unique($this->warnings));
    }

    public function apply(Builder $query, FilterQuery $filter): void
    {
        if ($filter->where !== null) {
            $query->where(fn (Builder $q) => $this->node($q, $filter->where));
        }
        $joined = [];
        foreach ($filter->order as $order) {
            [$expression, $nullable, $join] = self::ORDER[$order['field']];
            if ($join !== null && ! isset($joined[$join])) {
                $joined[$join] = true;
                match ($join) {
                    'priority' => $query->leftJoin('item_priorities as f_priority', 'f_priority.id', '=', 'items.priority_id'),
                    'status' => $query->leftJoin('board_columns as f_status', 'f_status.id', '=', 'items.column_id'),
                    'assignee' => $query->leftJoin('users as f_assignee', 'f_assignee.id', '=', 'items.assigned_to'),
                    'type' => $query->leftJoin('item_types as f_type', 'f_type.id', '=', 'items.item_type_id'),
                    default => $query->leftJoin('boards as f_board', 'f_board.id', '=', 'items.board_id')->leftJoin('projects as f_project', 'f_project.id', '=', 'f_board.project_id'),
                };
            }
            if ($nullable) {
                $query->orderByRaw("({$expression}) is null"); // empty values last, whichever way it is sorted
            }
            $query->orderByRaw("{$expression} {$order['dir']}");
        }
        if ($filter->order === []) {
            $query->orderByDesc('items.updated_at');
        }
        $query->orderByDesc('items.id');
    }

    private function node(Builder $query, array $node): void
    {
        match ($node['type']) {
            'and' => array_map(fn (array $item) => $query->where(fn (Builder $q) => $this->node($q, $item)), $node['items']),
            'or' => array_map(fn (array $item) => $query->orWhere(fn (Builder $q) => $this->node($q, $item)), $node['items']),
            'not' => $this->negate($query, fn (Builder $q) => $this->node($q, $node['item'])),
            default => $this->clause($query, $node),
        };
    }

    /**
     * "Not this": every issue the condition does not match — including the ones it cannot say anything about
     * because the field is empty. In SQL `NOT (points > 3)` is NULL for an issue without points and drops it;
     * here it counts as "not more than 3". So a condition and its NOT always add up to all issues.
     *
     * @param  Closure(Builder): mixed  $positive
     */
    private function negate(Builder $query, Closure $positive): void
    {
        $inner = Item::query()->withoutGlobalScopes()->where($positive);
        $sql = $inner->toSql();
        if (! str_contains($sql, ' where ')) {
            return;
        }
        // the condition is SQL the builder wrote, with its values as bindings: nothing of the query text is in it
        $query->whereRaw('coalesce(not ('.Str::after($sql, ' where ').'), true)', $inner->getBindings());
    }

    private function clause(Builder $query, array $clause): void
    {
        ['field' => $field, 'op' => $op, 'values' => $values] = $clause;

        match (FilterFields::FIELDS[$field]['type']) {
            'project' => $this->foreign($query, 'items.board_id', $op, $this->boardsOfProjects($values)),
            'board' => $this->foreign($query, 'items.board_id', $op, $this->idsByName($values, 'board')),
            'status' => $this->foreign($query, 'items.column_id', $op, $this->idsByName($values, 'status')),
            'category' => $this->category($query, $op, $values),
            'type' => $this->foreign($query, 'items.item_type_id', $op, $this->idsByName($values, 'type')),
            'priority' => $this->foreign($query, 'items.priority_id', $op, $this->idsByName($values, 'priority')),
            'user' => $this->foreign($query, ['assignee' => 'items.assigned_to', 'reporter' => 'items.reporter_id', 'creator' => 'items.created_by'][$field], $op, $this->people($values)),
            'label' => $this->labels($query, $op, $values),
            'sprint' => $this->foreign($query, 'items.sprint_id', $op, $this->sprints($values)),
            'release' => $this->foreign($query, 'items.release_id', $op, $this->idsByName($values, 'release')),
            'issue' => $field === 'key' ? $this->keys($query, $op, $values) : $this->foreign($query, 'items.parent_id', $op, $this->parents($values)),
            'text' => $this->text($query, $field, $op, $values),
            'number' => $this->number($query, 'items.story_points', $op, $values),
            'date' => $this->day($query, ['due' => 'items.due_date', 'start' => 'items.start_date'][$field], $op, $values),
            'datetime' => $this->moment($query, ['created' => 'items.created_at', 'updated' => 'items.updated_at', 'resolved' => 'items.completed_at'][$field], $op, $values),
        };
    }

    // ── kinds of conditions ───────────────────────────────────────────────

    /**
     * A column that points at one record.
     *
     * @param  list<int>  $ids
     */
    private function foreign(Builder $query, string $column, string $op, array $ids): void
    {
        match ($op) {
            'empty' => $query->whereNull($column),
            'not empty' => $query->whereNotNull($column),
            '=', 'in' => $ids === [] ? $query->whereRaw('1 = 0') : $query->whereIn($column, $ids),
            default => $query->where(fn (Builder $q) => $q->whereNotIn($column, $ids)->orWhereNull($column)),
        };
    }

    private function category(Builder $query, string $op, array $values): void
    {
        $categories = array_values(array_unique(array_filter(array_map(fn (array $v) => FilterFields::category((string) $v['value']), $values))));
        $first = '(select min(c2.position) from board_columns c2 where c2.board_id = c.board_id)';
        $columns = DB::table('board_columns as c')->whereIn('c.board_id', $this->boardIds())->where(function (QueryBuilder $any) use ($categories, $first) {
            $any->whereRaw('1 = 0');
            foreach ($categories as $category) {
                $any->orWhere(fn (QueryBuilder $c) => match ($category) {
                    'done' => $c->where('c.is_done_column', true),
                    'todo' => $c->where('c.is_done_column', false)->whereRaw("c.position = {$first}"),
                    default => $c->where('c.is_done_column', false)->whereRaw("c.position > {$first}"),
                });
            }
        })->select('c.id');

        in_array($op, ['=', 'in'], true) ? $query->whereIn('items.column_id', $columns) : $query->whereNotIn('items.column_id', $columns);
    }

    private function labels(Builder $query, string $op, array $values): void
    {
        $has = fn (?array $ids) => function (QueryBuilder $exists) use ($ids) {
            $exists->selectRaw('1')->from('item_label as il')->whereColumn('il.item_id', 'items.id');
            if ($ids !== null) {
                $exists->whereIn('il.label_id', $ids);
            }
        };
        if ($op === 'empty' || $op === 'not empty') {
            $op === 'empty' ? $query->whereNotExists($has(null)) : $query->whereExists($has(null));

            return;
        }
        $ids = $this->idsByName($values, 'label');
        if (in_array($op, ['=', 'in'], true)) {
            $ids === [] ? $query->whereRaw('1 = 0') : $query->whereExists($has($ids));
        } elseif ($ids !== []) {
            $query->whereNotExists($has($ids));
        }
    }

    private function keys(Builder $query, string $op, array $values): void
    {
        // keys are letters, digits and a dash: lower() means the same in every database
        $keys = $this->names($values);
        in_array($op, ['=', 'in'], true)
            ? $query->whereIn(DB::raw('lower(items.key)'), $keys)
            : $query->whereNotIn(DB::raw('lower(items.key)'), $keys);
    }

    private function text(Builder $query, string $field, string $op, array $values): void
    {
        if ($op === 'empty' || $op === 'not empty') {
            $op === 'empty'
                ? $query->where(fn (Builder $q) => $q->whereNull('items.description')->orWhere('items.description', ''))
                : $query->whereNotNull('items.description')->where('items.description', '!=', '');

            return;
        }
        $value = (string) ($values[0]['value'] ?? '');
        if ($op === '=' || $op === '!=') {
            $query->whereRaw('lower(items.title) '.($op === '=' ? '=' : '!=').' ?', [mb_strtolower($value)]);

            return;
        }
        $like = '%'.addcslashes($value, '%_\\').'%';
        $contains = function (Builder $q) use ($field, $like) {
            if ($field !== 'description') {
                $q->orWhere(fn (Builder $t) => self::like($t, 'items.title', $like));
            }
            if ($field === 'text') {
                $q->orWhere(fn (Builder $k) => self::like($k, 'items.key', $like));
            }
            if ($field !== 'title') {
                $q->orWhere(fn (Builder $d) => $this->describes($d, $like));
            }
        };

        $op === '~' ? $query->where($contains) : $this->negate($query, $contains);
    }

    /**
     * `column LIKE pattern` without case, with the pattern's own % and _ escaped by a backslash. PostgreSQL takes
     * the backslash as the escape by itself; SQLite has no escape character unless one is named.
     */
    private static function like(Builder|QueryBuilder $query, string $column, string $like): void
    {
        $query->getConnection()->getDriverName() === 'sqlite'
            ? $query->whereRaw("{$column} like ? escape '\\'", [$like])
            : $query->whereLike($column, $like);
    }

    /**
     * The description contains the words. A description is stored as the editor's HTML, so the words are looked
     * for in its plain text, which the search index keeps (`search_entries.body` of the issue): "strong" must not
     * match every bold word, and "Tom & Jerry" must be found. An issue the index does not have yet falls back to
     * the stored text.
     */
    private function describes(Builder $query, string $like): void
    {
        if (! isset($this->cache['indexed'])) {
            app(SearchIndexer::class)->flush();
            $this->cache['indexed'] = true;
        }
        $entry = fn (bool $matching) => function (QueryBuilder $exists) use ($like, $matching) {
            $exists->selectRaw('1')->from('search_entries as se')->where('se.type', SearchTypes::ITEM)->whereColumn('se.source_id', 'items.id');
            if ($matching) {
                self::like($exists, 'se.body', $like);
            }
        };
        $query->whereExists($entry(true))
            ->orWhere(fn (Builder $raw) => $raw->whereNotExists($entry(false))->where(fn (Builder $stored) => self::like($stored, 'items.description', $like)));
    }

    private function number(Builder $query, string $column, string $op, array $values): void
    {
        if ($op === 'empty' || $op === 'not empty') {
            $op === 'empty' ? $query->whereNull($column) : $query->whereNotNull($column);

            return;
        }
        // the column is an integer and the value may be 3.5: compare as decimals (a bound "3.5" is no integer to
        // PostgreSQL). `$op` is one of the parser's six comparison signs, never text from the query.
        $value = number_format((float) ($values[0]['value'] ?? 0), 4, '.', '');
        $sql = "cast({$column} as decimal(20, 4)) ".($op === '!=' ? '<>' : $op).' cast(? as decimal(20, 4))';
        $op === '!='
            ? $query->where(fn (Builder $q) => $q->whereRaw($sql, [$value])->orWhereNull($column))
            : $query->whereRaw($sql, [$value]);
    }

    /** A date column (a day without a time): compared with the reader's own day. */
    private function day(Builder $query, string $column, string $op, array $values): void
    {
        if ($op === 'empty' || $op === 'not empty') {
            $op === 'empty' ? $query->whereNull($column) : $query->whereNotNull($column);

            return;
        }
        $when = $this->when($values[0], true);
        $day = ($when['day'] ?? $when['instant'])->toDateString();
        $op === '!='
            ? $query->where(fn (Builder $q) => $q->whereDate($column, '!=', $day)->orWhereNull($column))
            : $query->whereDate($column, $op, $day);
    }

    /** A timestamp column: a day in the query means that whole day, in the reader's time zone. */
    private function moment(Builder $query, string $column, string $op, array $values): void
    {
        if ($op === 'empty' || $op === 'not empty') {
            $op === 'empty' ? $query->whereNull($column) : $query->whereNotNull($column);

            return;
        }
        $when = $this->when($values[0], false);
        if (isset($when['instant'])) {
            $at = $when['instant']->utc();
            $op === '!='
                ? $query->where(fn (Builder $q) => $q->where($column, '!=', $at)->orWhereNull($column))
                : $query->where($column, $op, $at);

            return;
        }
        [$start, $end] = [$when['day']->startOfDay()->utc(), $when['day']->endOfDay()->utc()];
        match ($op) {
            '=' => $query->whereBetween($column, [$start, $end]),
            '!=' => $query->where(fn (Builder $q) => $q->whereNotBetween($column, [$start, $end])->orWhereNull($column)),
            '<' => $query->where($column, '<', $start),
            '<=' => $query->where($column, '<=', $end),
            '>' => $query->where($column, '>', $end),
            default => $query->where($column, '>=', $start),
        };
    }

    /**
     * What a date value means now: a `day` (the reader's calendar day) or an `instant`.
     * `-7d` is a day for date columns ("due within a week") and a moment for timestamps ("in the last 7 × 24 h").
     *
     * @return array{day?: CarbonImmutable, instant?: CarbonImmutable}
     */
    private function when(array $value, bool $dateColumn): array
    {
        $now = CarbonImmutable::now($this->user->localTimezone());

        return match ($value['kind']) {
            'date' => ['day' => CarbonImmutable::parse($value['value'], $now->timezone)->startOfDay()],
            'relative' => (function () use ($value, $now, $dateColumn) {
                $n = (int) $value['value'];
                $moved = match ($value['unit']) {
                    'h' => $now->addHours($n),
                    'w' => $now->addWeeks($n),
                    'm' => $now->addMonthsNoOverflow($n),
                    'y' => $now->addYearsNoOverflow($n),
                    default => $now->addDays($n),
                };

                return $dateColumn && $value['unit'] !== 'h' ? ['day' => $moved->startOfDay()] : ['instant' => $moved];
            })(),
            default => match ($value['value']) {
                'now' => ['instant' => $now],
                'startofweek' => ['day' => $now->startOfWeek(CarbonImmutable::MONDAY)],
                'endofweek' => ['day' => $now->endOfWeek(CarbonImmutable::SUNDAY)->startOfDay()],
                'startofmonth' => ['day' => $now->startOfMonth()],
                'endofmonth' => ['day' => $now->endOfMonth()->startOfDay()],
                'startofyear' => ['day' => $now->startOfYear()],
                default => ['day' => $now->startOfDay()],
            },
        };
    }

    // ── names → ids ───────────────────────────────────────────────────────

    /** @return list<int> */
    private function boardIds(): array
    {
        return $this->cache['boards'] ??= $this->boards->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<string> lower-case text values */
    private function names(array $values): array
    {
        return array_values(array_unique(array_map(fn (array $v) => mb_strtolower(trim((string) $v['value'])), array_filter($values, fn (array $v) => $v['kind'] !== 'func'))));
    }

    /**
     * Every name of one kind inside the reader's projects, lower-cased in PHP, with the ids that carry it (a
     * status "Done" is on every board; "High" may exist per project and as a built-in). Loaded once per query.
     *
     * @return array<string, list<int>>
     */
    private function catalog(string $what): array
    {
        return $this->cache["names:{$what}"] ??= (function () use ($what) {
            // the built-in types and priorities (Task, Bug, High …) belong to no project: they exist for every project
            $withBuiltIns = fn (string $table) => DB::table($table)->where(fn (QueryBuilder $q) => $q->whereIn('project_id', $this->projectIds)->orWhereNull('project_id'));
            $rows = match ($what) {
                'board' => $this->boards,
                'status' => DB::table('board_columns')->whereIn('board_id', $this->boardIds())->get(['id', 'name']),
                'type' => $withBuiltIns('item_types')->get(['id', 'name']),
                'priority' => $withBuiltIns('item_priorities')->get(['id', 'name']),
                'label' => DB::table('labels')->whereIn('project_id', $this->projectIds)->get(['id', 'name']),
                'sprint' => DB::table('sprints')->whereIn('board_id', $this->boardIds())->get(['id', 'name']),
                default => DB::table('releases')->whereIn('project_id', $this->projectIds)->get(['id', 'name']),
            };
            $byName = [];
            foreach ($rows as $row) {
                $byName[mb_strtolower(trim((string) $row->name))][] = (int) $row->id;
            }

            return $byName;
        })();
    }

    /**
     * The ids the names of a condition stand for; names nothing answers to become warnings.
     *
     * @return list<int>
     */
    private function idsByName(array $values, string $what): array
    {
        $catalog = $this->catalog($what);
        $ids = [];
        foreach ($this->names($values) as $name) {
            if (! isset($catalog[$name])) {
                $this->warnings[] = "No {$what} called “{$name}” in the projects you can open.";

                continue;
            }
            array_push($ids, ...$catalog[$name]);
        }

        return array_values(array_unique($ids));
    }

    /** @return list<int> ids of the (not trashed) issues with these keys, as parents */
    private function parents(array $values): array
    {
        $keys = $this->names($values);
        $found = $keys === [] ? collect() : DB::table('items')->whereIn('board_id', $this->boardIds())->whereNull('deleted_at')
            ->whereIn(DB::raw('lower(key)'), $keys)->get(['id', 'key']);
        foreach (array_diff($keys, $found->map(fn ($row) => mb_strtolower((string) $row->key))->all()) as $key) {
            $this->warnings[] = "No issue called “{$key}” in the projects you can open.";
        }

        return $found->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> board ids of the projects named by key or name */
    private function boardsOfProjects(array $values): array
    {
        $projects = $this->cache['projects'] ??= DB::table('projects')->whereIn('id', $this->projectIds)->get(['id', 'key', 'name']);
        $ids = [];
        foreach ($this->names($values) as $name) {
            // a key names exactly one project; only what is no key is tried as a name ("OPS" must not also mean a
            // project that happens to be called "Ops")
            $byKey = $projects->filter(fn ($p) => mb_strtolower((string) $p->key) === $name);
            $found = $byKey->isNotEmpty() ? $byKey : $projects->filter(fn ($p) => mb_strtolower($p->name) === $name);
            if ($found->isEmpty()) {
                $this->warnings[] = "No project called “{$name}” in the projects you can open.";
            }
            array_push($ids, ...$found->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        return $this->boards->whereIn('project_id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** @return list<int> user ids: me(), or members of the workspace by name or email */
    private function people(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if ($value['kind'] === 'func') {
                $ids[] = (int) $this->user->id;
            }
        }
        $names = $this->names($values);
        if ($names === []) {
            return array_values(array_unique($ids)); // only me(): no need to load the members
        }
        $members = $this->cache['members'] ??= $this->workspace->users()->get(['users.id', 'users.name', 'users.email']);
        foreach ($names as $name) {
            $found = $members->filter(fn ($u) => mb_strtolower($u->name) === $name || mb_strtolower($u->email) === $name);
            if ($found->isEmpty()) {
                $this->warnings[] = "No person called “{$name}” in the projects you can open.";
            }
            array_push($ids, ...$found->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        return array_values(array_unique($ids));
    }

    /** @return list<int> */
    private function sprints(array $values): array
    {
        $states = [];
        foreach ($values as $value) {
            if ($value['kind'] === 'func') {
                $states[] = ['opensprints' => 'active', 'futuresprints' => 'planned', 'closedsprints' => 'completed'][$value['value']] ?? 'active';
            }
        }
        $ids = $states === [] ? [] : DB::table('sprints')->whereIn('board_id', $this->boardIds())->whereIn('status', $states)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique([...$ids, ...$this->idsByName($values, 'sprint')]));
    }
}
