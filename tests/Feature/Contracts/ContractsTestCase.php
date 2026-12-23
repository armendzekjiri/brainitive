<?php

namespace Tests\Feature\Contracts;

use App\Models\Contract;
use App\Models\ContractCollection;
use App\Models\Document;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * People of the contracts tests (v1.56.0): the workspace owner (admin), an editor, another editor, a viewer and
 * someone from another workspace. "Now" is fixed: Wednesday 23 Dec 2026, 12:00 UTC, unless a test moves it.
 */
abstract class ContractsTestCase extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;

    protected User $owner;

    protected User $editor;

    protected User $colleague;

    protected User $viewer;

    protected User $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(Document::DISK);
        Carbon::setTestNow('2026-12-23 12:00:00');

        $this->owner = User::factory()->create(['name' => 'Olga Owner']);
        $this->workspace = Workspace::factory()->create(['owner_id' => $this->owner->id]);
        $this->workspace->addUser($this->owner, 'admin');
        $this->editor = $this->member('Eddie Editor', 'editor');
        $this->colleague = $this->member('Cora Colleague', 'editor');
        $this->viewer = $this->member('Vera Viewer', 'viewer');

        $this->outsider = User::factory()->create(['name' => 'Otto Other']);
        Workspace::factory()->create(['owner_id' => $this->outsider->id])->addUser($this->outsider, 'admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function member(string $name, string $role): User
    {
        $user = User::factory()->create(['name' => $name]);
        $this->workspace->addUser($user, $role);

        return $user;
    }

    protected function collection(User $creator, string $visibility = 'private', string $name = 'IT & subscriptions'): ContractCollection
    {
        return ContractCollection::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $creator->id, 'name' => $name, 'visibility' => $visibility]);
    }

    protected function contract(User $creator, ?ContractCollection $collection = null, array $attributes = []): Contract
    {
        return Contract::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $creator->id, 'collection_id' => $collection?->id, ...$attributes]);
    }

    protected function warranty(User $creator, ?ContractCollection $collection = null, array $attributes = []): Contract
    {
        return $this->contract($creator, $collection, ['kind' => Contract::WARRANTY, ...$attributes]);
    }

    /** Add a contract through the page's form; `collection` is the uuid of where it goes (null = personal). */
    protected function add(User $user, array $fields = [], ?ContractCollection $collection = null)
    {
        return $this->actingAs($user)->from(route('contracts.index', $this->workspace->slug))
            ->post(route('contracts.store', $this->workspace->slug), ['kind' => 'contract', 'name' => 'Hetzner server', 'collection' => $collection?->uuid, ...$fields]);
    }

    protected function change(User $user, Contract $contract, array $fields)
    {
        return $this->actingAs($user)->from(route('contracts.index', $this->workspace->slug))
            ->put(route('contracts.update', [$this->workspace->slug, $contract->uuid]), $fields);
    }

    /** The props of the contracts page as the user gets it. */
    protected function page(User $user, array $query = []): array
    {
        return $this->actingAs($user)->get(route('contracts.index', [$this->workspace->slug, ...$query]))->assertOk()->viewData('page')['props'];
    }
}
