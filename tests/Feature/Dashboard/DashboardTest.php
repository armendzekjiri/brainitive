<?php

namespace Tests\Feature\Dashboard;

use App\Models\Board;
use App\Models\Capture;
use App\Models\Contract;
use App\Models\Dashboard;
use App\Models\Item;
use App\Models\Project;
use App\Models\Release;
use App\Models\SavedFilter;
use App\Models\Sprint;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Dashboard\DashboardWidgets;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Boards\InteractsWithBoards;
use Tests\TestCase;

/**
 * The dashboard (v1.56.0): the starter layout, saving a layout (only what fits is kept), every widget's data
 * for the person who asks, and that nobody reads through a widget what they may not open.
 */
class DashboardTest extends TestCase
{
    use InteractsWithBoards;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-23 10:00:00');
        $this->setUpBoard();
        $this->admin = $this->workspace->owner;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Save a layout as someone and return what the server kept. */
    private function layout(User $user, array $widgets): array
    {
        return $this->actingAs($user)->putJson(route('dashboard.update', $this->workspace->slug), ['widgets' => $widgets])->assertOk()->json('widgets');
    }

    /** The payload of one widget type with these settings, for someone. */
    private function widget(User $user, string $type, array $settings = []): array
    {
        $kept = $this->layout($user, [['id' => 'w1', 'type' => $type, 'cols' => 6, 'settings' => $settings]]);

        return $this->actingAs($user)->getJson(route('dashboard.widgets.data', [$this->workspace->slug, $kept[0]['id']]))->assertOk()->json();
    }

    public function test_sign_in_leads_to_the_dashboard_of_the_last_workspace(): void
    {
        $this->actingAs($this->editor)->get(route('dashboard'))->assertRedirect(route('dashboard.show', $this->workspace->slug));
        // with several workspaces: the one of this session, else the one whose dashboard was arranged last, else the first by name
        $second = Workspace::factory()->create(['owner_id' => $this->editor->id, 'name' => 'AAA first by name']);
        $second->addUser($this->editor, 'admin');
        $this->actingAs($this->editor)->get(route('dashboard'))->assertRedirect(route('dashboard.show', $second->slug));
        $this->layout($this->editor, []);
        $this->flushSession();
        $this->actingAs($this->editor)->get(route('dashboard'))->assertRedirect(route('dashboard.show', $this->workspace->slug));
        $this->actingAs($this->editor)->withSession(['last_sidebar_workspace_slug' => $second->slug])->get(route('dashboard'))->assertRedirect(route('dashboard.show', $second->slug));
        // a workspace the person was removed from is no destination, whatever the session says
        $second->removeUser($this->editor);
        $this->actingAs($this->editor)->withSession(['last_sidebar_workspace_slug' => $second->slug])->get(route('dashboard'))->assertRedirect(route('dashboard.show', $this->workspace->slug));
        $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertRedirect(route('workspaces.index'));
        $this->post(route('logout'));
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_a_first_visit_shows_the_starter_layout_and_the_catalog(): void
    {
        $this->actingAs($this->editor)->get(route('dashboard.show', $this->workspace->slug))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboards/Show')
            ->where('widgets.0.type', 'assigned')
            ->where('widgets.0.settings.limit', 8)
            ->where('widgets.0.cols', 6)->where('widgets.0.height', 'auto')->where('widgets.2.cols', 8)->where('columns', ['min' => 3, 'max' => 12])
            ->has('widgets', 7)
            ->has('catalog', count(DashboardWidgets::TYPES))
            ->where('choices.projects.0.label', $this->project->name)
            ->has('choices.filters', 8)
            ->where('maxWidgets', 30));
        $this->assertSame(0, Dashboard::count());

        $this->actingAs($this->outsider)->get(route('dashboard.show', $this->workspace->slug))->assertForbidden();
        $this->actingAs($this->outsider)->putJson(route('dashboard.update', $this->workspace->slug), ['widgets' => []])->assertForbidden();
        $this->actingAs($this->outsider)->getJson(route('dashboard.widgets.data', [$this->workspace->slug, 'w1']))->assertForbidden();
    }

    public function test_a_saved_layout_keeps_only_what_fits(): void
    {
        $closed = Project::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->admin->id]);
        $private = SavedFilter::create(['workspace_id' => $this->workspace->id, 'user_id' => $this->admin->id, 'name' => 'Admin only', 'query' => '', 'visibility' => 'private']);
        $shared = SavedFilter::create(['workspace_id' => $this->workspace->id, 'user_id' => $this->admin->id, 'name' => 'Team', 'query' => 'assignee = me()', 'visibility' => 'workspace']);

        $kept = $this->layout($this->editor, [
            ['id' => 'a', 'type' => 'assigned', 'cols' => 99, 'height' => 'enormous', 'title' => '  My stuff  ', 'settings' => ['project' => $this->project->id, 'limit' => 999, 'evil' => 'x']],
            ['id' => 'a', 'type' => 'due_soon', 'cols' => 1, 'height' => 'lg', 'settings' => ['project' => $closed->id, 'days' => 0, 'who' => 'boss']],
            ['id' => '<script>', 'type' => 'filter_results', 'settings' => ['filter' => 'saved:'.$private->uuid]],
            ['id' => 'f', 'type' => 'filter_count', 'settings' => ['filter' => 'saved:'.$shared->uuid]],
            ['id' => 's', 'type' => 'filter_chart', 'settings' => ['filter' => 'starter:overdue', 'group' => 'nonsense']],
            ['id' => 'b', 'type' => 'sprint', 'settings' => ['board' => 999999]],
            ['id' => 'x', 'type' => 'does_not_exist'],
            'not a widget',
        ]);

        $this->assertCount(6, $kept);
        $this->assertSame(['a', 12, 'auto', 'My stuff', ['project' => $this->project->id, 'limit' => 25]], [$kept[0]['id'], $kept[0]['cols'], $kept[0]['height'], $kept[0]['title'], $kept[0]['settings']]);
        $this->assertSame([3, 'lg'], [$kept[1]['cols'], $kept[1]['height']]);
        // no width given: the one the widget starts with
        $this->assertSame(6, $kept[2]['cols']);
        // a second "a" gets its own id; a project the person cannot open is not kept
        $this->assertNotSame('a', $kept[1]['id']);
        $this->assertSame(['days' => 1, 'who' => 'me', 'project' => null, 'limit' => 8], $kept[1]['settings']);
        $this->assertMatchesRegularExpression('/^w[a-z0-9]{8}$/', $kept[2]['id']);
        $this->assertNull($kept[2]['settings']['filter']);
        $this->assertSame('saved:'.$shared->uuid, $kept[3]['settings']['filter']);
        $this->assertSame(['filter' => 'starter:overdue', 'group' => 'statusCategory', 'chart' => 'bars'], $kept[4]['settings']);
        $this->assertNull($kept[5]['settings']['board']);

        // it is this person's layout only, and it is what the page shows next time
        $this->assertSame([$this->editor->id], Dashboard::pluck('user_id')->all());
        $this->actingAs($this->editor)->get(route('dashboard.show', $this->workspace->slug))->assertInertia(fn (Assert $page) => $page->has('widgets', 6)->where('widgets.0.title', 'My stuff'));
        $this->actingAs($this->viewer)->get(route('dashboard.show', $this->workspace->slug))->assertInertia(fn (Assert $page) => $page->has('widgets', 7));
        $this->actingAs($this->viewer)->getJson(route('dashboard.widgets.data', [$this->workspace->slug, 'f']))->assertNotFound();

        $this->actingAs($this->editor)->putJson(route('dashboard.update', $this->workspace->slug), ['widgets' => 'nope'])->assertUnprocessable();
        $this->actingAs($this->editor)->putJson(route('dashboard.update', $this->workspace->slug), ['widgets' => array_fill(0, 31, ['type' => 'note'])])->assertUnprocessable();
        $this->assertSame([], $this->layout($this->editor, []));
        $this->actingAs($this->editor)->get(route('dashboard.show', $this->workspace->slug))->assertInertia(fn (Assert $page) => $page->has('widgets', 0));
    }

    public function test_every_widget_answers_with_a_known_kind(): void
    {
        $this->item(['assigned_to' => $this->editor->id, 'due_date' => '2026-12-20']);
        foreach (array_keys(DashboardWidgets::TYPES) as $type) {
            $payload = $this->widget($this->editor, $type);
            $this->assertContains($payload['kind'], ['list', 'stat', 'bars', 'lines', 'progress', 'note', 'links', 'setup'], "{$type}: ".json_encode($payload));
        }
    }

    public function test_issue_widgets_show_the_persons_own_work(): void
    {
        $mine = $this->item(['title' => 'Mine, overdue', 'assigned_to' => $this->editor->id, 'due_date' => '2026-12-20']);
        $this->item(['title' => 'Mine, later', 'assigned_to' => $this->editor->id, 'due_date' => '2027-03-01']);
        $this->item(['title' => 'Mine, done', 'assigned_to' => $this->editor->id, 'column_id' => $this->column('done'), 'due_date' => '2026-12-21']);
        $this->item(['title' => 'Vera’s, soon', 'assigned_to' => $this->viewer->id, 'due_date' => '2026-12-24', 'column_id' => $this->column('in-progress')]);

        $assigned = $this->widget($this->editor, 'assigned');
        $this->assertSame(['list', 2, ['Mine, overdue', 'Mine, later']], [$assigned['kind'], $assigned['total'], array_column($assigned['items'], 'title')]);
        $this->assertSame([$mine->key, 'danger', '2026-12-20'], [$assigned['items'][0]['key'], $assigned['items'][0]['tone'], $assigned['items'][0]['date']]);
        $this->assertStringContainsString('/filters?q=', $assigned['more']['url']);

        $this->assertSame(['Mine, overdue'], array_column($this->widget($this->editor, 'due_soon')['items'], 'title'));
        $this->assertSame(['Mine, overdue', 'Vera’s, soon'], array_column($this->widget($this->editor, 'due_soon', ['who' => 'all'])['items'], 'title'));
        $this->assertSame(['Vera’s, soon'], array_column($this->widget($this->viewer, 'assigned')['items'], 'title'));

        $status = $this->widget($this->editor, 'status_chart');
        $this->assertSame(['bars', 4, [2, 1, 1], 'doughnut', true], [$status['kind'], $status['total'], array_column($status['bars'], 'value'), $status['chart'], $status['semantic']]);
        $this->assertSame(['To do', 'In progress', 'Done'], array_column($status['bars'], 'label'));
        $this->assertStringContainsString(urlencode('statusCategory = "To do"'), str_replace('%20', '+', $status['bars'][0]['url']));

        $workload = $this->widget($this->editor, 'workload');
        $this->assertSame(3, $workload['total']);
        $this->assertEqualsCanonicalizing([[$this->editor->name, 2], [$this->viewer->name, 1]], array_map(fn ($bar) => [$bar['label'], $bar['value']], $workload['bars']));

        $projects = $this->widget($this->editor, 'projects');
        $this->assertSame([$this->project->name, '3 open issues'], [$projects['items'][0]['title'], $projects['items'][0]['meta']]);

        $lines = $this->widget($this->editor, 'created_resolved', ['days' => '14']);
        $this->assertSame(['lines', 14, 4], [$lines['kind'], count($lines['labels']), end($lines['series'][0]['values'])]);

        $recent = $this->widget($this->editor, 'recent', ['limit' => 3]);
        $this->assertCount(3, $recent['items']);
    }

    public function test_filter_widgets_use_a_saved_filter_with_the_readers_own_access(): void
    {
        $this->item(['title' => 'Bug', 'assigned_to' => $this->editor->id]);
        $closed = Project::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->admin->id]);
        Item::factory()->create(['board_id' => Board::factory()->create(['project_id' => $closed->id, 'created_by' => $this->admin->id])->id, 'created_by' => $this->admin->id, 'title' => 'Hidden from the editor']);
        $all = SavedFilter::create(['workspace_id' => $this->workspace->id, 'user_id' => $this->admin->id, 'name' => 'Everything', 'query' => 'ORDER BY created', 'visibility' => 'workspace']);

        $this->assertSame(['setup', 'Choose a filter in the settings.'], array_values($this->widget($this->editor, 'filter_results')));
        $this->assertSame(['stat', 1], array_slice(array_values($this->widget($this->editor, 'filter_count', ['filter' => 'saved:'.$all->uuid])), 0, 2));
        $this->assertSame(2, $this->widget($this->admin, 'filter_count', ['filter' => 'saved:'.$all->uuid])['value']);
        $results = $this->widget($this->editor, 'filter_results', ['filter' => 'saved:'.$all->uuid]);
        $this->assertSame([['Bug'], route('filters.index', [$this->workspace->slug, 'filter' => $all->uuid])], [array_column($results['items'], 'title'), $results['more']['url']]);
        $this->assertSame(1, $this->widget($this->editor, 'filter_chart', ['filter' => 'saved:'.$all->uuid, 'group' => 'assignee'])['total']);
        $this->assertSame(1, $this->widget($this->editor, 'filter_chart', ['filter' => 'starter:all', 'group' => 'project'])['total']);

        // the filter is deleted, or made private again: the widget asks for another
        $this->layout($this->editor, [['id' => 'w1', 'type' => 'filter_count', 'cols' => 4, 'settings' => ['filter' => 'saved:'.$all->uuid]]]);
        $all->update(['visibility' => 'private']);
        $this->assertSame('setup', $this->actingAs($this->editor)->getJson(route('dashboard.widgets.data', [$this->workspace->slug, 'w1']))->json('kind'));
        // a stored filter that can no longer be read says so instead of failing
        $all->update(['visibility' => 'workspace']);
        DB::table('saved_filters')->where('id', $all->id)->update(['query' => 'assignee =']);
        $this->layout($this->editor, [['id' => 'w1', 'type' => 'filter_count', 'cols' => 4, 'settings' => ['filter' => 'saved:'.$all->uuid]]]);
        $this->assertSame('error', $this->actingAs($this->editor)->getJson(route('dashboard.widgets.data', [$this->workspace->slug, 'w1']))->json('kind'));
    }

    public function test_contract_widgets_show_what_the_person_may_see(): void
    {
        $mine = fn (array $attributes) => Contract::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->editor->id, 'collection_id' => null, ...$attributes]);
        $mine(['name' => 'Hetzner server', 'provider' => 'Hetzner', 'amount' => 30, 'currency' => 'EUR', 'cycle_months' => 1, 'end_date' => '2026-12-28', 'auto_renews' => true]);
        $mine(['name' => 'Domain', 'amount' => 24, 'currency' => 'EUR', 'cycle_months' => 12, 'end_date' => '2027-11-01', 'auto_renews' => true]);
        $mine(['name' => 'US tool', 'amount' => 10, 'currency' => 'USD', 'cycle_months' => 1, 'end_date' => null]);
        // a warranty: something to act on when it ends, never a running cost
        $mine(['kind' => Contract::WARRANTY, 'name' => 'Dishwasher', 'provider' => 'Bosch', 'amount' => 499, 'currency' => 'EUR', 'end_date' => '2027-01-05']);

        $upcoming = $this->widget($this->editor, 'contracts_upcoming');
        $this->assertSame(['list', 2, ['Hetzner server', 'Dishwasher'], 'Hetzner', '2026-12-28', 'danger'], [$upcoming['kind'], $upcoming['total'], array_column($upcoming['items'], 'title'), $upcoming['items'][0]['subtitle'], $upcoming['items'][0]['date'], $upcoming['items'][0]['tone']]);
        $this->assertSame([['Renews', 'Warranty ends'], '2027-01-05'], [array_column($upcoming['items'], 'meta'), $upcoming['items'][1]['date']]);
        $this->assertCount(3, $this->widget($this->editor, 'contracts_upcoming', ['days' => 365])['items']);

        $cost = $this->widget($this->editor, 'contracts_cost');
        $this->assertSame(['€32.00 per month', '€384.00 per year', '2 contracts'], [$cost['items'][0]['title'], $cost['items'][0]['subtitle'], $cost['items'][0]['meta']]);
        $this->assertSame('$10.00 per month', $cost['items'][1]['title']);

        // personal contracts are their creator's alone, also on someone else's dashboard
        $this->assertSame([], $this->widget($this->admin, 'contracts_upcoming', ['days' => 365])['items']);
        $this->assertSame([], $this->widget($this->viewer, 'contracts_cost')['items']);
    }

    public function test_sprints_releases_inboxes_links_and_notes(): void
    {
        $sprint = Sprint::create(['board_id' => $this->board->id, 'name' => 'Sprint 9', 'status' => Sprint::STATUS_ACTIVE, 'start_date' => '2026-12-21', 'end_date' => '2026-12-28', 'created_by' => $this->admin->id]);
        $this->item(['sprint_id' => $sprint->id, 'column_id' => $this->column('done'), 'completed_at' => '2026-12-22 09:00:00']);
        $this->item(['sprint_id' => $sprint->id]);
        Release::create(['project_id' => $this->project->id, 'name' => '1.56', 'status' => Release::STATUS_UNRELEASED, 'release_date' => '2026-12-20', 'created_by' => $this->admin->id]);
        Capture::factory()->create(['user_id' => $this->editor->id, 'text' => "Call the bank\nabout the loan"]);
        Capture::factory()->archived()->create(['user_id' => $this->editor->id]);
        Capture::factory()->create(['user_id' => $this->viewer->id, 'text' => 'Not the editor’s']);
        DB::table('time_entries')->insert(['workspace_id' => $this->workspace->id, 'project_id' => $this->project->id, 'user_id' => $this->editor->id, 'spent_on' => '2026-12-22', 'minutes' => 90, 'billable' => false, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame('setup', $this->widget($this->editor, 'sprint')['kind']);
        $progress = $this->widget($this->editor, 'sprint', ['board' => $this->board->id]);
        $this->assertSame(['progress', 1, 2, 'issues', 'Sprint 9', '5 days left'], [$progress['kind'], $progress['done'], $progress['total'], $progress['unit'], $progress['label'], $progress['sub']]);
        // days are counted on the reader's calendar: in Auckland it is already the 23rd at 23:00, in Los Angeles 02:00
        foreach (['Pacific/Auckland' => '5 days left', 'America/Los_Angeles' => '5 days left', 'Pacific/Kiritimati' => '4 days left'] as $zone => $text) {
            $this->editor->update(['timezone' => $zone]);
            $this->assertSame($text, $this->widget($this->editor, 'sprint', ['board' => $this->board->id])['sub'], $zone);
        }
        $this->editor->update(['timezone' => 'UTC']);
        $burndown = $this->widget($this->editor, 'burndown', ['board' => $this->board->id]);
        $this->assertSame(['lines', 8, ['Ideal', 'Remaining']], [$burndown['kind'], count($burndown['labels']), array_column($burndown['series'], 'name')]);

        $release = $this->widget($this->editor, 'releases')['items'][0];
        $this->assertSame(['1.56', '2026-12-20', 'danger'], [$release['title'], $release['date'], $release['tone']]);

        $captures = $this->widget($this->editor, 'captures');
        $this->assertSame([1, ['Call the bank']], [$captures['total'], array_column($captures['items'], 'title')]);

        $time = $this->widget($this->editor, 'time_week');
        $this->assertSame(['bars', 1.5, 'columns', [0, 1.5, 0, 0, 0, 0, 0]], [$time['kind'], $time['total'], $time['chart'], array_column($time['bars'], 'value')]);

        $links = $this->widget($this->editor, 'links', ['links' => "Wiki | https://example.com/wiki\njavascript:alert(1)\nBad | data:text/html,x\n/workspaces\n//evil.example"]);
        $this->assertSame([['label' => 'Wiki', 'url' => 'https://example.com/wiki'], ['label' => '/workspaces', 'url' => '/workspaces']], $links['links']);
        $this->assertSame('setup', $this->widget($this->editor, 'links')['kind']);
        $this->assertSame(['kind' => 'note', 'text' => 'Buy <b>milk</b>'], $this->widget($this->editor, 'note', ['text' => '  Buy <b>milk</b> ']));
    }
}
