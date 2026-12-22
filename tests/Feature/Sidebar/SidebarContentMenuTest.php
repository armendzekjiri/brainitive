<?php

namespace Tests\Feature\Sidebar;

use App\Models\Board;
use App\Models\Helpdesk;
use App\Models\LeadForm;
use App\Models\Plan;
use App\Models\Project;
use App\Models\TaskList;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The sidebar row menu of boards, lists, plans, helpdesks and lead forms (GitHub #155): the two
 * flags of the sidebar payload decide what the menu offers, so they must say what the five
 * policies say — for every role. Plus the menu's own requests: rename and delete as JSON.
 */
class SidebarContentMenuTest extends TestCase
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

    private function projectMember(string $role): User
    {
        $user = User::factory()->create();
        $this->workspace->addUser($user, 'member');
        $this->project->users()->attach($user->id, ['role' => $role]);

        return $user;
    }

    /** @return array{0: bool|null, 1: bool|null} can_edit_content, can_delete_content */
    private function flags(User $user): array
    {
        $response = $this->actingAs($user)
            ->get(route('projects.show', [$this->workspace->slug, $this->project->slug]))
            ->assertOk();
        $props = json_decode(json_encode($response->viewData('page')['props']), true);
        $project = collect($props['currentWorkspace']['projects'])->firstWhere('id', $this->project->id);

        return [$project['can_edit_content'] ?? null, $project['can_delete_content'] ?? null];
    }

    public function test_the_two_flags_match_all_five_policies_for_every_role(): void
    {
        $workspaceAdmin = User::factory()->create();
        $this->workspace->addUser($workspaceAdmin, 'admin');

        $people = [
            'workspace owner' => $this->owner,
            'workspace admin' => $workspaceAdmin,
            'project admin' => $this->projectMember('admin'),
            'project editor' => $this->projectMember('editor'),
            'project viewer' => $this->projectMember('viewer'),
        ];
        // unsaved models are enough: every policy only looks at the project
        $content = array_map(
            fn (string $class) => (new $class)->setRelation('project', $this->project->fresh()),
            [Board::class, TaskList::class, Plan::class, Helpdesk::class, LeadForm::class],
        );

        foreach ($people as $who => $user) {
            [$canEdit, $canDelete] = $this->flags($user);
            foreach ($content as $model) {
                $kind = class_basename($model);
                $this->assertSame($user->fresh()->can('update', $model), $canEdit, "{$who}: update {$kind}");
                $this->assertSame($user->fresh()->can('delete', $model), $canDelete, "{$who}: delete {$kind}");
            }
        }

        // and the shape of the answer: editors rename, only admins delete
        $this->assertSame([true, false], $this->flags($people['project editor']));
        $this->assertSame([false, false], $this->flags($people['project viewer']));
        $this->assertSame([true, true], $this->flags($people['project admin']));
    }

    public function test_the_menu_renames_and_deletes_a_board_and_a_list_with_json_requests(): void
    {
        $board = Board::factory()->create(['project_id' => $this->project->id, 'name' => 'Old board', 'slug' => 'old-board']);
        $list = TaskList::factory()->create(['project_id' => $this->project->id, 'created_by' => $this->owner->id, 'name' => 'Old list', 'slug' => 'old-list']);
        $editor = $this->projectMember('editor');
        $json = ['Accept' => 'application/json'];

        // an editor renames; a list's address follows its name, a board keeps its own
        $this->actingAs($editor)->put(route('boards.update', [$this->workspace->slug, $this->project->slug, $board->slug]), ['name' => 'Sprint board'], $json)->assertRedirect();
        $this->actingAs($editor)->put(route('task-lists.update', [$this->workspace->slug, $this->project->slug, $list->slug]), ['name' => 'Launch list'], $json)->assertRedirect();
        $this->assertSame(['Sprint board', 'old-board'], [$board->fresh()->name, $board->fresh()->slug]);
        $this->assertSame(['Launch list', 'launch-list'], [$list->fresh()->name, $list->fresh()->slug]);

        // an empty name is a validation answer the dialog can show
        $this->actingAs($editor)->put(route('boards.update', [$this->workspace->slug, $this->project->slug, $board->slug]), ['name' => ''], $json)
            ->assertStatus(422)->assertJsonValidationErrors('name');

        // an editor may not delete; an admin may
        $this->actingAs($editor)->delete(route('boards.destroy', [$this->workspace->slug, $this->project->slug, $board->slug]), [], $json)->assertForbidden();
        $this->actingAs($this->owner)->delete(route('task-lists.destroy', [$this->workspace->slug, $this->project->slug, 'launch-list']), [], $json)->assertRedirect();
        $this->assertNull(TaskList::find($list->id));
        $this->assertNotNull(Board::find($board->id));
    }
}
