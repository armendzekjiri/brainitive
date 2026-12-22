<?php

namespace Tests\Feature\TaskLists;

use App\Models\Project;
use App\Models\TaskList;
use App\Models\TaskListItem;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** The project's lists overview (`task-lists.index`): the address above a list used to be an error page. */
class TaskListIndexTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private Project $project;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->owner = User::factory()->create();
        $this->workspace = Workspace::factory()->create(['owner_id' => $this->owner->id]);
        $this->workspace->addUser($this->owner, 'admin');
        $this->project = Project::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->owner->id]);
    }

    private function member(string $role): User
    {
        $user = User::factory()->create();
        $this->workspace->addUser($user, 'member');
        $this->project->users()->attach($user->id, ['role' => $role]);

        return $user;
    }

    private function url(): string
    {
        return route('task-lists.index', [$this->workspace->slug, $this->project->slug]);
    }

    public function test_lists_come_with_their_progress_and_overdue_count(): void
    {
        $list = TaskList::factory()->create(['project_id' => $this->project->id, 'created_by' => $this->owner->id, 'name' => 'Launch', 'position' => 0]);
        TaskList::factory()->create(['project_id' => $this->project->id, 'created_by' => $this->owner->id, 'name' => 'Empty', 'position' => 1]);
        $item = fn (array $attributes) => TaskListItem::factory()->create($attributes + ['task_list_id' => $list->id, 'created_by' => $this->owner->id]);
        $item(['status' => 'done', 'due_date' => now()->subDays(3)->toDateString()]); // done: late does not count
        $item(['status' => 'todo', 'due_date' => now()->subDay()->toDateString()]);
        $item(['status' => 'todo', 'due_date' => now()->addDays(2)->toDateString()]);
        $item(['status' => 'todo']);

        $this->actingAs($this->member('viewer'))->get($this->url())
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Lists/Index')
                ->where('canCreate', false)
                ->has('lists', 2)
                ->where('lists.0.name', 'Launch')
                ->where('lists.0.items_count', 4)
                ->where('lists.0.done_count', 1)
                ->where('lists.0.overdue_count', 1)
                ->where('lists.1.name', 'Empty')
                ->where('lists.1.items_count', 0));
    }

    public function test_only_lists_of_this_project_show_and_editors_may_create(): void
    {
        $other = Project::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->owner->id]);
        TaskList::factory()->create(['project_id' => $other->id, 'created_by' => $this->owner->id, 'name' => 'Elsewhere']);
        TaskList::factory()->create(['project_id' => $this->project->id, 'created_by' => $this->owner->id, 'name' => 'Here']);

        $this->actingAs($this->member('editor'))->get($this->url())
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canCreate', true)
                ->has('lists', 1)
                ->where('lists.0.name', 'Here'));
    }

    public function test_people_without_access_to_the_project_do_not_see_its_lists(): void
    {
        TaskList::factory()->create(['project_id' => $this->project->id, 'created_by' => $this->owner->id]);

        // a workspace member who is not in the project, and somebody from outside the workspace
        $colleague = User::factory()->create();
        $this->workspace->addUser($colleague, 'member');
        $this->assertContains($this->actingAs($colleague)->get($this->url())->status(), [403, 404]);
        $this->assertContains($this->actingAs(User::factory()->create())->get($this->url())->status(), [403, 404]);
    }
}
