<?php

namespace Tests\Feature\Filters;

use App\Models\Board;
use App\Models\Item;
use App\Models\ItemPriority;
use App\Models\ItemType;
use App\Models\Label;
use App\Models\Project;
use App\Models\Release;
use App\Models\SavedFilter;
use App\Models\Sprint;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Admin\UserDeletion;
use App\Support\Dashboard\DashboardWidgets;
use App\Support\Filters\IssueFilter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Boards\InteractsWithBoards;
use Tests\TestCase;

/**
 * Filters (v1.56.0): what each field of the language finds in real rows, that nobody finds what they may not
 * open, and saved filters (private / shared).
 */
class FiltersTest extends TestCase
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
        $this->editor->update(['name' => 'Eddie Editor', 'email' => 'eddie@example.test']);
        $this->viewer->update(['name' => 'Vera Viewer']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<string> the titles a query finds for someone, in its order */
    private function titles(string $query, ?User $as = null): array
    {
        return IssueFilter::for($as ?? $this->editor, $this->workspace, $query)->query->pluck('title')->all();
    }

    private function found(string $query, ?User $as = null): array
    {
        $titles = $this->titles($query, $as);
        sort($titles);

        return $titles;
    }

    public function test_people_status_and_text(): void
    {
        $this->item(['title' => 'Login page', 'description' => 'The form is broken', 'assigned_to' => $this->editor->id]);
        $this->item(['title' => 'Checkout', 'assigned_to' => $this->viewer->id, 'column_id' => $this->column('in-progress')]);
        $this->item(['title' => 'Old bug', 'column_id' => $this->column('done'), 'created_by' => $this->viewer->id, 'reporter_id' => $this->viewer->id]);

        $this->assertSame(['Login page'], $this->found('assignee = me()'));
        $this->assertSame(['Checkout'], $this->found('assignee = "vera viewer"'));
        $this->assertSame(['Login page'], $this->found('assignee = EDDIE@example.test'));
        // "not mine" includes nobody's
        $this->assertSame(['Checkout', 'Old bug'], $this->found('assignee != me()'));
        $this->assertSame(['Old bug'], $this->found('assignee is empty'));
        $this->assertSame(['Checkout', 'Login page'], $this->found('assignee in (me(), "Vera Viewer")'));
        $this->assertSame(['Old bug'], $this->found('reporter = "Vera Viewer" and creator = "Vera Viewer"'));

        $this->assertSame(['Login page'], $this->found('statusCategory = "to do"'));
        $this->assertSame(['Checkout'], $this->found('statusCategory = "in progress"'));
        $this->assertSame(['Old bug'], $this->found('statusCategory = done'));
        $this->assertSame(['Checkout', 'Login page'], $this->found('statusCategory != done'));
        $this->assertSame(['Checkout'], $this->found('status = "in progress"'));
        $this->assertSame(['Checkout', 'Old bug'], $this->found('status in ("In Progress", done)'));
        $this->assertSame(['Login page', 'Old bug'], $this->found('status != "In Progress"'));

        $this->assertSame(['Login page'], $this->found('title ~ LOGIN'));
        $this->assertSame(['Login page'], $this->found('text ~ broken'));
        $this->assertSame(['Checkout', 'Old bug'], $this->found('description is empty'));
        $this->assertSame(['Checkout'], $this->found('title = checkout'));
        $this->assertSame(['Checkout', 'Old bug'], $this->found('text !~ "login"'));
        $this->assertSame([], $this->found('title ~ "100%"'));
        $this->assertSame(['Old bug'], $this->found('not (statusCategory != done) or (assignee is empty and title ~ nothing)'));
    }

    public function test_names_of_the_project_and_what_belongs_to_it(): void
    {
        $bug = ItemType::create(['project_id' => $this->project->id, 'name' => 'Bug', 'slug' => 'bug-x', 'icon' => 'bug', 'color' => '#DC2626']);
        $high = ItemPriority::create(['project_id' => $this->project->id, 'name' => 'Urgent', 'slug' => 'urgent', 'icon' => 'flame', 'color' => '#DC2626', 'order' => 0]);
        $low = ItemPriority::create(['project_id' => $this->project->id, 'name' => 'Someday', 'slug' => 'someday', 'icon' => 'arrow-down', 'color' => '#64748B', 'order' => 99]);
        $label = Label::create(['project_id' => $this->project->id, 'name' => 'Regression', 'color' => '#DC2626']);
        $release = Release::create(['project_id' => $this->project->id, 'name' => '1.56', 'status' => Release::STATUS_UNRELEASED, 'created_by' => $this->admin->id]);
        $sprint = Sprint::create(['board_id' => $this->board->id, 'name' => 'Sprint 9', 'status' => Sprint::STATUS_ACTIVE, 'created_by' => $this->admin->id]);
        $second = Board::factory()->create(['project_id' => $this->project->id, 'created_by' => $this->admin->id, 'name' => 'Marketing']);

        $a = $this->item(['title' => 'A', 'item_type_id' => $bug->id, 'priority_id' => $high->id, 'story_points' => 5, 'sprint_id' => $sprint->id, 'release_id' => $release->id]);
        $a->labels()->attach($label->id);
        $b = $this->item(['title' => 'B', 'priority_id' => $low->id, 'story_points' => 1, 'parent_id' => $a->id]);
        $c = Item::factory()->create(['board_id' => $second->id, 'created_by' => $this->editor->id, 'title' => 'C']);

        $this->assertSame(['A'], $this->found('type = bug'));
        $this->assertSame(['B', 'C'], $this->found('type != Bug'));
        $this->assertSame(['A'], $this->found('priority = urgent'));
        $this->assertSame(['C'], $this->found('priority is empty'));
        $this->assertSame(['A'], $this->found('label = regression'));
        $this->assertSame(['B', 'C'], $this->found('label != Regression'));
        $this->assertSame(['B', 'C'], $this->found('label is empty'));
        $this->assertSame(['A'], $this->found('label is not empty'));
        $this->assertSame(['A'], $this->found('sprint = openSprints()'));
        $this->assertSame(['A'], $this->found('sprint = "sprint 9"'));
        $this->assertSame(['B', 'C'], $this->found('sprint is empty'));
        $this->assertSame([], $this->found('sprint = futureSprints()'));
        $this->assertSame(['A'], $this->found('release = "1.56"'));
        $this->assertSame(['B'], $this->found("parent = {$a->key}"));
        $this->assertSame(['A', 'C'], $this->found('parent is empty'));
        $this->assertSame(['A', 'C'], $this->found('key in ('.strtolower($a->key).", {$c->key})"));
        $this->assertSame(['A'], $this->found('points > 1'));
        $this->assertSame(['B', 'C'], $this->found('points != 5'));
        $this->assertSame(['C'], $this->found('points is empty'));
        $this->assertSame(['C'], $this->found('board = marketing'));
        $this->assertSame(['A', 'B'], $this->found('board != Marketing'));
        $this->assertSame(['A', 'B', 'C'], $this->found('project = brai'));
        $this->assertSame(['A', 'B', 'C'], $this->found('project = "'.$this->project->name.'"'));

        // "priority DESC" puts the most important first; what has none comes last either way
        $this->assertSame(['A', 'B', 'C'], $this->titles('order by priority desc'));
        $this->assertSame(['B', 'A', 'C'], $this->titles('order by priority'));
        $this->assertSame(['A', 'B', 'C'], $this->titles('order by points desc, title'));
        $this->assertSame(['C', 'B', 'A'], $this->titles('order by key desc'));

        // a name nothing answers to matches nothing and says so
        $filter = IssueFilter::for($this->editor, $this->workspace, 'priority = nope or label = gone or assignee = "Nobody Here"');
        $this->assertSame(0, $filter->query->count());
        $this->assertCount(3, $filter->warnings);
        $this->assertStringContainsString('No priority called “nope”', $filter->warnings[0]);
    }

    public function test_not_includes_what_has_no_value_and_built_in_names_are_found(): void
    {
        // the built-in priorities and types belong to no project (project_id null) and exist for every project
        $high = ItemPriority::create(['project_id' => null, 'name' => 'High', 'slug' => 'high-builtin', 'icon' => 'arrow-up', 'color' => '#DC2626', 'order' => 2]);
        $bug = ItemType::create(['project_id' => null, 'name' => 'Bug', 'slug' => 'bug-builtin', 'icon' => 'bug', 'color' => '#DC2626']);
        $sprint = Sprint::create(['board_id' => $this->board->id, 'name' => 'Sprint 1', 'status' => Sprint::STATUS_ACTIVE, 'created_by' => $this->admin->id]);

        $this->item(['title' => 'Full', 'assigned_to' => $this->editor->id, 'priority_id' => $high->id, 'item_type_id' => $bug->id, 'story_points' => 5, 'sprint_id' => $sprint->id, 'due_date' => '2026-12-01', 'description' => '<p>Tom &amp; Jerry in <strong>bold</strong></p>']);
        $this->item(['title' => 'Bare']);

        $this->assertSame(['Full'], $this->found('priority = high and type = BUG'));
        $this->assertSame(['Bare'], $this->found('priority != High'));
        $filter = IssueFilter::for($this->editor, $this->workspace, 'priority = High');
        $this->assertSame([], $filter->warnings);

        // a condition and its NOT always add up to everything, also where the field is empty
        foreach (['assignee = me()', 'sprint = openSprints()', 'points > 3', 'due < today()', 'priority = High', 'text ~ jerry', 'resolved >= -7d', 'assignee = me() or priority = High', 'label = x'] as $condition) {
            $all = $this->found('');
            $both = array_merge($this->found($condition), $this->found("not ({$condition})"));
            sort($both);
            $this->assertSame($all, $both, $condition);
        }
        $this->assertSame(['Bare'], $this->found('not assignee = me()'));
        $this->assertSame(['Bare'], $this->found('not (points > 3 or sprint = openSprints())'));
        $this->assertSame(['Full'], $this->found('not (assignee is empty)'));

        // story points are whole numbers; the language takes 3.5 and large numbers without a database error
        $this->assertSame(['Full'], $this->found('points >= 3.5'));
        $this->assertSame(['Bare', 'Full'], $this->found('points < 99999999999 or points is empty'));
        $this->assertSame(['Full'], $this->found('points = 5.0'));

        // the description is searched as text, not as the editor's HTML
        $this->assertSame(['Full'], $this->found('description ~ "tom & jerry"'));
        $this->assertSame(['Full'], $this->found('text ~ bold'));
        $this->assertSame([], $this->found('description ~ strong'));
        $this->assertSame(['Bare'], $this->found('description !~ jerry'));
    }

    public function test_dates_are_the_readers_own_days(): void
    {
        $this->editor->update(['timezone' => 'Pacific/Auckland']); // 23 Dec 23:00 there when it is 10:00 UTC
        $this->item(['title' => 'Overdue', 'due_date' => '2026-12-20']);
        $this->item(['title' => 'Today', 'due_date' => '2026-12-23']);
        $this->item(['title' => 'Next week', 'due_date' => '2026-12-29']);
        $this->item(['title' => 'No date']);
        Item::where('title', 'Overdue')->update(['created_at' => '2026-12-01 08:00:00', 'completed_at' => '2026-12-22 12:30:00']);
        Item::where('title', 'Today')->update(['created_at' => '2026-12-23 09:30:00']);

        $this->assertSame(['Overdue'], $this->found('due < today()'));
        $this->assertSame(['Today'], $this->found('due = today()'));
        $this->assertSame(['Overdue', 'Today'], $this->found('due <= 2d'));
        $this->assertSame(['Next week', 'Overdue', 'Today'], $this->found('due <= 7d'));
        $this->assertSame(['No date'], $this->found('due is empty'));
        $this->assertSame(['Next week', 'No date', 'Overdue'], $this->found('due != 2026-12-23'));
        $this->assertSame(['Overdue', 'Today'], $this->found('due <= endOfWeek()')); // Sunday 27 Dec
        $this->assertSame(['Overdue', 'Today', 'Next week', 'No date'], $this->titles('order by due'));

        // 2026-12-01 08:00 UTC is still 1 Dec 21:00 in Auckland; 22 Dec 12:30 UTC is already the 23rd there
        $this->assertSame(['Overdue'], $this->found('created = 2026-12-01'));
        $this->assertSame(['Overdue'], $this->found('resolved = today()'));
        $this->assertSame(['Overdue'], $this->found('resolved is not empty'));
        $this->assertSame(['Next week', 'No date', 'Today'], $this->found('created >= -1h'));
        $this->assertSame(['Next week', 'No date', 'Overdue', 'Today'], $this->found('created >= startOfMonth()'));
        $this->assertSame([], $this->found('created > now()'));
    }

    public function test_nobody_finds_what_they_may_not_open(): void
    {
        $this->item(['title' => 'Ours']);
        // a project of this workspace the editor is not in, and one of another workspace
        $closed = Project::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->admin->id, 'key' => 'HIDE']);
        Item::factory()->create(['board_id' => Board::factory()->create(['project_id' => $closed->id, 'created_by' => $this->admin->id])->id, 'created_by' => $this->admin->id, 'title' => 'Hidden']);
        $elsewhere = Workspace::factory()->create(['owner_id' => $this->outsider->id]);
        $elsewhere->addUser($this->outsider, 'admin');
        $foreign = Project::factory()->create(['workspace_id' => $elsewhere->id, 'created_by' => $this->outsider->id, 'key' => 'ELSE']);
        Item::factory()->create(['board_id' => Board::factory()->create(['project_id' => $foreign->id, 'created_by' => $this->outsider->id])->id, 'created_by' => $this->outsider->id, 'title' => 'Foreign']);
        $trashed = $this->item(['title' => 'Trashed']);
        $trashed->delete();

        $this->assertSame(['Ours'], $this->found(''));
        $this->assertSame(['Ours'], $this->found('title ~ "" or parent is empty or not (label = x)'));
        // a project you cannot open does not exist for the language either
        $filter = IssueFilter::for($this->editor, $this->workspace, 'project = HIDE or project = ELSE');
        $this->assertSame([0, 2], [$filter->query->count(), count($filter->warnings)]);
        // the workspace admin opens every project of the workspace, still nothing from elsewhere
        $this->assertSame(['Hidden', 'Ours'], $this->found('', $this->admin));
        $this->assertSame([], $this->found('', $this->outsider));

        $this->actingAs($this->outsider)->get(route('filters.index', $this->workspace->slug))->assertForbidden();
        $this->post(route('logout'));
        $this->get(route('filters.index', $this->workspace->slug))->assertRedirect(route('login'));
    }

    public function test_the_filters_page_shows_results_errors_and_the_builder_view(): void
    {
        $item = $this->item(['title' => 'Login page', 'assigned_to' => $this->editor->id, 'due_date' => '2026-12-24']);
        $this->item(['title' => 'Someone else’s']);

        $this->actingAs($this->editor)->get(route('filters.index', $this->workspace->slug))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Filters/Index')
            // the default is "My open issues"
            ->where('result.total', 1)
            ->where('result.rows.0.key', $item->key)
            ->where('result.rows.0.status.category', 'todo')
            ->where('result.rows.0.url', route('boards.show', [$this->workspace->slug, $this->project->slug, $this->board->slug]).'#item-'.$item->id)
            ->where('result.simple.match', 'all')
            ->where('result.simple.clauses.0', ['field' => 'assignee', 'op' => '=', 'values' => ['me()']])
            ->where('error', null)
            ->has('starters', 8)->has('language.fields')->has('options.status'));

        $this->actingAs($this->editor)->get(route('filters.index', [$this->workspace->slug, 'q' => 'due <= 7d order by due', 'page' => 99]))->assertInertia(fn (Assert $page) => $page
            ->where('result.total', 1)->where('result.rows', [])->where('result.canonical', 'due <= 7d ORDER BY due'));
        $this->actingAs($this->editor)->get(route('filters.index', [$this->workspace->slug, 'q' => 'assignee = me() or (label = a and label = b)']))
            ->assertInertia(fn (Assert $page) => $page->where('result.simple', null)->where('error', null));
        $this->actingAs($this->editor)->get(route('filters.index', [$this->workspace->slug, 'q' => 'assignee is']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('error.position', 11)->where('result.rows', [])->where('query', 'assignee is'));
        $this->actingAs($this->editor)->get(route('filters.index', [$this->workspace->slug, 'starter' => 'all']))->assertInertia(fn (Assert $page) => $page->where('result.total', 2)->where('starter', 'all'));
        // arrays where text is expected are ignored
        $this->actingAs($this->editor)->get(route('filters.index', $this->workspace->slug).'?q[]=x&filter[]=y')->assertOk();
        // an empty query is a query (everything), not "no query"
        $this->actingAs($this->editor)->get(route('filters.index', $this->workspace->slug).'?q=')->assertInertia(fn (Assert $page) => $page
            ->where('query', '')->where('starter', null)->where('result.total', 2)->where('error', null));
        // a span that leaves the calendar is refused as a mistake, with its place
        $this->actingAs($this->editor)->get(route('filters.index', [$this->workspace->slug, 'q' => 'created > -3000y']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('error.position', 10)->where('error.message', '“-3000y” is too far away.'));
    }

    public function test_saved_filters_are_private_or_shared_and_answer_for_the_reader(): void
    {
        $this->item(['title' => 'Mine', 'assigned_to' => $this->editor->id]);
        $this->item(['title' => 'Vera’s', 'assigned_to' => $this->viewer->id]);
        $store = route('filters.store', $this->workspace->slug);

        $this->actingAs($this->editor)->post($store, ['name' => '', 'query' => 'x', 'visibility' => 'public'])->assertSessionHasErrors(['name', 'visibility']);
        $this->actingAs($this->editor)->post($store, ['name' => 'Broken', 'query' => 'assignee =', 'visibility' => 'private'])->assertSessionHasErrors('query');
        $this->actingAs($this->outsider)->post($store, ['name' => 'Nope', 'query' => '', 'visibility' => 'private'])->assertForbidden();
        $this->actingAs($this->editor)->post($store, ['name' => 'My work', 'query' => 'assignee = me()', 'visibility' => 'private'])->assertSessionHasNoErrors();
        $private = SavedFilter::sole();
        $this->actingAs($this->editor)->post($store, ['name' => 'Assigned to me', 'query' => 'assignee = me() order by updated', 'visibility' => 'workspace']);
        $shared = SavedFilter::latest('id')->first();

        // the owner sees both; someone else only the shared one, with their own results
        $this->actingAs($this->editor)->get(route('filters.index', [$this->workspace->slug, 'filter' => $private->uuid]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('saved', 2)->where('active.name', 'My work')->where('active.can.update', true)->where('result.rows.0.title', 'Mine'));
        $this->actingAs($this->viewer)->get(route('filters.index', [$this->workspace->slug, 'filter' => $shared->uuid]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('saved', 1)->where('active.mine', false)->where('active.can.update', false)->where('result.total', 1)->where('result.rows.0.title', 'Vera’s'));
        $this->actingAs($this->viewer)->get(route('filters.index', [$this->workspace->slug, 'filter' => $private->uuid]))->assertNotFound();
        $this->actingAs($this->viewer)->get(route('filters.index', [$this->workspace->slug, 'filter' => 'not-a-uuid']))->assertNotFound();
        // a filter of another workspace is none here, shared or not
        $elsewhere = Workspace::factory()->create(['owner_id' => $this->outsider->id]);
        $elsewhere->addUser($this->outsider, 'admin');
        $elsewhere->addUser($this->editor, 'admin');
        $foreign = SavedFilter::create(['workspace_id' => $elsewhere->id, 'user_id' => $this->outsider->id, 'name' => 'Foreign', 'query' => '', 'visibility' => 'workspace']);
        $this->actingAs($this->editor)->get(route('filters.index', [$this->workspace->slug, 'filter' => $foreign->uuid]))->assertNotFound();
        $this->actingAs($this->editor)->put(route('filters.update', [$this->workspace->slug, $foreign->uuid]), ['name' => 'x', 'query' => '', 'visibility' => 'workspace'])->assertNotFound();
        $this->assertNull(DashboardWidgets::filterQuery('saved:'.$foreign->uuid, $this->editor, $this->workspace));

        // changing: the owner, or a workspace admin for a shared one
        $update = fn (SavedFilter $filter) => route('filters.update', [$this->workspace->slug, $filter->uuid]);
        $this->actingAs($this->viewer)->put($update($shared), ['name' => 'Hijacked', 'query' => '', 'visibility' => 'workspace'])->assertForbidden();
        $this->actingAs($this->viewer)->put($update($private), ['name' => 'Hijacked', 'query' => '', 'visibility' => 'workspace'])->assertNotFound();
        $this->actingAs($this->admin)->put($update($private), ['name' => 'Hijacked', 'query' => '', 'visibility' => 'workspace'])->assertNotFound();
        $this->actingAs($this->admin)->put($update($shared), ['name' => 'Assigned to me (team)', 'query' => 'assignee = me()', 'visibility' => 'workspace'])->assertRedirect();
        $this->actingAs($this->editor)->put($update($private), ['name' => 'My work', 'query' => 'assignee = me() and', 'visibility' => 'private'])->assertSessionHasErrors('query');
        $this->assertSame(['Assigned to me (team)', 'assignee = me()'], [$shared->fresh()->name, $private->fresh()->query]);

        $this->actingAs($this->viewer)->delete(route('filters.destroy', [$this->workspace->slug, $shared->uuid]))->assertForbidden();
        $this->actingAs($this->editor)->delete(route('filters.destroy', [$this->workspace->slug, $shared->uuid]))->assertRedirect();
        $this->actingAs($this->editor)->delete(route('filters.destroy', [$this->workspace->slug, 'abc']))->assertNotFound();
        $this->assertSame([$private->id, $foreign->id], SavedFilter::orderBy('id')->pluck('id')->all());
    }

    public function test_a_shared_filter_outlives_its_owners_account(): void
    {
        $shared = SavedFilter::create(['workspace_id' => $this->workspace->id, 'user_id' => $this->editor->id, 'name' => 'Team', 'query' => 'assignee = me()', 'visibility' => 'workspace']);
        $private = SavedFilter::create(['workspace_id' => $this->workspace->id, 'user_id' => $this->editor->id, 'name' => 'Mine', 'query' => '', 'visibility' => 'private']);

        UserDeletion::delete($this->editor);

        // other people's dashboards may show the shared one: it goes to the workspace owner. The private one was the person's own.
        $this->assertSame($this->admin->id, $shared->fresh()->user_id);
        $this->assertNull($private->fresh());
    }
}
