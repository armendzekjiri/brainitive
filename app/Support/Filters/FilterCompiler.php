<?php

namespace App\Support\Filters;

use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns a FilterQuery into SQL on an `items` query (v1.56.0). Everything is one query: no issue is loaded to
 * be tested in PHP, so counts, pages and charts agree.
 *
 * Names in the query (projects, people, statuses …) are looked up only inside the projects the reader can open
 * in this workspace — a name from elsewhere simply does not exist here. A name that matches nothing makes its
 * condition match nothing and is reported in warnings(), not thrown: a filter saved last month must still run
 * after a label was renamed.
 *
 * "Not" conditions include empty values (`assignee != me()` finds unassigned issues too): the opposite of
 * "mine" is "not mine", whatever SQL thinks of NULL.
 */
final class FilterCompiler
{
    /** field => what ORDER BY sorts on (constants only: nothing from the query text ends up in SQL). */
    private const ORDER = [
        'key' => 'items.id',
        'created' => 'items.created_at',
        'updated' => 'items.updated_at',
        'due' => 'items.due_date',
        'start' => 'items.start_date',
        'resolved' => 'items.completed_at',
        'title' => 'lower(items.title)',
        'points' => 'items.story_points',
        // priorities are listed most important first: "priority DESC" must mean the most important on top
        'priority' => '(select -p.sort from (select id, "order" as sort from item_priorities) p where p.id = items.priority_id)',
        'status' => '(select c.position from board_columns c where c.id = items.column_id)',
        'assignee' => '(select lower(u.name) from users u where u.id = items.assigned_to)',
        'project' => '(select lower(pr.name) from boards b join projects pr on pr.id = b.project_id where b.id = items.board_id)',
        'type' => '(select lower(t.name) from item_types t where t.id = items.item_type_id)',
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
        foreach ($filter->order as $order) {
            $expression = self::ORDER[$order['field']];
            // empty values last, whichever way it is sorted
            $query->orderByRaw("({$expression}) is null")->orderByRaw("{$expression} {$order['dir']}");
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
            'not' => $query->whereNot(fn (Builder $q) => $this->node($q, $node['item'])),
            default => $this->clause($query, $node),
        };
    }

    private function clause(Builder $query, array $clause): void
    {
        ['field' => $field, 'op' => $op, 'values' => $values] = $clause;

        match (FilterFields::FIELDS[$field]['type']) {
            'project' => $this->foreign($query, 'items.board_id', $op, $this->boardsOfProjects($values)),
            'board' => $this->foreign($query, 'items.board_id', $op, $this->named($values, 'board', fn (array $names) => $this->boards->filter(fn ($b) => in_array(mb_strtolower($b->name), $names, true))->map(fn ($b) => [mb_strtolower($b->name), $b->id])->values()->all())),
            'status' => $this->foreign($query, 'items.column_id', $op, $this->named($values, 'status', fn (array $names) => DB::table('board_columns')->whereIn('board_id', $this->boardIds())->whereIn(DB::raw('lower(name)'), $names)->get(['id', 'name'])->map(fn ($r) => [mb_strtolower($r->name), $r->id])->all())),
            'category' => $this->category($query, $op, $values),
            'type' => $this->foreign($query, 'items.item_type_id', $op, $this->named($values, 'type', fn (array $names) => $this->inProjects('item_types', $names))),
            'priority' => $this->foreign($query, 'items.priority_id', $op, $this->named($values, 'priority', fn (array $names) => $this->inProjects('item_priorities', $names))),
            'user' => $this->foreign($query, ['assignee' => 'items.assigned_to', 'reporter' => 'items.reporter_id', 'creator' => 'items.created_by'][$field], $op, $this->people($values)),
            'label' => $this->labels($query, $op, $values),
            'sprint' => $this->foreign($query, 'items.sprint_id', $op, $this->sprints($values)),
            'release' => $this->foreign($query, 'items.release_id', $op, $this->named($values, 'release', fn (array $names) => DB::table('releases')->whereIn('project_id', $this->projectIds)->whereIn(DB::raw('lower(name)'), $names)->get(['id', 'name'])->map(fn ($r) => [mb_strtolower($r->name), $r->id])->all())),
            'issue' => $field === 'key' ? $this->keys($query, $op, $values) : $this->foreign($query, 'items.parent_id', $op, $this->named($values, 'issue', fn (array $names) => DB::table('items')->whereIn('board_id', $this->boardIds())->whereIn(DB::raw('lower(key)'), $names)->get(['id', 'key'])->map(fn ($r) => [mb_strtolower($r->key), $r->id])->all())),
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
        $has = fn (?array $names) => function (QueryBuilder $exists) use ($names) {
            $exists->selectRaw('1')->from('item_label as il')->join('labels as l', 'l.id', '=', 'il.label_id')->whereColumn('il.item_id', 'items.id');
            if ($names !== null) {
                $exists->whereIn(DB::raw('lower(l.name)'), $names);
            }
        };
        if ($op === 'empty' || $op === 'not empty') {
            $op === 'empty' ? $query->whereNotExists($has(null)) : $query->whereExists($has(null));

            return;
        }
        $names = $this->names($values);
        $known = DB::table('labels')->whereIn('project_id', $this->projectIds)->whereIn(DB::raw('lower(name)'), $names)->pluck('name')->map(fn ($n) => mb_strtolower($n))->all();
        $this->missing($names, $known, 'label');

        in_array($op, ['=', 'in'], true) ? $query->whereExists($has($names)) : $query->whereNotExists($has($names));
    }

    private function keys(Builder $query, string $op, array $values): void
    {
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
        $columns = $field === 'text' ? ['items.title', 'items.description', 'items.key'] : ['items.'.$field];
        if ($op === '~') {
            $query->where(fn (Builder $q) => array_map(fn (string $column) => $q->orWhereLike($column, $like), $columns));

            return;
        }
        // "does not contain": in none of the columns, and an empty column contains nothing
        foreach ($columns as $column) {
            $query->where(fn (Builder $q) => $q->whereNotLike($column, $like)->orWhereNull($column));
        }
    }

    private function number(Builder $query, string $column, string $op, array $values): void
    {
        if ($op === 'empty' || $op === 'not empty') {
            $op === 'empty' ? $query->whereNull($column) : $query->whereNotNull($column);

            return;
        }
        $value = (float) ($values[0]['value'] ?? 0);
        $op === '!='
            ? $query->where(fn (Builder $q) => $q->where($column, '!=', $value)->orWhereNull($column))
            : $query->where($column, $op, $value);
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
     * Ids for the names written in a condition; names nothing answers to become warnings.
     *
     * @param  callable(list<string>): list<array{0: string, 1: int}>  $lookup  [lower-case name, id] pairs
     * @return list<int>
     */
    private function named(array $values, string $what, callable $lookup): array
    {
        $names = $this->names($values);
        $found = $names === [] ? [] : $lookup($names);
        $this->missing($names, array_column($found, 0), $what);

        return array_values(array_unique(array_map(fn (array $pair) => (int) $pair[1], $found)));
    }

    /** @return list<array{0: string, 1: int}> */
    private function inProjects(string $table, array $names): array
    {
        return DB::table($table)->whereIn('project_id', $this->projectIds)->whereIn(DB::raw('lower(name)'), $names)
            ->get(['id', 'name'])->map(fn ($r) => [mb_strtolower($r->name), (int) $r->id])->all();
    }

    /** @return list<int> board ids of the projects named by key or name */
    private function boardsOfProjects(array $values): array
    {
        $projects = $this->cache['projects'] ??= DB::table('projects')->whereIn('id', $this->projectIds)->get(['id', 'key', 'name']);
        $ids = $this->named($values, 'project', fn (array $names) => $projects
            ->flatMap(fn ($p) => [[mb_strtolower((string) $p->key), (int) $p->id], [mb_strtolower($p->name), (int) $p->id]])
            ->filter(fn (array $pair) => in_array($pair[0], $names, true))->values()->all());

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
        $members = $this->cache['members'] ??= $this->workspace->users()->get(['users.id', 'users.name', 'users.email']);

        return array_values(array_unique([...$ids, ...$this->named($values, 'person', fn (array $names) => $members
            ->flatMap(fn ($u) => [[mb_strtolower($u->name), (int) $u->id], [mb_strtolower($u->email), (int) $u->id]])
            ->filter(fn (array $pair) => in_array($pair[0], $names, true))->values()->all())]));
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

        return array_values(array_unique([...$ids, ...$this->named($values, 'sprint', fn (array $names) => DB::table('sprints')->whereIn('board_id', $this->boardIds())->whereIn(DB::raw('lower(name)'), $names)->get(['id', 'name'])->map(fn ($r) => [mb_strtolower($r->name), (int) $r->id])->all())]));
    }

    /** @param  list<string>  $asked  @param  list<string>  $found */
    private function missing(array $asked, array $found, string $what): void
    {
        foreach (array_diff($asked, $found) as $name) {
            $this->warnings[] = "No {$what} called “{$name}” in the projects you can open.";
        }
    }
}
