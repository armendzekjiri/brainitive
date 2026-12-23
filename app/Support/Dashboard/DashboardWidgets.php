<?php

namespace App\Support\Dashboard;

use App\Http\Controllers\FilterController;
use App\Models\SavedFilter;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Filters\IssueFilter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The widgets a dashboard can show (v1.56.0): the catalog (title, group, default size, settings), the check
 * of a saved layout, and each widget's data. A new widget is one entry in TYPES plus one method in WidgetData
 * that returns one of the shared payloads (list, stat, bars, lines, progress, note, links) — the page needs no
 * new component for it.
 *
 * Settings fields: project (optional, one the reader can open), board, filter ("saved:<uuid>" or
 * "starter:<key>"), number (min / max / default), select (options, default), text, textarea.
 */
final class DashboardWidgets
{
    /** A widget is 3 to 12 of the grid's 12 columns wide; `size` in TYPES names the width it starts with. */
    public const MIN_COLS = 3;

    public const MAX_COLS = 12;

    private const START_COLS = ['sm' => 4, 'md' => 6, 'lg' => 8, 'full' => 12];

    /** auto = as tall as its content; the others are fixed, and the content scrolls inside. */
    public const HEIGHTS = ['auto', 'sm', 'md', 'lg'];

    /** How counted issues are drawn. */
    private const CHARTS = ['bars' => 'Ranked bars', 'columns' => 'Columns', 'doughnut' => 'Doughnut'];

    public const MAX_WIDGETS = 30;

    private const PROJECT = ['type' => 'project', 'label' => 'Project', 'optional' => true, 'empty' => 'All projects'];

    private const ROWS = ['type' => 'number', 'label' => 'Rows', 'min' => 3, 'max' => 25, 'default' => 8];

    private const WHO = ['type' => 'select', 'label' => 'Whose', 'options' => ['me' => 'Mine', 'all' => 'Everyone’s'], 'default' => 'me'];

    private const GROUPS_BY = ['statusCategory' => 'Status category', 'status' => 'Status', 'assignee' => 'Assignee', 'priority' => 'Priority', 'type' => 'Type', 'project' => 'Project', 'label' => 'Label'];

    public const TYPES = [
        'assigned' => ['title' => 'Assigned to me', 'group' => 'My work', 'icon' => 'user-check', 'size' => 'md', 'description' => 'Your open issues, the most urgent first.', 'settings' => ['project' => self::PROJECT, 'limit' => self::ROWS]],
        'due_soon' => ['title' => 'Due soon', 'group' => 'My work', 'icon' => 'calendar-clock', 'size' => 'md', 'description' => 'Open issues that are overdue or due in the next days.', 'settings' => ['days' => ['type' => 'number', 'label' => 'Days ahead', 'min' => 1, 'max' => 60, 'default' => 7], 'who' => self::WHO, 'project' => self::PROJECT, 'limit' => self::ROWS]],
        'time_week' => ['title' => 'My time this week', 'group' => 'My work', 'icon' => 'clock', 'size' => 'sm', 'description' => 'The hours you logged, day by day.', 'settings' => []],
        'filter_results' => ['title' => 'Filter results', 'group' => 'Filters', 'icon' => 'list-filter', 'size' => 'md', 'description' => 'The issues of one of your filters.', 'settings' => ['filter' => ['type' => 'filter', 'label' => 'Filter'], 'limit' => self::ROWS]],
        'filter_count' => ['title' => 'Filter count', 'group' => 'Filters', 'icon' => 'hash', 'size' => 'sm', 'description' => 'How many issues a filter finds, as one number.', 'settings' => ['filter' => ['type' => 'filter', 'label' => 'Filter']]],
        'filter_chart' => ['title' => 'Issues by …', 'group' => 'Filters', 'icon' => 'chart-bar', 'size' => 'md', 'description' => 'A filter’s issues counted by status, assignee, priority and more.', 'settings' => ['filter' => ['type' => 'filter', 'label' => 'Filter'], 'group' => ['type' => 'select', 'label' => 'Count by', 'options' => self::GROUPS_BY, 'default' => 'statusCategory'], 'chart' => ['type' => 'select', 'label' => 'Chart', 'options' => self::CHARTS, 'default' => 'bars']]],
        'projects' => ['title' => 'Projects', 'group' => 'Projects', 'icon' => 'folder-kanban', 'size' => 'md', 'description' => 'Your projects with their open issues.', 'settings' => []],
        'status_chart' => ['title' => 'Issues by status', 'group' => 'Projects', 'icon' => 'chart-pie', 'size' => 'sm', 'description' => 'To do, in progress and done at a glance.', 'settings' => ['project' => self::PROJECT, 'chart' => ['type' => 'select', 'label' => 'Chart', 'options' => self::CHARTS, 'default' => 'doughnut']]],
        'created_resolved' => ['title' => 'Created vs. resolved', 'group' => 'Projects', 'icon' => 'chart-line', 'size' => 'md', 'description' => 'Are issues closed as fast as they come in?', 'settings' => ['project' => self::PROJECT, 'days' => ['type' => 'select', 'label' => 'Period', 'options' => ['14' => '14 days', '30' => '30 days', '90' => '90 days'], 'default' => '30']]],
        'recent' => ['title' => 'Recently updated', 'group' => 'Projects', 'icon' => 'history', 'size' => 'md', 'description' => 'Issues and pages that changed last.', 'settings' => ['project' => self::PROJECT, 'limit' => self::ROWS]],
        'activity' => ['title' => 'Activity', 'group' => 'Projects', 'icon' => 'activity', 'size' => 'md', 'description' => 'Who did what on issues, newest first.', 'settings' => ['project' => self::PROJECT, 'limit' => self::ROWS]],
        'releases' => ['title' => 'Upcoming releases', 'group' => 'Projects', 'icon' => 'rocket', 'size' => 'sm', 'description' => 'Releases that are not out yet, by date.', 'settings' => ['limit' => self::ROWS]],
        'sprint' => ['title' => 'Sprint progress', 'group' => 'Scrum', 'icon' => 'gauge', 'size' => 'sm', 'description' => 'How far the running sprint of a board is.', 'settings' => ['board' => ['type' => 'board', 'label' => 'Board']]],
        'burndown' => ['title' => 'Burndown', 'group' => 'Scrum', 'icon' => 'trending-down', 'size' => 'md', 'description' => 'Remaining work of the running sprint against the ideal line.', 'settings' => ['board' => ['type' => 'board', 'label' => 'Board']]],
        'workload' => ['title' => 'Workload', 'group' => 'People', 'icon' => 'users', 'size' => 'md', 'description' => 'Open issues per person.', 'settings' => ['project' => self::PROJECT, 'chart' => ['type' => 'select', 'label' => 'Chart', 'options' => self::CHARTS, 'default' => 'bars']]],
        'notifications' => ['title' => 'Unread notifications', 'group' => 'Inboxes', 'icon' => 'bell', 'size' => 'sm', 'description' => 'What you have not read yet.', 'settings' => ['limit' => self::ROWS]],
        'captures' => ['title' => 'Capture inbox', 'group' => 'Inboxes', 'icon' => 'lightbulb', 'size' => 'sm', 'description' => 'Your captured ideas that are not sorted yet.', 'settings' => ['limit' => self::ROWS]],
        'documents_inbox' => ['title' => 'Documents inbox', 'group' => 'Inboxes', 'icon' => 'scan-text', 'size' => 'sm', 'description' => 'Scans and uploads you have not filed yet.', 'settings' => ['limit' => self::ROWS]],
        'tickets' => ['title' => 'Open tickets', 'group' => 'Customers', 'icon' => 'life-buoy', 'size' => 'md', 'description' => 'Helpdesk tickets that are not solved, the most pressing first.', 'settings' => ['who' => self::WHO, 'limit' => self::ROWS]],
        'leads' => ['title' => 'New leads', 'group' => 'Customers', 'icon' => 'magnet', 'size' => 'sm', 'description' => 'The latest entries of your lead forms.', 'settings' => ['limit' => self::ROWS]],
        'contracts_upcoming' => ['title' => 'Contracts to act on', 'group' => 'Contracts', 'icon' => 'file-signature', 'size' => 'md', 'description' => 'Contracts that renew or must be cancelled soon, and warranties about to end.', 'settings' => ['days' => ['type' => 'number', 'label' => 'Days ahead', 'min' => 7, 'max' => 365, 'default' => 60], 'limit' => self::ROWS]],
        'contracts_cost' => ['title' => 'Contract costs', 'group' => 'Contracts', 'icon' => 'wallet', 'size' => 'sm', 'description' => 'What your running contracts cost per month and per year.', 'settings' => []],
        'links' => ['title' => 'Quick links', 'group' => 'Other', 'icon' => 'link', 'size' => 'sm', 'description' => 'Your own list of links.', 'settings' => ['links' => ['type' => 'textarea', 'label' => 'Links', 'max' => 4000, 'help' => 'One per line: Name | https://example.com']]],
        'note' => ['title' => 'Note', 'group' => 'Other', 'icon' => 'sticky-note', 'size' => 'sm', 'description' => 'A few lines to yourself.', 'settings' => ['text' => ['type' => 'textarea', 'label' => 'Text', 'max' => 4000]]],
    ];

    /** A new dashboard starts with these. */
    /** Rows that fill the 12 columns: 6 + 6, 8 + 4, 8 + 4, 4. */
    private const STARTER = [['assigned', 'md'], ['due_soon', 'md'], ['projects', 'lg'], ['status_chart', 'sm'], ['recent', 'lg'], ['notifications', 'sm'], ['time_week', 'sm']];

    /** @return list<array{id: string, type: string, cols: int, height: string, title: ?string, settings: array<string, mixed>}> */
    public static function defaults(): array
    {
        return array_map(fn (array $entry, int $i) => [
            'id' => 'w'.($i + 1), 'type' => $entry[0], 'cols' => self::START_COLS[$entry[1]], 'height' => 'auto', 'title' => null, 'settings' => self::settings($entry[0], [], null, null),
        ], self::STARTER, array_keys(self::STARTER));
    }

    /** The catalog for the "Add widget" dialog and the settings forms. */
    public static function catalog(): array
    {
        return collect(self::TYPES)->map(fn (array $type, string $key) => [
            'type' => $key,
            'title' => $type['title'],
            'group' => $type['group'],
            'icon' => $type['icon'],
            'cols' => self::START_COLS[$type['size']],
            'description' => $type['description'],
            'settings' => collect($type['settings'])->map(fn (array $field, string $name) => ['name' => $name, ...$field])->values()->all(),
        ])->values()->all();
    }

    /**
     * A layout as it may be stored: known types, widths of 3 to 12 columns, known heights, settings that fit their fields and name only what
     * this person can open. Whatever does not fit is dropped or set back to its default — never an error for
     * a widget whose project was deleted since.
     *
     * @return list<array{id: string, type: string, cols: int, height: string, title: ?string, settings: array<string, mixed>}>
     */
    public static function normalize(mixed $widgets, User $user, Workspace $workspace): array
    {
        if (! is_array($widgets)) {
            return [];
        }
        $clean = [];
        $seen = [];
        $scope = null; // the projects and boards this person can open: looked up once, and only when a setting needs it
        foreach (array_slice(array_values($widgets), 0, self::MAX_WIDGETS) as $widget) {
            if (! is_array($widget) || ! is_string($widget['type'] ?? null) || ! isset(self::TYPES[$widget['type']])) {
                continue;
            }
            $id = is_string($widget['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,40}\z/', $widget['id']) ? $widget['id'] : 'w'.Str::lower(Str::random(8));
            if (isset($seen[$id])) {
                $id = 'w'.Str::lower(Str::random(8));
            }
            $seen[$id] = true;
            $title = is_string($widget['title'] ?? null) ? trim($widget['title']) : '';
            $clean[] = [
                'id' => $id,
                'type' => $widget['type'],
                'cols' => is_numeric($widget['cols'] ?? null) ? max(self::MIN_COLS, min(self::MAX_COLS, (int) $widget['cols'])) : self::START_COLS[self::TYPES[$widget['type']]['size']],
                'height' => in_array($widget['height'] ?? null, self::HEIGHTS, true) ? $widget['height'] : 'auto',
                'title' => $title === '' ? null : mb_substr($title, 0, 80),
                'settings' => self::settings($widget['type'], is_array($widget['settings'] ?? null) ? $widget['settings'] : [], $user, $workspace, $scope),
            ];
        }

        return $clean;
    }

    /** @return array<string, mixed> */
    private static function settings(string $type, array $given, ?User $user, ?Workspace $workspace, ?array &$scope = null): array
    {
        $settings = [];
        foreach (self::TYPES[$type]['settings'] as $name => $field) {
            $value = $given[$name] ?? null;
            $settings[$name] = match ($field['type']) {
                'number' => is_numeric($value) ? max($field['min'], min($field['max'], (int) $value)) : $field['default'],
                'select' => is_scalar($value) && isset($field['options'][(string) $value]) ? (string) $value : $field['default'],
                // characters, not display width (Str::limit would cut CJK text at half its length)
                'text', 'textarea' => is_string($value) ? mb_substr($value, 0, $field['max'] ?? 200) : '',
                'project' => $user && is_numeric($value) && in_array((int) $value, ($scope ??= IssueFilter::scope($user, $workspace))[0], true) ? (int) $value : null,
                'board' => $user && is_numeric($value) && ($scope ??= IssueFilter::scope($user, $workspace))[1]->contains('id', (int) $value) ? (int) $value : null,
                'filter' => $user && is_string($value) && self::filterQuery($value, $user, $workspace) !== null ? $value : null,
                default => null,
            };
        }

        return $settings;
    }

    /** The query text of a filter setting ("saved:<uuid>" the reader may open, or "starter:<key>"), or null. */
    public static function filterQuery(?string $setting, User $user, Workspace $workspace): ?string
    {
        if (! is_string($setting) || ! str_contains($setting, ':')) {
            return null;
        }
        [$kind, $key] = explode(':', $setting, 2);
        if ($kind === 'starter') {
            return FilterController::STARTERS[$key]['query'] ?? null;
        }
        if ($kind !== 'saved' || ! Str::isUuid($key)) {
            return null;
        }

        return SavedFilter::where('workspace_id', $workspace->id)->where('uuid', strtolower($key))->visibleTo($user)->value('query');
    }

    /**
     * What a widget shows right now, for this person. Always an array with a `kind`:
     * list | stat | bars | lines | progress | note | links | setup (something must be chosen first) | error.
     */
    public static function data(array $widget, User $user, Workspace $workspace): array
    {
        try {
            return (new WidgetData($user, $workspace))->{Str::camel($widget['type'])}($widget['settings']);
        } catch (Throwable $e) {
            report($e);

            return ['kind' => 'error', 'message' => 'This widget could not be loaded.'];
        }
    }

    /** What the settings forms offer: the projects, boards and filters this person can choose. */
    public static function choices(User $user, Workspace $workspace): array
    {
        [$projectIds, $boards] = IssueFilter::scope($user, $workspace);
        $projects = DB::table('projects')->whereIn('id', $projectIds)->orderBy('name')->get(['id', 'name', 'key']);
        $names = $projects->pluck('name', 'id');

        return [
            'projects' => $projects->map(fn ($p) => ['value' => (int) $p->id, 'label' => $p->name])->all(),
            'boards' => $boards->sortBy('name')->map(fn ($b) => ['value' => (int) $b->id, 'label' => ($names[$b->project_id] ?? '').' · '.$b->name])->values()->all(),
            'filters' => [
                ...SavedFilter::where('workspace_id', $workspace->id)->visibleTo($user)->orderBy('name')->get(['uuid', 'name'])
                    ->map(fn (SavedFilter $f) => ['value' => 'saved:'.$f->uuid, 'label' => $f->name])->all(),
                ...collect(FilterController::STARTERS)->map(fn (array $s, string $key) => ['value' => 'starter:'.$key, 'label' => $s['name']])->values()->all(),
            ],
        ];
    }
}
