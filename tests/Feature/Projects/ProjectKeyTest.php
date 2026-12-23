<?php

namespace Tests\Feature\Projects;

use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A project created without a key takes one from its name (v1.55.1): unique inside its workspace, also when
 * two names start with the same letters. Before, the second one failed on the unique index.
 */
class ProjectKeyTest extends TestCase
{
    use RefreshDatabase;

    public function test_projects_whose_names_start_alike_get_different_keys(): void
    {
        $owner = User::factory()->create();
        $workspace = Workspace::factory()->create(['owner_id' => $owner->id]);
        $make = fn (string $name, ?Workspace $in = null) => Project::factory()->create(['workspace_id' => ($in ?? $workspace)->id, 'created_by' => $owner->id, 'name' => $name])->key;

        $this->assertSame('WEBS', $make('Website'));
        $this->assertSame('WEBSA', $make('Webshop'));
        $this->assertSame('WEBSB', $make('Web services'));
        // a trashed project keeps its key (the unique index counts it)
        Project::where('key', 'WEBSA')->firstOrFail()->delete();
        $this->assertSame('WEBSC', $make('Websocket gateway'));
        // other workspaces are another matter; a name without letters still gets a key
        $this->assertSame('WEBS', $make('Website', Workspace::factory()->create(['owner_id' => $owner->id])));
        $this->assertSame('PROJ', $make('2026'));
        $this->assertSame('PROJA', $make('2027'));
        // a key that was given is kept as it is
        $this->assertSame('SHOP', Project::factory()->create(['workspace_id' => $workspace->id, 'created_by' => $owner->id, 'name' => 'Website shop', 'key' => 'SHOP'])->key);
    }

    public function test_many_generated_projects_in_one_workspace_never_collide(): void
    {
        $owner = User::factory()->create();
        $workspace = Workspace::factory()->create(['owner_id' => $owner->id]);

        foreach (range(1, 40) as $i) {
            Project::factory()->create(['workspace_id' => $workspace->id, 'created_by' => $owner->id, 'name' => 'Quos project '.$i]);
        }

        $this->assertSame(40, Project::where('workspace_id', $workspace->id)->distinct()->count('key'));
    }
}
