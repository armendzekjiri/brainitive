<?php

namespace App\Support\Dashboard;

use App\Models\ActivityLog;
use App\Models\Capture;
use App\Models\Document;
use App\Models\Item;
use App\Models\Lead;
use App\Models\Page;
use App\Models\Release;
use App\Models\Sprint;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Boards\SprintReport;
use App\Support\Contracts\Contracts;
use App\Support\Filters\FilterFields;
use App\Support\Filters\FilterParser;
use App\Support\Filters\FilterPrinter;
use App\Support\Filters\FilterQuery;
use App\Support\Filters\FilterSyntaxError;
use App\Support\Filters\IssueFilter;
use App\Support\Filters\IssueRows;
use App\Support\Notifications\NotificationInbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

/**
 * The data of each dashboard widget (v1.56.0), one method per type (the camel-cased key of
 * DashboardWidgets::TYPES). Everything is limited to what this person can open in this workspace: issues go
 * through IssueFilter, the rest through the same project list.
 *
 * Payloads (the page has one renderer per kind):
 * - list:     items [{title, url, key?, subtitle?, meta?, tone?, badge?}], total?, more? {label, url}, empty
 * - stat:     value, label, url?
 * - bars:     bars [{label, value, color?, url?}], total, unit?, chart: bars | columns | doughnut, semantic?, headline?
 * - lines:    labels [], series [{name, role: series|reference, values [number|null]}]
 * - progress: done, total, unit, label, sub?, url?
 * - note:     text        - links: links [{label, url}]
 * - setup:    message (a setting is missing)
 */
final class WidgetData
{
    /** @var list<int> */
    private array $projectIds;

    /** @var Collection<int, object> */
    private Collection $boards;

    private string $timezone;

    public function __construct(private readonly User $user, private readonly Workspace $workspace)
    {
        [$this->projectIds, $this->boards] = IssueFilter::scope($user, $workspace);
        $this->timezone = $user->localTimezone();
    }

    // ── my work ───────────────────────────────────────────────────────────

    public function assigned(array $s): array
    {
        return $this->issueList('assignee = me() AND statusCategory != done ORDER BY due, priority DESC, updated DESC', $s, 'Nothing is assigned to you. Enjoy.');
    }

    public function dueSoon(array $s): array
    {
        $mine = ($s['who'] ?? 'me') === 'me' ? 'assignee = me() AND ' : '';

        return $this->issueList("{$mine}due <= ".(int) ($s['days'] ?? 7).'d AND statusCategory != done ORDER BY due, priority DESC', $s, 'Nothing is due.');
    }

    public function timeWeek(array $s): array
    {
        $start = CarbonImmutable::now($this->timezone)->startOfWeek(CarbonImmutable::MONDAY);
        $minutes = DB::table('time_entries')->where('workspace_id', $this->workspace->id)->where('user_id', $this->user->id)
            ->whereBetween('spent_on', [$start->toDateString(), $start->addDays(6)->toDateString()])
            ->selectRaw('spent_on, sum(minutes) as minutes')->groupBy('spent_on')->pluck('minutes', 'spent_on')
            ->mapWithKeys(fn ($m, $day) => [substr((string) $day, 0, 10) => (int) $m]);

        $bars = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $start->addDays($i);
            $bars[] = ['label' => $day->format('D'), 'value' => round(($minutes[$day->toDateString()] ?? 0) / 60, 2)];
        }

        return ['kind' => 'bars', 'bars' => $bars, 'total' => round($minutes->sum() / 60, 2), 'unit' => 'h', 'chart' => 'columns', 'headline' => true,
            'more' => Route::has('timesheet.index') ? ['label' => 'Timesheet', 'url' => route('timesheet.index', $this->workspace->slug)] : null];
    }

    // ── filters ───────────────────────────────────────────────────────────

    public function filterResults(array $s): array
    {
        if (($query = $this->filterText($s)) === null) {
            return self::setup('Choose a filter in the settings.');
        }

        return $this->issueList($query, [...$s, 'project' => null], 'This filter finds nothing right now.', $s['filter']);
    }

    public function filterCount(array $s): array
    {
        if (($query = $this->filterText($s)) === null) {
            return self::setup('Choose a filter in the settings.');
        }
        $filter = $this->filter($query);
        if (is_array($filter)) {
            return $filter;
        }

        return ['kind' => 'stat', 'value' => $filter->query->toBase()->getCountForPagination(), 'label' => 'issues', 'url' => $this->filterUrl($s['filter'], $query)];
    }

    public function filterChart(array $s): array
    {
        $query = $this->filterText($s) ?? 'statusCategory != done';
        $filter = $this->filter($query);

        return is_array($filter) ? $filter : $this->grouped($filter, (string) ($s['group'] ?? 'statusCategory'), (string) ($s['chart'] ?? 'bars'));
    }

    // ── projects ──────────────────────────────────────────────────────────

    public function projects(array $s): array
    {
        $open = $this->filter('statusCategory != done');
        $counts = is_array($open) ? collect() : $open->query->toBase()->reorder()->select('items.board_id', DB::raw('count(*) as n'))->groupBy('items.board_id')->pluck('n', 'board_id');
        $perProject = $this->boards->groupBy('project_id')->map(fn (Collection $boards) => (int) $boards->sum(fn ($b) => (int) ($counts[$b->id] ?? 0)));

        $items = DB::table('projects')->whereIn('id', $this->projectIds)->orderBy('name')->get(['id', 'name', 'slug', 'key', 'color'])->map(fn ($p) => [
            'title' => $p->name,
            'key' => $p->key,
            'url' => route('projects.show', [$this->workspace->slug, $p->slug]),
            'meta' => ($n = $perProject[$p->id] ?? 0) === 1 ? '1 open issue' : "{$n} open issues",
            'color' => $p->color,
        ])->all();

        return ['kind' => 'list', 'items' => $items, 'empty' => 'You are not in a project of this workspace yet.'];
    }

    public function statusChart(array $s): array
    {
        $filter = $this->filter('', $s['project'] ?? null);

        return is_array($filter) ? $filter : $this->grouped($filter, 'statusCategory', (string) ($s['chart'] ?? 'doughnut'));
    }

    public function createdResolved(array $s): array
    {
        $days = (int) ($s['days'] ?? 30);
        $today = CarbonImmutable::now($this->timezone)->startOfDay();
        $from = $today->subDays($days - 1);
        $scope = $this->filter('', $s['project'] ?? null);
        if (is_array($scope)) {
            return $scope;
        }
        $perDay = function (string $column) use ($scope, $from) {
            $counts = [];
            // only the one timestamp: the base query selects whole issues, descriptions included
            foreach ((clone $scope->query)->toBase()->reorder()->select("items.{$column}")->where("items.{$column}", '>=', $from->utc())->pluck("items.{$column}") as $at) {
                $day = CarbonImmutable::parse($at, 'UTC')->setTimezone($this->timezone)->toDateString();
                $counts[$day] = ($counts[$day] ?? 0) + 1;
            }

            return $counts;
        };
        [$created, $resolved] = [$perDay('created_at'), $perDay('completed_at')];

        $labels = $createdLine = $resolvedLine = [];
        [$c, $r] = [0, 0];
        for ($i = 0; $i < $days; $i++) {
            $day = $from->addDays($i)->toDateString();
            $labels[] = $day;
            $createdLine[] = $c += $created[$day] ?? 0;
            $resolvedLine[] = $r += $resolved[$day] ?? 0;
        }

        return ['kind' => 'lines', 'labels' => $labels, 'series' => [
            ['name' => 'Created', 'role' => 'reference', 'values' => $createdLine],
            ['name' => 'Resolved', 'role' => 'series', 'values' => $resolvedLine],
        ], 'summary' => "{$c} created, {$r} resolved in {$days} days"];
    }

    public function recent(array $s): array
    {
        $limit = (int) ($s['limit'] ?? 8);
        $filter = $this->filter('ORDER BY updated DESC', $s['project'] ?? null);
        if (is_array($filter)) {
            return $filter;
        }
        $entries = collect(IssueRows::of($filter->query, $this->workspace, $limit))->map(fn (array $row) => [...$this->issueItem($row), 'at' => $row['updated_at']]);

        $projects = DB::table('projects')->whereIn('id', $this->projectIds)->get(['id', 'name', 'slug'])->keyBy('id');
        $pageProjects = ($s['project'] ?? null) ? [(int) $s['project']] : $this->projectIds;
        Page::query()->whereIn('project_id', $pageProjects)->where('type', '!=', 'folder')->visibleTo($this->user)
            ->latest('updated_at')->limit($limit)->get(['id', 'uuid', 'name', 'project_id', 'updated_at'])
            ->each(fn (Page $page) => isset($projects[$page->project_id]) && $entries->push([
                'title' => $page->name,
                'url' => route('pages.show', [$this->workspace->slug, $projects[$page->project_id]->slug, $page->uuid]),
                'subtitle' => 'Page · '.$projects[$page->project_id]->name,
                'at' => $page->updated_at?->toIso8601String(),
            ]));

        return ['kind' => 'list', 'items' => $entries->sortByDesc('at')->take($limit)->values()->all(), 'empty' => 'Nothing has been changed yet.'];
    }

    public function activity(array $s): array
    {
        $boardIds = ($s['project'] ?? null) ? $this->boards->where('project_id', (int) $s['project'])->pluck('id') : $this->boards->pluck('id');
        $logs = ActivityLog::query()
            ->whereIn('loggable_type', array_unique([Item::class, (new Item)->getMorphClass()]))
            ->whereIn('loggable_id', Item::query()->whereIn('board_id', $boardIds)->select('id'))
            // the last 30 days: without a window the newest rows of a quiet project are searched for through
            // the whole table
            ->where('created_at', '>=', now()->subDays(30))
            ->with('user:id,name')->latest('id')->limit((int) ($s['limit'] ?? 8))->get();
        $rows = collect(IssueRows::present(Item::query()->whereIn('id', $logs->pluck('loggable_id'))->with(IssueRows::WITH)->get(), $this->workspace))->keyBy('id');
        $verbs = ['created' => 'created', 'commented' => 'commented on', 'moved' => 'moved', 'work_logged' => 'logged work on', 'attachment_added' => 'attached a file to', 'attachment_removed' => 'removed a file from', 'labels_changed' => 'changed the labels of'];

        $items = $logs->filter(fn (ActivityLog $log) => isset($rows[$log->loggable_id]))->map(fn (ActivityLog $log) => [
            'title' => ($log->user?->name ?? 'Someone').' '.($verbs[$log->action] ?? 'updated').' '.$rows[$log->loggable_id]['key'],
            'subtitle' => $rows[$log->loggable_id]['title'],
            'url' => $rows[$log->loggable_id]['url'],
            'at' => $log->created_at?->toIso8601String(),
        ])->values()->all();

        return ['kind' => 'list', 'items' => $items, 'empty' => 'Nothing has happened yet.'];
    }

    public function releases(array $s): array
    {
        $projects = DB::table('projects')->whereIn('id', $this->projectIds)->get(['id', 'name', 'slug'])->keyBy('id');
        $items = Release::query()->whereIn('project_id', $this->projectIds)->where('status', Release::STATUS_UNRELEASED)
            ->orderByRaw('release_date is null')->orderBy('release_date')->orderBy('id')->limit((int) ($s['limit'] ?? 8))->get()
            ->map(fn (Release $release) => [
                'title' => $release->name,
                'subtitle' => $projects[$release->project_id]->name ?? '',
                'url' => isset($projects[$release->project_id]) ? route('releases.index', [$this->workspace->slug, $projects[$release->project_id]->slug]) : null,
                'date' => $release->release_date ? CarbonImmutable::parse($release->release_date)->toDateString() : null,
                // late = its day is before the reader's today (days compared as days, never as moments in two zones)
                'tone' => $release->release_date && CarbonImmutable::parse($release->release_date)->toDateString() < $this->today() ? 'danger' : null,
            ])->all();

        return ['kind' => 'list', 'items' => $items, 'empty' => 'No release is planned.'];
    }

    // ── scrum ─────────────────────────────────────────────────────────────

    public function sprint(array $s): array
    {
        $sprint = $this->activeSprint($s);
        if (is_array($sprint)) {
            return $sprint;
        }
        $burn = SprintReport::burndown($sprint);
        $remaining = collect($burn['days'])->pluck('remaining')->filter(fn ($value) => $value !== null)->last() ?? $burn['total'];
        // whole calendar days between the reader's today and the sprint's last day
        $left = $sprint->end_date
            ? (int) round(CarbonImmutable::parse($this->today(), 'UTC')->diffInDays(CarbonImmutable::parse(CarbonImmutable::parse($sprint->end_date)->toDateString(), 'UTC'), false))
            : null;

        return [
            'kind' => 'progress',
            'done' => $burn['total'] - (int) $remaining,
            'total' => $burn['total'],
            'unit' => $burn['unit'],
            'label' => $sprint->name,
            'sub' => $left === null ? null : ($left < 0 ? 'Ended '.abs($left).' '.Str::plural('day', abs($left)).' ago' : ($left === 0 ? 'Ends today' : "{$left} ".Str::plural('day', $left).' left')),
            'url' => $this->boardUrl((int) $sprint->board_id),
        ];
    }

    public function burndown(array $s): array
    {
        $sprint = $this->activeSprint($s);
        if (is_array($sprint)) {
            return $sprint;
        }
        $burn = SprintReport::burndown($sprint);

        return ['kind' => 'lines', 'labels' => array_column($burn['days'], 'date'), 'series' => [
            ['name' => 'Ideal', 'role' => 'reference', 'values' => array_column($burn['days'], 'ideal')],
            ['name' => 'Remaining', 'role' => 'series', 'values' => array_column($burn['days'], 'remaining')],
        ], 'summary' => $sprint->name.' · '.$burn['total'].' '.$burn['unit']];
    }

    // ── people ────────────────────────────────────────────────────────────

    public function workload(array $s): array
    {
        $filter = $this->filter('statusCategory != done', $s['project'] ?? null);

        return is_array($filter) ? $filter : $this->grouped($filter, 'assignee', (string) ($s['chart'] ?? 'bars'));
    }

    // ── inboxes ───────────────────────────────────────────────────────────

    public function notifications(array $s): array
    {
        $unread = NotificationInbox::own($this->user)->whereNull('archived_at')->whereNull('read_at');
        $items = (clone $unread)->latest()->limit((int) ($s['limit'] ?? 8))->get()->map(function ($notification) {
            $data = NotificationInbox::data($notification);
            $url = $data['url'] ?? $data['item_url'] ?? null;

            return [
                'title' => (string) ($data['title'] ?? $data['item_title'] ?? 'Notification'),
                'subtitle' => is_string($data['body'] ?? null) ? Str::limit($data['body'], 120) : ($data['when_label'] ?? null),
                // only our own addresses: a notification's data is not a place to send people elsewhere from
                'url' => is_string($url) && str_starts_with($url, '/') && ! str_starts_with($url, '//') ? $url : route('notifications.page'),
                'at' => $notification->created_at?->toIso8601String(),
            ];
        })->all();

        return ['kind' => 'list', 'items' => $items, 'total' => $unread->count(), 'empty' => 'You have read everything.', 'more' => ['label' => 'Inbox', 'url' => route('notifications.page')]];
    }

    public function captures(array $s): array
    {
        $inbox = Capture::query()->where('user_id', $this->user->id)->whereNull('archived_at')->whereNull('processed_at');
        $items = (clone $inbox)->latest('captured_at')->limit((int) ($s['limit'] ?? 8))->get()->map(fn (Capture $capture) => [
            'title' => Str::limit(strtok((string) $capture->text, "\n") ?: 'Capture', 120),
            'url' => route('captures.index').'#capture-'.$capture->id,
            'at' => $capture->captured_at?->toIso8601String(),
        ])->all();

        return ['kind' => 'list', 'items' => $items, 'total' => $inbox->count(), 'empty' => 'Your capture inbox is empty.', 'more' => ['label' => 'Captures', 'url' => route('captures.index')]];
    }

    public function documentsInbox(array $s): array
    {
        $inbox = Document::query()->where('workspace_id', $this->workspace->id)->whereNull('collection_id')->where('created_by', $this->user->id);
        $items = (clone $inbox)->select(Document::LIST_COLUMNS)->latest('id')->limit((int) ($s['limit'] ?? 8))->get()->map(fn (Document $document) => [
            'title' => $document->title,
            'subtitle' => $document->sender,
            'url' => route('documents.show', [$this->workspace->slug, $document->uuid]),
            'at' => $document->created_at?->toIso8601String(),
        ])->all();

        return ['kind' => 'list', 'items' => $items, 'total' => $inbox->count(), 'empty' => 'Nothing waits to be filed.', 'more' => ['label' => 'Documents', 'url' => route('documents.index', [$this->workspace->slug, 'in' => 'inbox'])]];
    }

    // ── customers ─────────────────────────────────────────────────────────

    public function tickets(array $s): array
    {
        $helpdesks = DB::table('helpdesks')->whereIn('project_id', $this->projectIds)->whereNull('deleted_at')->get(['id', 'name', 'slug', 'project_id'])->keyBy('id');
        $projects = DB::table('projects')->whereIn('id', $this->projectIds)->pluck('slug', 'id');
        $open = Ticket::query()->whereIn('helpdesk_id', $helpdesks->keys())
            ->whereIn('column_id', DB::table('helpdesk_columns')->whereIn('helpdesk_id', $helpdesks->keys())->where('is_done_column', false)->select('id'))
            ->when(($s['who'] ?? 'me') === 'me', fn ($q) => $q->where('assigned_to', $this->user->id));

        $items = (clone $open)->orderByRaw('sla_resolution_due_at is null')->orderBy('sla_resolution_due_at')->latest('id')->limit((int) ($s['limit'] ?? 8))->get()
            ->map(function (Ticket $ticket) use ($helpdesks, $projects) {
                $helpdesk = $helpdesks[$ticket->helpdesk_id];
                $late = $ticket->sla_breached_at !== null || $ticket->sla_resolution_breached || $ticket->sla_first_response_breached;

                return [
                    'key' => $ticket->key,
                    'title' => $ticket->subject,
                    'subtitle' => $helpdesk->name,
                    'url' => route('tickets.show', [$this->workspace->slug, $projects[$helpdesk->project_id], $helpdesk->slug, $ticket->id]),
                    'badge' => $late ? 'SLA missed' : null,
                    'tone' => $late ? 'danger' : null,
                    'at' => $ticket->created_at?->toIso8601String(),
                ];
            })->all();

        return ['kind' => 'list', 'items' => $items, 'total' => $open->count(), 'empty' => 'No open tickets.'];
    }

    public function leads(array $s): array
    {
        $forms = DB::table('lead_forms')->whereIn('project_id', $this->projectIds)->whereNull('deleted_at')->get(['id', 'name', 'slug', 'project_id'])->keyBy('id');
        $projects = DB::table('projects')->whereIn('id', $this->projectIds)->pluck('slug', 'id');
        $items = Lead::query()->whereIn('lead_form_id', $forms->keys())->latest('id')->limit((int) ($s['limit'] ?? 8))->get()->map(fn (Lead $lead) => [
            'title' => $lead->name ?: ($lead->company ?: ($lead->email ?: 'Lead #'.$lead->number)),
            'subtitle' => $forms[$lead->lead_form_id]->name,
            'url' => route('lead-forms.show', [$this->workspace->slug, $projects[$forms[$lead->lead_form_id]->project_id], $forms[$lead->lead_form_id]->slug]),
            'at' => $lead->created_at?->toIso8601String(),
        ])->all();

        return ['kind' => 'list', 'items' => $items, 'empty' => 'No leads yet.'];
    }

    // ── contracts ─────────────────────────────────────────────────────────

    public function contractsUpcoming(array $s): array
    {
        $upcoming = Contracts::upcoming($this->user, $this->workspace, (int) ($s['days'] ?? 60));
        $items = $upcoming->take((int) ($s['limit'] ?? 8))->map(function (array $contract) {
            $days = $contract['days_to_act'] ?? null;

            return [
                'title' => $contract['name'],
                'subtitle' => $contract['provider'] ?? null,
                'url' => $contract['show_url'] ?? route('contracts.index', $this->workspace->slug),
                'meta' => ($contract['kind'] ?? null) === 'warranty' ? 'Warranty ends' : (! empty($contract['auto_renews']) ? 'Renews' : 'Ends'),
                // the day to act: the last day to cancel, or the day it ends
                'date' => $contract['act_by'] ?? $contract['end_date'] ?? null,
                'tone' => is_numeric($days) && (int) $days <= 7 ? 'danger' : null,
            ];
        })->values()->all();

        return ['kind' => 'list', 'items' => $items, 'total' => $upcoming->count(), 'empty' => 'No contract or warranty needs a decision soon.', 'more' => ['label' => 'Contracts', 'url' => route('contracts.index', $this->workspace->slug)]];
    }

    public function contractsCost(array $s): array
    {
        $summary = Contracts::costSummary($this->user, $this->workspace);
        // one row per currency: amounts in different currencies are never added up
        $items = array_map(fn (array $total) => [
            'title' => Number::currency((float) $total['monthly'], $total['currency']).' per month',
            'subtitle' => Number::currency((float) $total['yearly'], $total['currency']).' per year',
            'meta' => $total['contracts'].' '.Str::plural('contract', (int) $total['contracts']),
        ], $summary['totals']);

        return ['kind' => 'list', 'items' => $items, 'empty' => 'No running contract with a price yet.', 'more' => ['label' => 'Contracts', 'url' => route('contracts.index', $this->workspace->slug)]];
    }

    // ── other ─────────────────────────────────────────────────────────────

    public function links(array $s): array
    {
        $links = [];
        foreach (preg_split('/\R/', (string) ($s['links'] ?? '')) ?: [] as $line) {
            [$label, $url] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');
            [$label, $url] = $url === '' ? [$label, $label] : [$label, $url];
            // web addresses and our own paths only: never javascript: or data:
            if ($url !== '' && (preg_match('~^https?://~i', $url) || (str_starts_with($url, '/') && ! str_starts_with($url, '//')))) {
                $links[] = ['label' => Str::limit($label, 80), 'url' => $url];
            }
        }

        return $links === [] ? self::setup('Add your links in the settings.') : ['kind' => 'links', 'links' => array_slice($links, 0, 30)];
    }

    public function note(array $s): array
    {
        $text = trim((string) ($s['text'] ?? ''));

        return $text === '' ? self::setup('Write your note in the settings.') : ['kind' => 'note', 'text' => $text];
    }

    // ── shared ────────────────────────────────────────────────────────────

    private static function setup(string $message): array
    {
        return ['kind' => 'setup', 'message' => $message];
    }

    /**
     * A filter over this workspace, optionally inside one project — or the payload that says why not.
     *
     * @return IssueFilter|array{kind: string, message: string}
     */
    private function filter(string $query, ?int $projectId = null): IssueFilter|array
    {
        try {
            $parsed = FilterParser::parse($query);
        } catch (FilterSyntaxError $e) {
            return ['kind' => 'error', 'message' => 'The filter cannot be read: '.$e->getMessage()];
        }
        if ($projectId !== null) {
            $key = DB::table('projects')->where('id', $projectId)->whereIn('id', $this->projectIds)->value('key');
            if ($key === null) {
                return self::setup('The chosen project is gone. Choose another in the settings.');
            }
            $project = ['type' => 'clause', 'field' => 'project', 'op' => '=', 'values' => [['kind' => 'text', 'value' => $key]]];
            $parsed = new FilterQuery($parsed->where === null ? $project : ['type' => 'and', 'items' => [$project, $parsed->where]], $parsed->order);
        }

        return IssueFilter::of($this->user, $this->workspace, $parsed);
    }

    private function filterText(array $s): ?string
    {
        return DashboardWidgets::filterQuery($s['filter'] ?? null, $this->user, $this->workspace);
    }

    /** Where "see all" leads: the Filters page with this filter or query. */
    private function filterUrl(?string $setting, string $query): string
    {
        if (is_string($setting) && str_starts_with($setting, 'saved:')) {
            return route('filters.index', [$this->workspace->slug, 'filter' => substr($setting, 6)]);
        }

        return route('filters.index', [$this->workspace->slug, 'q' => $query]);
    }

    private function issueList(string $query, array $s, string $empty, ?string $setting = null): array
    {
        $filter = $this->filter($query, $s['project'] ?? null);
        if (is_array($filter)) {
            return $filter;
        }
        $rows = IssueRows::of(clone $filter->query, $this->workspace, (int) ($s['limit'] ?? 8));

        return [
            'kind' => 'list',
            'items' => array_map($this->issueItem(...), $rows),
            'total' => $filter->query->toBase()->getCountForPagination(),
            'empty' => $empty,
            'more' => ['label' => 'See all', 'url' => $this->filterUrl($setting, FilterPrinter::print($filter->parsed))],
        ];
    }

    /** The reader's own today (Y-m-d). */
    private function today(): string
    {
        return CarbonImmutable::now($this->timezone)->toDateString();
    }

    private function issueItem(array $row): array
    {
        return [
            'key' => $row['key'],
            'title' => $row['title'],
            'url' => $row['url'],
            'status' => $row['status'],
            'priority' => $row['priority'],
            'date' => $row['due_date'],
            'tone' => $row['due_date'] !== null && $row['status'] !== null && $row['status']['category'] !== 'done' && $row['due_date'] < $this->today() ? 'danger' : null,
        ];
    }

    /** A filter's issues counted by one field, as bars that open the Filters page narrowed to that bar. */
    private function grouped(IssueFilter $filter, string $by, string $chart = 'bars'): array
    {
        $base = fn () => (clone $filter->query)->toBase()->reorder();
        $count = fn (string $column) => $base()->select($column.' as k', DB::raw('count(*) as n'))->groupBy($column)->pluck('n', 'k');
        $narrow = function (string $field, ?string $value) use ($filter) {
            $clause = ['type' => 'clause', 'field' => $field, 'op' => $value === null ? 'empty' : '=', 'values' => $value === null ? [] : [['kind' => 'text', 'value' => $value]]];
            $where = $filter->parsed->where === null ? $clause : ['type' => 'and', 'items' => [$filter->parsed->where, $clause]];

            return route('filters.index', [$this->workspace->slug, 'q' => FilterPrinter::print(new FilterQuery($where, $filter->parsed->order))]);
        };
        // names repeat across projects ("High" in each): one bar per name
        $byName = function (Collection $counts, Collection $names, string $field, string $none) use ($narrow) {
            $bars = [];
            foreach ($counts as $id => $n) {
                $name = $id === null || $id === '' ? null : ($names[$id]->name ?? null);
                $key = $name === null ? '' : mb_strtolower($name);
                $bars[$key] ??= ['label' => $name ?? $none, 'value' => 0, 'color' => $names[$id]->color ?? null, 'url' => in_array('empty', FilterFields::FIELDS[$field]['ops'], true) || $name !== null ? $narrow($field, $name) : null];
                $bars[$key]['value'] += (int) $n;
            }

            // equal counts in the order of their names, the same in every database
            return collect($bars)->sortBy([['value', 'desc'], ['label', 'asc']])->values()->all();
        };

        $bars = match ($by) {
            'status', 'statusCategory' => (function () use ($count, $by, $narrow) {
                $counts = $count('items.column_id');
                $columns = DB::table('board_columns')->whereIn('id', $counts->keys()->filter())->get(['id', 'board_id', 'name', 'position', 'is_done_column'])->keyBy('id');
                $first = DB::table('board_columns')->whereIn('board_id', $columns->pluck('board_id')->unique())->selectRaw('board_id, min(position) as position')->groupBy('board_id')->pluck('position', 'board_id');
                $category = fn ($c) => $c->is_done_column ? 'done' : ((int) $c->position === (int) $first[$c->board_id] ? 'todo' : 'in_progress');
                $colors = ['todo' => '#64748B', 'in_progress' => '#0E83DC', 'done' => '#4F9A2E'];
                if ($by === 'statusCategory') {
                    $bars = collect(FilterFields::CATEGORIES)->map(fn (array $c, string $key) => ['label' => $c['label'], 'value' => 0, 'color' => $colors[$key], 'url' => $narrow('statusCategory', $c['label'])])->all();
                    foreach ($counts as $id => $n) {
                        $bars[isset($columns[$id]) ? $category($columns[$id]) : 'todo']['value'] += (int) $n;
                    }

                    return array_values($bars);
                }
                $bars = [];
                foreach ($counts as $id => $n) {
                    if (! isset($columns[$id])) {
                        continue;
                    }
                    $key = mb_strtolower($columns[$id]->name);
                    $bars[$key] ??= ['label' => $columns[$id]->name, 'value' => 0, 'color' => $colors[$category($columns[$id])], 'url' => $narrow('status', $columns[$id]->name), 'order' => (int) $columns[$id]->position];
                    $bars[$key]['value'] += (int) $n;
                }

                return collect($bars)->sortBy('order')->map(fn (array $bar) => collect($bar)->except('order')->all())->values()->all();
            })(),
            'assignee' => $byName($counts = $count('items.assigned_to'), DB::table('users')->whereIn('id', $counts->keys()->filter())->get(['id', 'name'])->keyBy('id'), 'assignee', 'Unassigned'),
            'priority' => $byName($counts = $count('items.priority_id'), DB::table('item_priorities')->whereIn('id', $counts->keys()->filter())->get(['id', 'name', 'color'])->keyBy('id'), 'priority', 'No priority'),
            'type' => $byName($counts = $count('items.item_type_id'), DB::table('item_types')->whereIn('id', $counts->keys()->filter())->get(['id', 'name', 'color'])->keyBy('id'), 'type', 'No type'),
            'project' => (function () use ($count, $narrow) {
                $counts = $count('items.board_id');
                $projects = DB::table('projects')->whereIn('id', $this->projectIds)->get(['id', 'name', 'key', 'color'])->keyBy('id');
                $bars = [];
                foreach ($counts as $boardId => $n) {
                    $project = $projects[$this->boards->firstWhere('id', $boardId)?->project_id] ?? null;
                    if ($project) {
                        $bars[$project->id] ??= ['label' => $project->name, 'value' => 0, 'color' => $project->color, 'url' => $narrow('project', $project->key)];
                        $bars[$project->id]['value'] += (int) $n;
                    }
                }

                return collect($bars)->sortBy([['value', 'desc'], ['label', 'asc']])->values()->all();
            })(),
            default => (function () use ($base, $narrow) { // label
                $counts = $base()->join('item_label as il', 'il.item_id', '=', 'items.id')->join('labels as l', 'l.id', '=', 'il.label_id')
                    ->select(DB::raw('lower(l.name) as k'), DB::raw('min(l.name) as name'), DB::raw('min(l.color) as color'), DB::raw('count(*) as n'))
                    ->groupBy(DB::raw('lower(l.name)'))->orderByDesc('n')->orderBy('name')->limit(20)->get();

                return $counts->map(fn ($row) => ['label' => $row->name, 'value' => (int) $row->n, 'color' => $row->color, 'url' => $narrow('label', $row->name)])->all();
            })(),
        };

        // `semantic`: the colours mean something (to do / in progress / done) and are kept; otherwise one hue
        // by label an issue can count in several bars (or in none): the total is still the number of issues
        $total = $by === 'label' ? $filter->query->toBase()->getCountForPagination() : (int) array_sum(array_column($bars, 'value'));

        return ['kind' => 'bars', 'bars' => array_slice($bars, 0, 20), 'total' => $total, 'unit' => 'issues', 'chart' => $chart, 'semantic' => in_array($by, ['status', 'statusCategory'], true)];
    }

    /** @return Sprint|array{kind: string, message: string} */
    private function activeSprint(array $s): Sprint|array
    {
        $boardId = (int) ($s['board'] ?? 0);
        if ($boardId === 0 || ! $this->boards->contains('id', $boardId)) {
            return self::setup('Choose a board in the settings.');
        }

        return Sprint::query()->where('board_id', $boardId)->where('status', Sprint::STATUS_ACTIVE)->latest('id')->first()
            ?? self::setup('No sprint is running on this board.');
    }

    private function boardUrl(int $boardId): ?string
    {
        $board = DB::table('boards')->join('projects', 'projects.id', '=', 'boards.project_id')->where('boards.id', $boardId)->first(['boards.slug as board', 'projects.slug as project']);

        return $board ? route('boards.show', [$this->workspace->slug, $board->project, $board->board]) : null;
    }
}
