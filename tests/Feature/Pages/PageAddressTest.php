<?php

namespace Tests\Feature\Pages;

use App\Models\Page;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Pages are addressed by their uuid. The workspace home used to link to /pages/{id}; on PostgreSQL
 * that was a 500 ("invalid input syntax for type uuid"), found on 2026-12-22.
 */
class PageAddressTest extends TestCase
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

    public function test_the_workspace_home_lists_pages_with_the_uuid_their_address_needs(): void
    {
        $page = Page::factory()->published()->create(['project_id' => $this->project->id, 'created_by' => $this->owner->id, 'name' => 'Handbook']);

        $this->actingAs($this->owner)->get(route('workspaces.show', $this->workspace->slug))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $inertia) => $inertia
                ->where('documents.0.name', 'Handbook')
                ->where('documents.0.uuid', $page->uuid));

        $this->actingAs($this->owner)
            ->get(route('pages.show', [$this->workspace->slug, $this->project->slug, $page->uuid]))
            ->assertOk();
    }

    public function test_an_address_with_a_number_or_other_text_is_not_found_instead_of_an_error(): void
    {
        $page = Page::factory()->published()->create(['project_id' => $this->project->id, 'created_by' => $this->owner->id]);

        foreach ([(string) $page->id, 'handbook', '339c52b3-4905'] as $notAUuid) {
            $this->actingAs($this->owner)
                ->get("/workspaces/{$this->workspace->slug}/projects/{$this->project->slug}/pages/{$notAUuid}")
                ->assertNotFound();
        }
    }
}
