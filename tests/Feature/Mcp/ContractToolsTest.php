<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\BrainitiveServer;
use App\Mcp\Tools\CreateContractCollectionTool;
use App\Mcp\Tools\CreateContractTool;
use App\Mcp\Tools\GetContractTool;
use App\Mcp\Tools\ListContractsTool;
use App\Mcp\Tools\SetContractRemindersTool;
use App\Mcp\Tools\UpdateContractTool;
use App\Models\Contract;
use App\Models\ContractCollection;
use App\Models\Document;
use App\Models\User;
use Illuminate\Testing\Fluent\AssertableJson;
use Tests\Feature\Contracts\ContractsTestCase;
use Tests\Feature\Mcp\Concerns\ChecksOutputSchema;

/**
 * The MCP tools for contracts and warranties (v1.56.2): an AI client reads, adds and changes what the signed-in
 * user could on the Contracts page, with the same derived values. Deleting stays in the app. Today is 23 Dec 2026.
 */
class ContractToolsTest extends ContractsTestCase
{
    use ChecksOutputSchema;

    private const MISSING = 'No contract or warranty with that uuid in this workspace. Call list_contracts to see them and their uuids.';

    private function args(array $extra = []): array
    {
        return ['workspace' => $this->workspace->slug] + $extra;
    }

    /** @return list<string> the names list_contracts answers, in its order */
    private function names(User $user, array $extra = []): array
    {
        $names = [];
        BrainitiveServer::actingAs($user)->tool(ListContractsTool::class, $this->args($extra))->assertOk()
            ->assertStructuredContent(function (AssertableJson $json) use (&$names) {
                $names = array_column($json->toArray()['contracts'], 'name');

                return $json->etc();
            });

        return $names;
    }

    public function test_list_shows_what_the_user_may_open_most_urgent_first(): void
    {
        $shared = $this->collection($this->owner, 'workspace', 'IT');
        $private = $this->collection($this->owner, 'private', 'Board');
        $this->contract($this->owner, $shared, ['name' => 'Hetzner', 'provider' => 'Hetzner Online', 'amount' => 30, 'cycle_months' => 1, 'end_date' => '2027-02-14', 'auto_renews' => true, 'notice_days' => 30]);
        $this->contract($this->owner, $shared, ['name' => 'Domain', 'amount' => 12, 'cycle_months' => 12, 'end_date' => '2027-01-10']);
        $this->warranty($this->owner, $shared, ['name' => 'Dishwasher', 'end_date' => '2028-03-14']);
        $this->contract($this->owner, $private, ['name' => 'Lawyer']);
        $this->contract($this->owner, null, ['name' => 'Owner personal']);
        $this->contract($this->editor, null, ['name' => 'Spotify', 'amount' => 9.99, 'currency' => 'USD', 'cycle_months' => 1]);

        // by the next day that matters: Domain ends 10 Jan, Hetzner must be cancelled by 15 Jan, then the warranty, then no end
        $this->assertSame(['Domain', 'Hetzner', 'Dishwasher', 'Spotify'], $this->names($this->editor));
        $this->assertSame(['Domain', 'Hetzner', 'Dishwasher'], $this->names($this->viewer));
        $this->assertSame(['Spotify'], $this->names($this->editor, ['in' => 'personal']));
        $this->assertSame(['Domain', 'Hetzner', 'Dishwasher'], $this->names($this->editor, ['in' => 'it']));
        $this->assertSame(['Dishwasher'], $this->names($this->editor, ['kind' => 'warranty']));
        $this->assertSame(['Hetzner'], $this->names($this->editor, ['q' => 'online']));
        // what has to be decided in the next 30 days: both end or need notice by mid January
        $this->assertSame(['Domain', 'Hetzner'], $this->names($this->editor, ['attention_within_days' => 30]));
        $this->assertSame(['Domain'], $this->names($this->editor, ['attention_within_days' => 20]));
        $this->assertSame(['Domain'], $this->names($this->editor, ['limit' => 1]));

        BrainitiveServer::actingAs($this->editor)->tool(ListContractsTool::class, $this->args())
            ->assertStructuredContent(fn (AssertableJson $j) => $j
                ->where('today', '2026-12-23')->where('count', 4)->where('matching', 4)
                ->where('running_contracts', 3)->where('running_warranties', 1)->where('personal_entries', 1)
                ->where('cost.0.currency', 'EUR')->where('cost.0.monthly', 31)->where('cost.0.contracts', 2)
                ->where('cost.1.currency', 'USD')->where('cost.1.monthly', 9.99)
                ->has('collections', 1)->where('collections.0.name', 'IT')->where('collections.0.access', 'editor')->where('collections.0.entries', 3)
                ->where('contracts.1.summary', '“Hetzner” renews on 14 Feb 2027. Cancel by 15 Jan 2027.')
                ->where('contracts.1.act_by', '2027-01-15')->where('contracts.1.days_to_act', 23)->where('contracts.1.billing', 'monthly')
                ->where('contracts.1.notes', '')->where('contracts.2.kind', 'warranty')->where('contracts.2.billing', '')
                ->etc());

        BrainitiveServer::actingAs($this->editor)->tool(ListContractsTool::class, $this->args(['in' => 'Board']))
            ->assertHasErrors(['No contract collection "Board" that you can open. Collections: "IT".']);
        BrainitiveServer::actingAs($this->editor)->tool(ListContractsTool::class, $this->args(['in' => $private->uuid]))->assertHasErrors();
        BrainitiveServer::actingAs($this->outsider)->tool(ListContractsTool::class, $this->args())->assertHasErrors();
    }

    public function test_get_answers_one_entry_and_hides_the_others(): void
    {
        $shared = $this->collection($this->owner, 'workspace', 'IT');
        $document = Document::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->owner->id, 'title' => 'Signed contract']);
        $contract = $this->contract($this->owner, $shared, [
            'name' => 'Hetzner', 'reference' => 'K123', 'amount' => 30, 'cycle_months' => 1, 'start_date' => '2025-02-14', 'end_date' => '2027-02-14',
            'auto_renews' => true, 'notice_days' => 30, 'url' => 'https://example.com/portal', 'notes' => 'Root server', 'document_id' => $document->id,
            'reminder_amount' => 2, 'reminder_unit' => 'weeks', 'reminder_repeat_days' => 3, 'reminder_times' => 4,
        ]);

        BrainitiveServer::actingAs($this->owner)->tool(GetContractTool::class, $this->args(['contract' => $contract->uuid]))->assertOk()
            ->assertStructuredContent(fn (AssertableJson $j) => $j
                ->where('contract.name', 'Hetzner')->where('contract.status', 'active')->where('contract.reference', 'K123')
                ->where('contract.amount', 30)->where('contract.yearly_cost', 360)->where('contract.end_date', '2027-02-14')
                ->where('contract.link', 'https://example.com/portal')->where('contract.notes', 'Root server')
                ->where('contract.reminder.set', true)->where('contract.reminder.first', '2 weeks before')->where('contract.reminder.repeat_every_days', 3)
                ->where('contract.reminder.times', 4)->where('contract.reminder.next_on', '2027-01-01')->where('contract.reminder.stopped', false)
                ->where('contract.document', 'Signed contract')->where('contract.document_uuid', $document->uuid)
                ->where('contract.collection', 'IT')->where('contract.personal', false)->where('contract.can_update', true)
                ->where('contract.url', route('contracts.show', [$this->workspace->slug, $contract->uuid]))->etc());

        // the linked scan lies in the owner's inbox: a reader of the contract is not told its name
        BrainitiveServer::actingAs($this->viewer)->tool(GetContractTool::class, $this->args(['contract' => $contract->uuid]))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('contract.document', '')->where('contract.document_uuid', '')->where('contract.can_update', false)->etc());

        $personal = $this->contract($this->owner, null, ['name' => 'Owner personal']);
        $hidden = $this->contract($this->owner, $this->collection($this->owner, 'private', 'Board'), ['name' => 'Lawyer']);
        foreach ([$personal->uuid, $hidden->uuid, '0b0e7d0c-6a55-4a6e-9d3c-3f1d2c5b7a10', 'nope'] as $uuid) {
            BrainitiveServer::actingAs($this->editor)->tool(GetContractTool::class, $this->args(['contract' => $uuid]))->assertHasErrors([self::MISSING]);
        }
    }

    public function test_create_adds_an_entry_once(): void
    {
        $shared = $this->collection($this->owner, 'workspace', 'IT');
        $fields = [
            'kind' => 'contract', 'name' => 'Hetzner server', 'provider' => 'Hetzner', 'amount' => 30.5, 'currency' => 'eur', 'cycle_months' => 1,
            'start_date' => '2026-02-14', 'end_date' => '2027-02-14', 'auto_renews' => true, 'notice_days' => 30, 'link' => 'https://example.com',
            'reminder_amount' => 3, 'reminder_unit' => 'months', 'reminder_repeat_days' => 3, 'reminder_times' => 5,
            'collection' => 'it', 'request_id' => 'req-1',
        ];

        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args($fields))->assertOk()
            ->assertStructuredContent(fn (AssertableJson $j) => $j
                ->where('created', true)->where('contract.name', 'Hetzner server')->where('contract.kind', 'contract')
                ->where('contract.amount', 30.5)->where('contract.currency', 'EUR')->where('contract.collection', 'IT')
                ->where('contract.act_by', '2027-01-15')->where('contract.reminder.times', 5)->where('contract.added_by', 'Eddie Editor')
                ->where('location.type', 'contract')->where('location.breadcrumb', $this->workspace->name.' / Contracts & warranties / IT / Hetzner server')->etc());

        $contract = Contract::sole();
        $this->assertSame([$this->editor->id, $shared->id, 'https://example.com'], [$contract->created_by, $contract->collection_id, $contract->url]);

        // the retry of a call that timed out adds nothing
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args($fields))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('created', false)->where('contract.uuid', $contract->uuid)->etc());
        // the same id for something else is refused
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args(['name' => 'Another'] + $fields))->assertHasErrors();
        $this->assertSame(1, Contract::count());
    }

    public function test_create_a_personal_warranty_with_its_receipt(): void
    {
        $receipt = Document::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->editor->id, 'title' => 'Receipt']);
        $foreign = Document::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->owner->id]);

        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args([
            'kind' => 'warranty', 'name' => 'Bosch dishwasher', 'provider' => 'MediaMarkt', 'amount' => 499, 'start_date' => '2026-03-14', 'end_date' => '2028-03-14',
            // what a warranty does not have is dropped, as on the page
            'cycle_months' => 12, 'auto_renews' => true, 'notice_days' => 30, 'payment_method' => 'Visa',
            'reminder_amount' => 1, 'reminder_unit' => 'months', 'document' => $receipt->uuid, 'request_id' => 'req-w',
        ]))->assertOk()->assertStructuredContent(fn (AssertableJson $j) => $j
            ->where('created', true)->where('contract.kind', 'warranty')->where('contract.personal', true)->where('contract.collection', '')
            ->where('contract.auto_renews', false)->where('contract.notice_days', null)->where('contract.billing', '')->where('contract.payment_method', '')
            ->where('contract.summary', 'The warranty for “Bosch dishwasher” ends on 14 Mar 2028.')
            ->where('contract.document', 'Receipt')->where('location.type', 'warranty')
            ->where('location.breadcrumb', $this->workspace->name.' / Contracts & warranties / Personal / Bosch dishwasher')->etc());

        $warranty = Contract::sole();
        $this->assertSame([null, null, false, $receipt->id], [$warranty->collection_id, $warranty->cycle_months, $warranty->auto_renews, $warranty->document_id]);

        // a document the user may not open cannot be linked; the wrong order of the days is refused; a viewer adds nothing
        $base = ['kind' => 'contract', 'name' => 'X'];
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args($base + ['document' => $foreign->uuid, 'request_id' => 'r1']))
            ->assertHasErrors(['Choose a document you can open.']);
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args($base + ['start_date' => '2027-01-01', 'end_date' => '2026-01-01', 'request_id' => 'r2']))
            ->assertHasErrors(['It cannot end before it started.']);
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args(['kind' => 'lease', 'name' => 'X', 'request_id' => 'r3']))->assertHasErrors();
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args($base + ['link' => 'javascript:alert(1)', 'request_id' => 'r4']))->assertHasErrors();
        BrainitiveServer::actingAs($this->viewer)->tool(CreateContractTool::class, $this->args($base + ['request_id' => 'r5']))->assertHasErrors();
        // into a collection the user only reads, or cannot see
        $shared = $this->collection($this->owner, 'workspace', 'IT');
        $this->collection($this->owner, 'private', 'Board');
        BrainitiveServer::actingAs($this->viewer)->tool(CreateContractTool::class, $this->args($base + ['collection' => $shared->uuid, 'request_id' => 'r6']))->assertHasErrors();
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args($base + ['collection' => 'Board', 'request_id' => 'r7']))->assertHasErrors();
        $this->assertSame(1, Contract::count());
    }

    public function test_update_changes_only_what_is_passed(): void
    {
        $shared = $this->collection($this->owner, 'workspace', 'IT');
        $contract = $this->contract($this->editor, $shared, [
            'name' => 'Hetzner', 'amount' => 30, 'cycle_months' => 1, 'end_date' => '2027-02-14', 'auto_renews' => true, 'notice_days' => 30, 'notes' => 'Root server',
            'reminder_amount' => 1, 'reminder_unit' => 'months', 'reminder_times' => 1,
        ]);
        $contract->forceFill(['last_reminder_for' => '2027-02-14', 'last_reminder_number' => 1])->save();

        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'amount' => 35, 'notes' => '']))->assertOk()
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('updated', true)->where('contract.amount', 35)->where('contract.notes', '')
                ->where('contract.name', 'Hetzner')->where('contract.end_date', '2027-02-14')->where('location.type', 'contract')->etc());
        // a change that is not about the reminder leaves what was sent of it
        $this->assertSame(1, $contract->refresh()->last_reminder_number);

        // another series starts again; cancelled today; paid once from now on
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args([
            'contract' => $contract->uuid, 'reminder_amount' => 2, 'reminder_unit' => 'weeks', 'reminder_repeat_days' => 2, 'reminder_times' => 3,
            'cancelled_at' => '2026-12-23', 'cycle_months' => 0,
        ]))->assertStructuredContent(fn (AssertableJson $j) => $j->where('contract.status', 'cancelled')->where('contract.reminder.first', '2 weeks before')
            ->where('contract.reminder.times', 3)->where('contract.billing', 'once')->where('contract.summary', '“Hetzner” is cancelled and ends on 14 Feb 2027.')->etc());
        $contract->refresh();
        $this->assertSame([null, null, null], [$contract->last_reminder_number, $contract->last_reminder_for, $contract->cycle_months]);

        // 0 switches the reminder off
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'reminder_amount' => 0]))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('contract.reminder.set', false)->where('contract.reminder.times', 0)->etc());

        // personal: only the person who added it; then back into a collection by name
        BrainitiveServer::actingAs($this->owner)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'collection' => 'personal']))
            ->assertHasErrors(['Only the person who added an entry can make it personal.']);
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'collection' => 'personal']))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('contract.personal', true)->etc());
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'collection' => 'IT']))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('contract.collection', 'IT')->etc());

        // nothing passed, a viewer, a bad value, someone else's personal entry: nothing changes
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid]))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('updated', false)->etc());
        BrainitiveServer::actingAs($this->viewer)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'name' => 'Hacked']))->assertHasErrors();
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'name' => 'New', 'notice_days' => 9999]))->assertHasErrors();
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'name' => '']))->assertHasErrors();
        $personal = $this->contract($this->owner, null, ['name' => 'Owner personal']);
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $personal->uuid, 'name' => 'Mine now']))->assertHasErrors([self::MISSING]);
        $this->assertSame(['Hetzner', 'Owner personal'], [$contract->refresh()->name, $personal->refresh()->name]);
    }

    public function test_reminders_are_stopped_for_the_running_term_and_resumed(): void
    {
        $shared = $this->collection($this->owner, 'workspace', 'IT');
        $contract = $this->contract($this->owner, $shared, ['name' => 'Hetzner', 'end_date' => '2027-02-14', 'reminder_amount' => 3, 'reminder_unit' => 'months']);

        // a reader who did not add it decides nothing about its reminders
        BrainitiveServer::actingAs($this->viewer)->tool(SetContractRemindersTool::class, $this->args(['contract' => $contract->uuid, 'stopped' => true]))->assertHasErrors();
        $this->assertNull($contract->refresh()->reminders_stopped_for);

        BrainitiveServer::actingAs($this->editor)->tool(SetContractRemindersTool::class, $this->args(['contract' => $contract->uuid, 'stopped' => true]))->assertOk()
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('contract.reminder.stopped', true)->where('contract.reminder.next_on', '')->etc());
        $this->assertSame('2027-02-14', $contract->refresh()->reminders_stopped_for->toDateString());

        BrainitiveServer::actingAs($this->editor)->tool(SetContractRemindersTool::class, $this->args(['contract' => $contract->uuid, 'stopped' => false]))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('contract.reminder.stopped', false)->etc());
        $this->assertNull($contract->refresh()->reminders_stopped_for);

        $open = $this->contract($this->owner, $shared, ['name' => 'No end']);
        BrainitiveServer::actingAs($this->owner)->tool(SetContractRemindersTool::class, $this->args(['contract' => $open->uuid, 'stopped' => true]))
            ->assertHasErrors(['Without an end date there are no reminders to stop.']);
    }

    public function test_create_collection_is_repeatable_by_name(): void
    {
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractCollectionTool::class, $this->args(['name' => 'Household', 'visibility' => 'workspace']))->assertOk()
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('created', true)->where('collection.name', 'Household')
                ->where('collection.visibility', 'workspace')->where('collection.access', 'manager')->where('collection.entries', 0)
                ->where('location.type', 'contract collection')->etc());

        $collection = ContractCollection::sole();
        $this->contract($this->editor, $collection);
        BrainitiveServer::actingAs($this->colleague)->tool(CreateContractCollectionTool::class, $this->args(['name' => 'household']))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('created', false)->where('collection.uuid', $collection->uuid)
                ->where('collection.access', 'editor')->where('collection.entries', 1)->etc());

        BrainitiveServer::actingAs($this->viewer)->tool(CreateContractCollectionTool::class, $this->args(['name' => 'Mine']))->assertHasErrors();
        $this->assertSame(1, ContractCollection::count());
    }

    public function test_update_keeps_the_rules_of_the_page(): void
    {
        $shared = $this->collection($this->owner, 'workspace', 'IT');
        $readOnly = $this->collection($this->owner, 'private', 'Board');
        $readOnly->collaborators()->attach($this->colleague->id, ['role' => 'viewer']);
        $invited = $this->collection($this->owner, 'private', 'Team');
        $invited->collaborators()->attach($this->viewer->id, ['role' => 'editor']);
        $contract = $this->contract($this->colleague, $shared, ['name' => 'Hetzner']);
        $hidden = Document::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->owner->id]);
        $denied = 'This action is not allowed for your account.';

        // into a collection the user only reads: refused; one they cannot see: it does not exist
        BrainitiveServer::actingAs($this->colleague)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'name' => 'Moved', 'collection' => 'Board']))
            ->assertHasErrors([$denied]);
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'name' => 'Moved', 'collection' => 'Board']))
            ->assertHasErrors(['No contract collection "Board" that you can open.']);
        // a document the user may not open is not linked
        BrainitiveServer::actingAs($this->colleague)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'name' => 'Linked', 'document' => $hidden->uuid]))
            ->assertHasErrors(['Choose a document you can open.']);
        $contract->refresh();
        $this->assertSame(['Hetzner', $shared->id, null], [$contract->name, $contract->collection_id, $contract->document_id]);

        // a workspace viewer invited to one collection as editor adds there, but has no personal entries
        BrainitiveServer::actingAs($this->viewer)->tool(CreateContractTool::class, $this->args(['kind' => 'contract', 'name' => 'Team tool', 'collection' => 'Team', 'request_id' => 'v1']))->assertOk();
        $theirs = Contract::where('name', 'Team tool')->sole();
        BrainitiveServer::actingAs($this->viewer)->tool(UpdateContractTool::class, $this->args(['contract' => $theirs->uuid, 'collection' => 'personal']))
            ->assertHasErrors([$denied]);
        $this->assertSame($invited->id, $theirs->refresh()->collection_id);
    }

    public function test_personal_entries_and_other_workspaces_stay_hidden_from_admins(): void
    {
        $personal = $this->contract($this->editor, null, ['name' => 'Spotify', 'end_date' => '2027-01-05']);
        $elsewhere = Contract::factory()->create(['workspace_id' => $this->outsider->workspaces()->first()->id, 'created_by' => $this->outsider->id, 'name' => 'Elsewhere']);

        $this->assertSame([], $this->names($this->owner));
        $this->assertSame([], $this->names($this->owner, ['q' => 'Spotify']));
        BrainitiveServer::actingAs($this->owner)->tool(ListContractsTool::class, $this->args(['attention_within_days' => 60]))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('matching', 0)->where('running_contracts', 0)->where('personal_entries', 0)->etc());
        foreach ([GetContractTool::class => [], UpdateContractTool::class => ['name' => 'Seen'], SetContractRemindersTool::class => ['stopped' => true]] as $tool => $extra) {
            BrainitiveServer::actingAs($this->owner)->tool($tool, $this->args(['contract' => $personal->uuid] + $extra))->assertHasErrors([self::MISSING]);
            // an entry of another workspace is not in this one, for anyone
            BrainitiveServer::actingAs($this->outsider)->tool($tool, $this->args(['contract' => $elsewhere->uuid] + $extra))->assertHasErrors();
            BrainitiveServer::actingAs($this->owner)->tool($tool, $this->args(['contract' => $elsewhere->uuid] + $extra))->assertHasErrors([self::MISSING]);
        }
        $this->assertSame(['Spotify', null], [$personal->refresh()->name, $personal->reminders_stopped_for]);
    }

    public function test_a_replayed_create_never_answers_an_entry_the_user_can_no_longer_open(): void
    {
        $shared = $this->collection($this->owner, 'workspace', 'IT');
        $fields = ['kind' => 'contract', 'name' => 'Hetzner', 'collection' => 'IT', 'request_id' => 'req-1'];
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args($fields))->assertOk();
        $contract = Contract::sole();

        // the owner makes the collection private: the editor is out
        $shared->update(['visibility' => 'private']);
        // … and the same call now fails where it is authorized: the collection is no longer theirs to see
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args($fields))->assertHasErrors(['No contract collection "IT" that you can open.']);

        // moved into a private collection while the target stays open to them: the replay finds it gone, with no data
        $shared->update(['visibility' => 'workspace']);
        $contract->update(['collection_id' => $this->collection($this->owner, 'private', 'Board')->id]);
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args($fields))
            ->assertHasErrors(['The entry this request_id added is no longer there. Use a new request_id to add it again.']);
        $this->assertSame(1, Contract::count());
    }

    public function test_a_collection_named_like_the_keyword_makes_the_word_ambiguous(): void
    {
        $twin = $this->collection($this->owner, 'workspace', 'Personal');
        $contract = $this->contract($this->editor, $twin, ['name' => 'Shared one']);
        $ambiguous = '"personal" is ambiguous here: a collection is named "Personal" too. Pass that collection\'s uuid ('.$twin->uuid.') to mean the collection.';

        // never a silent write to the other place: the shared entry stays shared, nothing is added as personal
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'collection' => 'Personal']))->assertHasErrors([$ambiguous]);
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args(['kind' => 'contract', 'name' => 'New', 'collection' => 'personal', 'request_id' => 'a1']))->assertHasErrors([$ambiguous]);
        BrainitiveServer::actingAs($this->editor)->tool(ListContractsTool::class, $this->args(['in' => 'Personal']))->assertHasErrors([$ambiguous]);
        $this->assertSame([1, $twin->id], [Contract::count(), $contract->refresh()->collection_id]);

        // the uuid means the collection; leaving the collection out means personal
        $this->assertSame(['Shared one'], $this->names($this->editor, ['in' => $twin->uuid]));
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args(['kind' => 'contract', 'name' => 'Mine', 'request_id' => 'a2']))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('contract.personal', true)->etc());
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args(['kind' => 'contract', 'name' => 'Ours', 'collection' => $twin->uuid, 'request_id' => 'a3']))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('contract.collection', 'Personal')->where('contract.personal', false)->etc());
    }

    public function test_a_half_said_reminder_is_refused_not_dropped(): void
    {
        $base = ['kind' => 'contract', 'name' => 'Hetzner', 'end_date' => '2027-06-30'];
        $noAmount = 'There is no reminder to shape: pass reminder_amount';
        $needsTimes = 'reminder_repeat_days needs reminder_times (2–20)';
        $needsRepeat = 'reminder_times needs reminder_repeat_days (1–90)';

        foreach ([
            [['reminder_unit' => 'months', 'reminder_repeat_days' => 3, 'reminder_times' => 5], $noAmount],
            [['reminder_amount' => 3, 'reminder_unit' => 'months', 'reminder_repeat_days' => 3], $needsTimes],
            [['reminder_amount' => 3, 'reminder_unit' => 'months', 'reminder_times' => 5], $needsRepeat],
        ] as $n => [$reminder, $message]) {
            BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args($base + $reminder + ['request_id' => "h{$n}"]))->assertHasErrors([$message]);
        }
        $this->assertSame(0, Contract::count());

        // one reminder is a whole design
        BrainitiveServer::actingAs($this->editor)->tool(CreateContractTool::class, $this->args($base + ['reminder_amount' => 3, 'reminder_unit' => 'months', 'request_id' => 'h9']))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('contract.reminder.set', true)->where('contract.reminder.times', 1)->where('contract.reminder.repeat_every_days', 0)->etc());
        $contract = Contract::sole();

        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'reminder_repeat_days' => 3]))->assertHasErrors([$needsTimes]);
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'reminder_times' => 5]))->assertHasErrors([$needsRepeat]);
        // together they make the series; later one of them alone is enough, the other is stored
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'reminder_repeat_days' => 3, 'reminder_times' => 5]))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('contract.reminder.repeat_every_days', 3)->where('contract.reminder.times', 5)->etc());
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'reminder_times' => 2]))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('contract.reminder.repeat_every_days', 3)->where('contract.reminder.times', 2)->etc());

        // without a reminder there is nothing to shape
        $plain = $this->contract($this->editor, null, ['name' => 'Plain']);
        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $plain->uuid, 'reminder_repeat_days' => 3, 'reminder_times' => 5]))->assertHasErrors([$noAmount]);
    }

    public function test_input_is_trimmed_and_status_filters(): void
    {
        $contract = $this->contract($this->editor, null, ['name' => 'Hetzner', 'provider' => 'Old', 'end_date' => '2027-06-30']);
        $this->contract($this->editor, null, ['name' => 'Ended', 'end_date' => '2026-01-31']);
        $this->contract($this->editor, null, ['name' => 'Cancelled', 'end_date' => '2027-03-31', 'cancelled_at' => '2026-12-01']);

        BrainitiveServer::actingAs($this->editor)->tool(UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'name' => '  Hetzner server  ', 'provider' => '   ']))->assertOk();
        $this->assertSame(['Hetzner server', null], [$contract->refresh()->name, $contract->provider]);

        $this->assertSame(['Hetzner server'], $this->names($this->editor, ['status' => 'active']));
        $this->assertSame(['Cancelled'], $this->names($this->editor, ['status' => 'cancelled']));
        $this->assertSame(['Ended'], $this->names($this->editor, ['status' => 'ended']));
    }

    /** A bare entry (a name and nothing else) and full ones: no declared string is ever null. */
    public function test_every_answer_matches_its_output_schema(): void
    {
        $shared = $this->collection($this->owner, 'workspace', 'IT');
        $bare = $this->contract($this->editor, null, ['name' => 'Bare']);
        $full = $this->contract($this->editor, $shared, [
            'name' => 'Full', 'provider' => 'P', 'reference' => 'R', 'amount' => 12.5, 'cycle_months' => 12, 'start_date' => '2026-01-01', 'end_date' => '2027-01-31',
            'auto_renews' => true, 'notice_days' => 14, 'url' => 'https://example.com', 'payment_method' => 'SEPA', 'notes' => 'n',
            'reminder_amount' => 1, 'reminder_unit' => 'weeks', 'reminder_repeat_days' => 2, 'reminder_times' => 3,
        ]);
        $warranty = $this->warranty($this->editor, $shared, ['name' => 'Warranty', 'end_date' => '2028-03-14']);

        $this->assertAnswerMatchesSchema($this->editor, ListContractsTool::class, $this->args());
        foreach ([$bare, $full, $warranty] as $contract) {
            $this->assertAnswerMatchesSchema($this->editor, GetContractTool::class, $this->args(['contract' => $contract->uuid]));
            $this->assertAnswerMatchesSchema($this->editor, UpdateContractTool::class, $this->args(['contract' => $contract->uuid, 'notes' => 'x']));
        }
        $this->assertAnswerMatchesSchema($this->editor, SetContractRemindersTool::class, $this->args(['contract' => $full->uuid, 'stopped' => true]));
        $this->assertAnswerMatchesSchema($this->editor, CreateContractTool::class, $this->args(['kind' => 'contract', 'name' => 'New', 'request_id' => 's1']));
        $this->assertAnswerMatchesSchema($this->editor, CreateContractCollectionTool::class, $this->args(['name' => 'Household']));
    }
}
