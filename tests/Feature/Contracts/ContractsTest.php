<?php

namespace Tests\Feature\Contracts;

use App\Models\Contract;
use App\Models\ContractCollection;
use App\Models\Document;
use App\Models\DocumentCollection;
use App\Support\Admin\UserDeletion;
use App\Support\Contracts\Contracts;
use Inertia\Testing\AssertableInertia as Assert;

/** Contracts (v1.56.0): adding and changing them, who sees what, collections and their people, the list. */
class ContractsTest extends ContractsTestCase
{
    public function test_a_contract_is_added_as_a_personal_one_with_everything_about_it(): void
    {
        $this->add($this->editor, [
            'provider' => 'Hetzner', 'reference' => 'K-0815', 'amount' => '12.90', 'currency' => 'eur', 'cycle_months' => 1,
            'start_date' => '2026-01-14', 'end_date' => '2027-01-14', 'auto_renews' => true, 'notice_days' => 30,
            'reminder_amount' => 2, 'reminder_unit' => 'weeks', 'reminder_repeat_days' => 3, 'reminder_times' => 5,
            // there are no categories (any more): what is sent as one is not kept anywhere
            'category' => 'hosting',
            'url' => 'https://console.hetzner.cloud', 'payment_method' => 'SEPA', 'notes' => 'CX32, Falkenstein',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', '“Hetzner server” added');

        $contract = Contract::sole();
        $this->assertNull($contract->collection_id);
        $this->assertSame($this->editor->id, $contract->created_by);
        $this->assertSame(
            ['contract', 'Hetzner server', 'Hetzner', 'K-0815', '12.90', 'EUR', 1, '2026-01-14', '2027-01-14', true, 30, [2, 'weeks', 3, 5], null, 'https://console.hetzner.cloud', 'SEPA', 'CX32, Falkenstein'],
            [$contract->kind, $contract->name, $contract->provider, $contract->reference, $contract->amount, $contract->currency, $contract->cycle_months,
                $contract->start_date->toDateString(), $contract->end_date->toDateString(), $contract->auto_renews, $contract->notice_days,
                [$contract->reminder_amount, $contract->reminder_unit, $contract->reminder_repeat_days, $contract->reminder_times],
                $contract->cancelled_at, $contract->url, $contract->payment_method, $contract->notes],
        );
        $this->assertArrayNotHasKey('category', $contract->fresh()->getAttributes());

        $this->actingAs($this->editor)->get(route('contracts.index', $this->workspace->slug))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Contracts/Index')
            ->where('today', '2026-12-23')
            ->where('counts.personal', 1)->where('counts.all', 1)
            ->has('contracts', 1)
            ->where('contracts.0.name', 'Hetzner server')
            ->where('contracts.0.kind', 'contract')
            ->missing('contracts.0.category')->missing('categories')
            // act by 15 Dec, first reminder two weeks before: 1 Dec, then every 3 days — the fifth on the 13th; all past today
            ->where('contracts.0.reminders', ['total' => 5, 'sent' => 0, 'first_on' => '2026-12-01', 'next_on' => null, 'stopped' => false])
            ->where('contracts.0.amount', 12.9)
            ->where('contracts.0.status', 'active')
            ->where('contracts.0.end_date', '2027-01-14')
            ->where('contracts.0.act_by', '2026-12-15')
            ->where('contracts.0.monthly_cost', 12.9)
            ->where('contracts.0.yearly_cost', 154.8)
            ->where('contracts.0.collection', null)
            ->where('contracts.0.can', ['update' => true, 'personal' => true, 'stop' => true])
            ->where('contracts.0.show_url', route('contracts.show', [$this->workspace->slug, $contract->uuid]))
            ->where('counts.kinds', ['contract' => 1, 'warranty' => 0])
            ->where('reminderDefaults', ['reminder_amount' => 3, 'reminder_unit' => 'months', 'reminder_repeat_days' => 3, 'reminder_times' => 5])
            ->where('can', ['create' => true, 'add' => true])
            ->where('defaultCurrency', 'EUR')
            ->where('opened', null)
            // asked for only when the dialog opens
            ->missing('documentChoices'));
    }

    public function test_only_a_name_and_the_kind_are_needed(): void
    {
        $this->add($this->editor, ['name' => 'Spotify'])->assertSessionHasNoErrors();

        $contract = Contract::sole()->fresh();
        $this->assertSame(['contract', 'Spotify', null, 'EUR', null, null, false, null, 1], [$contract->kind, $contract->name, $contract->amount, $contract->currency, $contract->cycle_months, $contract->end_date, $contract->auto_renews, $contract->reminder_amount, $contract->reminder_times]);
    }

    public function test_viewers_and_outsiders_cannot_add_contracts(): void
    {
        $this->add($this->viewer)->assertForbidden();
        // not even with nonsense in the form: who may add is decided first
        $this->add($this->viewer, ['name' => '', 'amount' => 'abc'])->assertForbidden();
        $this->add($this->outsider)->assertForbidden();
        $this->post(route('logout'));
        $this->post(route('contracts.store', $this->workspace->slug), ['name' => 'x', 'kind' => 'contract'])->assertRedirect(route('login'));
        $this->assertSame(0, Contract::count());

        $this->assertFalse($this->page($this->viewer)['can']['create']);
    }

    public function test_what_is_typed_into_the_form_is_checked(): void
    {
        $refused = fn (array $fields, string $field) => $this->add($this->editor, $fields)->assertSessionHasErrors($field);

        $refused(['name' => ''], 'name');
        $refused(['name' => str_repeat('n', 161)], 'name');
        $refused(['kind' => 'lease'], 'kind');
        $refused(['kind' => null], 'kind');
        foreach (['-1', 'abc', '1.234', '10000000000', ['12']] as $amount) {
            $refused(['amount' => $amount], 'amount');
        }
        foreach (['EURO', 'XXX', '€', 'e u'] as $currency) {
            $refused(['currency' => $currency], 'currency');
        }
        foreach ([5, 0, -1, 'yearly'] as $cycle) {
            $refused(['cycle_months' => $cycle], 'cycle_months');
        }
        $refused(['start_date' => '14.01.2026'], 'start_date');
        $refused(['end_date' => '2026-13-01'], 'end_date');
        $refused(['cancelled_at' => 'yesterday'], 'cancelled_at');
        $refused(['start_date' => '2026-02-01', 'end_date' => '2026-01-31'], 'end_date');
        $refused(['notice_days' => -1], 'notice_days');
        $refused(['notice_days' => 3651], 'notice_days');
        foreach ([0, 1000, 1.5, 'soon'] as $amount) {
            $refused(['reminder_amount' => $amount], 'reminder_amount');
        }
        $refused(['reminder_amount' => 3, 'reminder_unit' => 'years'], 'reminder_unit');
        foreach ([0, 91, 'daily'] as $every) {
            $refused(['reminder_amount' => 3, 'reminder_repeat_days' => $every], 'reminder_repeat_days');
        }
        foreach ([0, 21, -1] as $times) {
            $refused(['reminder_amount' => 3, 'reminder_times' => $times], 'reminder_times');
        }
        foreach (['javascript:alert(1)', 'data:text/html,<script>alert(1)</script>', 'ftp://example.com/x', 'console.hetzner.cloud', '//evil.test'] as $url) {
            $refused(['url' => $url], 'url');
        }
        $refused(['auto_renews' => 'sometimes'], 'auto_renews');
        $refused(['notes' => str_repeat('x', 5001)], 'notes');
        $refused(['collection' => 'not-a-uuid'], 'collection');
        $this->assertSame(0, Contract::count());

        // the edges that are fine: no cost, a free contract, the same day, an http link, lower-case currency
        $this->add($this->editor, ['amount' => '0', 'currency' => 'usd', 'cycle_months' => 24, 'start_date' => '2026-01-01', 'end_date' => '2026-01-01', 'url' => 'http://intranet.example/contracts?id=7', 'notice_days' => 0, 'reminder_amount' => 999, 'reminder_repeat_days' => 90, 'reminder_times' => 20])
            ->assertSessionHasNoErrors();
        // a reminder without a unit counts in days
        $this->assertSame(['0.00', 'USD', 24, 'days'], [Contract::sole()->amount, Contract::sole()->currency, Contract::sole()->cycle_months, Contract::sole()->reminder_unit]);
    }

    public function test_a_change_sends_only_what_changes_and_is_checked_against_what_is_stored(): void
    {
        $contract = $this->contract($this->editor, null, ['name' => 'Domain', 'amount' => 15, 'cycle_months' => 12, 'start_date' => '2026-03-01', 'end_date' => '2027-03-01', 'notes' => 'keep']);

        $this->change($this->editor, $contract, ['cancelled_at' => '2026-12-23'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['Domain', 'contract', '15.00', 12, '2027-03-01', 'keep', '2026-12-23'], [
            $contract->fresh()->name, $contract->fresh()->kind, $contract->fresh()->amount, $contract->fresh()->cycle_months,
            $contract->fresh()->end_date->toDateString(), $contract->fresh()->notes, $contract->fresh()->cancelled_at->toDateString(),
        ]);

        // what an entry is, is said once: a change cannot turn a contract into a warranty
        $this->change($this->editor, $contract, ['kind' => 'warranty', 'notes' => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame('contract', $contract->fresh()->kind);
        // a field that is sent empty is emptied; the name cannot be
        $this->change($this->editor, $contract, ['cancelled_at' => null, 'amount' => null, 'notes' => null])->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], [$contract->fresh()->cancelled_at, $contract->fresh()->amount, $contract->fresh()->notes]);
        $this->change($this->editor, $contract, ['name' => ''])->assertSessionHasErrors('name');
        // an empty currency keeps the stored one (the column is never empty)
        $this->change($this->editor, $contract, ['currency' => null])->assertSessionHasNoErrors();
        $this->assertSame('EUR', $contract->fresh()->currency);

        // one of the two days alone is compared with the stored other one
        $this->change($this->editor, $contract, ['end_date' => '2026-02-28'])->assertSessionHasErrors('end_date');
        $this->change($this->editor, $contract, ['start_date' => '2027-03-02'])->assertSessionHasErrors('end_date');
        $this->change($this->editor, $contract, ['start_date' => '2027-03-02', 'end_date' => '2028-03-02'])->assertSessionHasNoErrors();
        $this->change($this->editor, $contract, ['url' => 'javascript:alert(1)'])->assertSessionHasErrors('url');
        $this->assertNull($contract->fresh()->url);
    }

    public function test_a_personal_contract_is_hidden_even_from_the_workspace_admin(): void
    {
        $contract = $this->contract($this->editor, null, ['name' => 'Health insurance', 'amount' => 420, 'cycle_months' => 1]);
        $show = route('contracts.show', [$this->workspace->slug, $contract->uuid]);

        $this->actingAs($this->editor)->get($show)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Contracts/Index')->where('opened.name', 'Health insurance')->where('filters.in', 'personal')->has('contracts', 1));
        foreach ([$this->owner, $this->colleague, $this->viewer] as $other) {
            $this->actingAs($other)->get($show)->assertNotFound();
            $this->change($other, $contract, ['name' => 'x'])->assertNotFound();
            $this->actingAs($other)->delete(route('contracts.destroy', [$this->workspace->slug, $contract->uuid]))->assertNotFound();
            $page = $this->page($other);
            $this->assertSame([[], 0, [], 0, 0], [$page['contracts'], $page['counts']['all'], $page['summary']['totals'], $page['summary']['running'], $page['counts']['kinds']['contract']]);
            $this->actingAs($other)->post(route('contracts.reminders.stop', [$this->workspace->slug, $contract->uuid]))->assertNotFound();
            $this->assertSame([], $this->page($other, ['in' => 'personal'])['contracts']);
            $this->assertSame([], $this->page($other, ['q' => 'health'])['contracts']);
        }
        $this->actingAs($this->outsider)->get($show)->assertForbidden();
        $this->change($this->outsider, $contract, ['name' => 'x'])->assertForbidden();
        $this->assertSame('Health insurance', $contract->fresh()->name);
    }

    public function test_a_private_collection_is_for_its_creator_the_invited_and_admins(): void
    {
        $collection = $this->collection($this->editor);
        $contract = $this->contract($this->editor, $collection, ['name' => 'GitHub Team']);
        $collection->collaborators()->attach($this->viewer->id, ['role' => 'viewer']);
        $show = route('contracts.show', [$this->workspace->slug, $contract->uuid]);
        $destroy = route('contracts.destroy', [$this->workspace->slug, $contract->uuid]);
        $editCollection = route('contracts.collections.update', [$this->workspace->slug, $collection->uuid]);

        // creator and workspace admin manage it
        foreach ([$this->editor, $this->owner] as $manager) {
            $this->actingAs($manager)->get($show)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('opened.can.update', true)->where('filters.in', $collection->uuid)->where('collections.0.access', 'manager')->where('can.add', true));
            $this->actingAs($manager)->put($editCollection, ['name' => 'IT & subscriptions', 'visibility' => 'private'])->assertRedirect();
        }
        // only the creator can make it personal
        $this->assertTrue($this->page($this->editor, ['in' => $collection->uuid])['contracts'][0]['can']['personal']);
        $this->assertFalse($this->page($this->owner, ['in' => $collection->uuid])['contracts'][0]['can']['personal']);

        // invited as viewer: reads, changes nothing
        $this->actingAs($this->viewer)->get($show)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('opened.can.update', false)->where('collections.0.access', 'viewer')->where('can.add', false)->where('people', null));
        $this->change($this->viewer, $contract, ['name' => 'Mine now'])->assertForbidden();
        $this->actingAs($this->viewer)->delete($destroy)->assertForbidden();
        $this->add($this->viewer, [], $collection)->assertForbidden();
        $this->actingAs($this->viewer)->put($editCollection, ['name' => 'x', 'visibility' => 'workspace'])->assertForbidden();
        $this->actingAs($this->viewer)->delete(route('contracts.collections.destroy', [$this->workspace->slug, $collection->uuid]))->assertForbidden();

        // not invited: it does not exist
        $this->actingAs($this->colleague)->get($show)->assertNotFound();
        $this->actingAs($this->colleague)->get(route('contracts.index', [$this->workspace->slug, 'in' => $collection->uuid]))->assertNotFound();
        $this->change($this->colleague, $contract, ['name' => 'x'])->assertNotFound();
        $this->actingAs($this->colleague)->delete($destroy)->assertNotFound();
        $this->add($this->colleague, [], $collection)->assertNotFound();
        $this->actingAs($this->colleague)->put($editCollection, ['name' => 'x', 'visibility' => 'workspace'])->assertNotFound();
        $page = $this->page($this->colleague);
        $this->assertSame([[], []], [$page['collections'], $page['contracts']]);

        // invited as editor: adds and changes contracts, but does not manage the collection
        $collection->collaborators()->attach($this->colleague->id, ['role' => 'editor']);
        $this->change($this->colleague, $contract, ['name' => 'GitHub Enterprise'])->assertRedirect();
        $this->add($this->colleague, ['name' => 'Sentry'], $collection)->assertSessionHasNoErrors();
        $this->assertSame(2, $collection->contracts()->count());
        $this->actingAs($this->colleague)->put($editCollection, ['name' => 'x', 'visibility' => 'workspace'])->assertForbidden();
        $this->actingAs($this->colleague)->delete(route('contracts.collections.destroy', [$this->workspace->slug, $collection->uuid]))->assertForbidden();
        // someone else's contract cannot become "personal" of a person who did not add it
        $this->change($this->colleague, $contract, ['collection' => null])->assertForbidden();
        $this->assertSame(['GitHub Enterprise', $collection->id], [$contract->fresh()->name, $contract->fresh()->collection_id]);
        $this->actingAs($this->colleague)->delete($destroy)->assertRedirect(route('contracts.index', [$this->workspace->slug, 'in' => $collection->uuid]));
        $this->assertNull($contract->fresh());

        $this->actingAs($this->outsider)->get(route('contracts.index', [$this->workspace->slug, 'in' => $collection->uuid]))->assertForbidden();
        $this->actingAs($this->outsider)->put($editCollection, ['name' => 'x', 'visibility' => 'workspace'])->assertForbidden();
        $this->assertSame('private', $collection->fresh()->visibility);
    }

    public function test_a_workspace_collection_is_read_by_everyone_and_changed_by_editors(): void
    {
        $collection = $this->collection($this->editor, 'workspace', 'Office');
        $contract = $this->contract($this->editor, $collection, ['name' => 'Coffee machine lease']);

        $this->actingAs($this->viewer)->get(route('contracts.index', [$this->workspace->slug, 'in' => $collection->uuid]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('contracts', 1)->where('contracts.0.can.update', false)->where('collections.0.access', 'viewer')
                ->where('collections.0.contracts_count', 1)->where('can', ['create' => false, 'add' => false])->where('people', null));
        $this->change($this->viewer, $contract, ['name' => 'x'])->assertForbidden();
        $this->add($this->viewer, [], $collection)->assertForbidden();

        $this->change($this->colleague, $contract, ['name' => 'Coffee machine'])->assertRedirect();
        $this->add($this->colleague, ['name' => 'Water cooler'], $collection)->assertSessionHasNoErrors();
        $this->actingAs($this->colleague)->get(route('contracts.index', [$this->workspace->slug, 'in' => $collection->uuid]))
            ->assertInertia(fn (Assert $page) => $page->where('collections.0.access', 'editor')->where('can.add', true)->where('people', null));
        // a workspace editor adds and edits, the collection itself stays its creator's and the admins'
        $this->actingAs($this->colleague)->put(route('contracts.collections.update', [$this->workspace->slug, $collection->uuid]), ['name' => 'Mine', 'visibility' => 'private'])->assertForbidden();
        $this->actingAs($this->outsider)->get(route('contracts.index', $this->workspace->slug))->assertForbidden();
        $this->assertSame(['Coffee machine', 'Office'], [$contract->fresh()->name, $collection->fresh()->name]);
    }

    public function test_a_contract_from_another_workspace_is_not_found_under_this_one(): void
    {
        $other = $this->outsider->ownedWorkspaces()->first();
        $foreign = Contract::factory()->create(['workspace_id' => $other->id, 'created_by' => $this->outsider->id]);
        $foreignCollection = ContractCollection::factory()->create(['workspace_id' => $other->id, 'created_by' => $this->outsider->id]);
        $other->addUser($this->editor, 'editor');

        $this->actingAs($this->outsider)->get(route('contracts.show', [$this->workspace->slug, $foreign->uuid]))->assertForbidden();
        $this->workspace->addUser($this->outsider, 'editor');
        $this->actingAs($this->outsider)->get(route('contracts.show', [$this->workspace->slug, $foreign->uuid]))->assertNotFound();
        $this->change($this->outsider, $foreign, ['name' => 'x'])->assertNotFound();
        $this->actingAs($this->outsider)->delete(route('contracts.collections.destroy', [$this->workspace->slug, $foreignCollection->uuid]))->assertNotFound();

        // a collection of another workspace is no target, even one the user could open there
        $foreignCollection->update(['visibility' => 'workspace']);
        $this->add($this->editor, [], $foreignCollection)->assertNotFound();
        $mine = $this->contract($this->editor);
        $this->change($this->editor, $mine, ['collection' => $foreignCollection->uuid])->assertNotFound();
        $this->assertNull($mine->fresh()->collection_id);
        $this->assertSame(1, Contract::where('workspace_id', $this->workspace->id)->count());
    }

    public function test_a_contract_moves_between_personal_and_collections(): void
    {
        $private = $this->collection($this->editor);
        $shared = $this->collection($this->colleague, 'workspace', 'Office');
        $hidden = $this->collection($this->colleague, 'private', 'Cora only');
        $contract = $this->contract($this->editor, null, ['name' => 'Adobe CC']);

        $this->change($this->editor, $contract, ['collection' => $private->uuid])->assertSessionHasNoErrors();
        $this->assertSame($private->id, $contract->fresh()->collection_id);
        $this->change($this->editor, $contract, ['collection' => $shared->uuid, 'name' => 'Adobe Creative Cloud'])->assertSessionHasNoErrors();
        $this->assertSame([$shared->id, 'Adobe Creative Cloud'], [$contract->fresh()->collection_id, $contract->fresh()->name]);
        // into a collection the person cannot open: it does not exist, and nothing else of the change is saved
        $this->change($this->editor, $contract, ['collection' => $hidden->uuid, 'name' => 'Lost'])->assertNotFound();
        $this->assertSame([$shared->id, 'Adobe Creative Cloud'], [$contract->fresh()->collection_id, $contract->fresh()->name]);
        // into one they only read
        $hidden->collaborators()->attach($this->editor->id, ['role' => 'viewer']);
        $this->change($this->editor, $contract, ['collection' => $hidden->uuid])->assertForbidden();
        // and back to personal, by the person who added it
        $this->change($this->editor, $contract, ['collection' => null])->assertSessionHasNoErrors();
        $this->assertNull($contract->fresh()->collection_id);

        // a workspace viewer invited as editor to one collection adds there, but has no entries of their own
        $private->collaborators()->attach($this->viewer->id, ['role' => 'editor']);
        $this->add($this->viewer, ['name' => 'Via the collection'], $private)->assertSessionHasNoErrors();
        $theirs = Contract::where('name', 'Via the collection')->firstOrFail();
        $this->change($this->viewer, $theirs, ['collection' => null])->assertForbidden();
        $this->assertSame($private->id, $theirs->fresh()->collection_id);
    }

    public function test_a_long_list_keeps_what_is_most_urgent_not_what_is_newest(): void
    {
        // the oldest entry is the one to cancel next week; the newer ones are far away, open-ended or over
        $urgent = $this->contract($this->editor, null, ['name' => 'Cancel me', 'end_date' => '2026-12-30']);
        $later = $this->contract($this->editor, null, ['name' => 'Later', 'end_date' => '2027-06-30']);
        $open = $this->contract($this->editor, null, ['name' => 'Open-ended']);
        $over = $this->contract($this->editor, null, ['name' => 'Over', 'end_date' => '2026-01-31']);

        $slim = Contract::query()->where('workspace_id', $this->workspace->id)->get([...Contracts::COST_COLUMNS, 'notice_days', 'name']);
        $this->assertSame([$urgent->id, $later->id], Contracts::mostUrgent($slim, '2026-12-23', 2));
        $this->assertSame([$urgent->id, $later->id, $open->id, $over->id], Contracts::mostUrgent($slim, '2026-12-23', 10));
        // the same order as the page
        $this->assertSame(['Cancel me', 'Later', 'Open-ended', 'Over'], array_column($this->page($this->editor)['contracts'], 'name'));
    }

    public function test_the_scanned_contract_is_a_document_the_person_can_open(): void
    {
        $shelf = DocumentCollection::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->editor->id, 'visibility' => 'private']);
        $scan = Document::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->editor->id, 'collection_id' => $shelf->id, 'title' => 'Lease, signed']);
        $inbox = Document::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->colleague->id, 'title' => 'Cora’s payslip']);
        $foreign = Document::factory()->create(['workspace_id' => $this->outsider->ownedWorkspaces()->first()->id, 'created_by' => $this->outsider->id]);
        $this->outsider->ownedWorkspaces()->first()->addUser($this->editor, 'editor');

        // someone else's inbox, another workspace, nothing at all: the same answer
        foreach ([$inbox->uuid, $foreign->uuid, '0b0f8f0e-1111-4222-8333-444455556666'] as $uuid) {
            $this->add($this->editor, ['document' => $uuid])->assertSessionHasErrors(['document' => 'Choose a document you can open.']);
        }
        $this->add($this->editor, ['document' => 'lease.pdf'])->assertSessionHasErrors('document');
        $this->assertSame(0, Contract::count());

        $team = $this->collection($this->editor, 'workspace', 'Office');
        $this->add($this->editor, ['name' => 'Office lease', 'document' => $scan->uuid], $team)->assertSessionHasNoErrors();
        $contract = Contract::sole();
        $this->assertSame($scan->id, $contract->document_id);

        // the person who may open the document gets the link, with the admin (who sees every document collection)
        foreach ([$this->editor, $this->owner] as $reader) {
            $row = $this->page($reader)['contracts'][0];
            $this->assertSame([['uuid' => $scan->uuid, 'title' => 'Lease, signed', 'url' => route('documents.show', [$this->workspace->slug, $scan->uuid])], false], [$row['document'], $row['document_hidden']]);
        }
        // everyone else sees the contract, and only that a scan exists
        foreach ([$this->colleague, $this->viewer] as $reader) {
            $row = $this->page($reader)['contracts'][0];
            $this->assertSame([null, true], [$row['document'], $row['document_hidden']]);
            $this->assertStringNotContainsString('Lease, signed', json_encode($this->page($reader)));
        }
        // the picker offers only what the person may open
        foreach ([[$this->editor, 'Lease, signed'], [$this->colleague, 'Cora’s payslip']] as [$reader, $title]) {
            $this->actingAs($reader)->get(route('contracts.index', $this->workspace->slug))->assertInertia(fn (Assert $page) => $page
                ->reloadOnly('documentChoices', fn (Assert $reload) => $reload->has('documentChoices', 1)->where('documentChoices.0.title', $title)));
        }

        // an editor who cannot open the scan changes the contract without touching the link, cannot swap it for
        // one they cannot open either, and may take it off
        $this->change($this->colleague, $contract, ['name' => 'Office lease 2027'])->assertSessionHasNoErrors();
        $this->assertSame($scan->id, $contract->fresh()->document_id);
        $this->change($this->colleague, $contract, ['document' => $scan->uuid])->assertSessionHasErrors('document');
        $this->change($this->colleague, $contract, ['document' => $inbox->uuid])->assertSessionHasNoErrors();
        $this->assertSame($inbox->id, $contract->fresh()->document_id);
        $this->change($this->colleague, $contract, ['document' => null])->assertSessionHasNoErrors();
        $this->assertNull($contract->fresh()->document_id);

        // the document goes: the contract stays, without a link
        $contract->update(['document_id' => $scan->id]);
        $scan->delete();
        $this->assertNull($contract->fresh()->document_id);
    }

    public function test_the_list_filters_by_place_kind_and_words(): void
    {
        $collection = $this->collection($this->editor);
        $this->contract($this->editor, $collection, ['name' => 'Cloud server', 'provider' => 'Hetzner', 'reference' => 'K-0815', 'end_date' => '2027-03-01']);
        $this->contract($this->editor, $collection, ['name' => 'example.com', 'provider' => 'INWX', 'notes' => 'Renew with the 100% discount code', 'end_date' => '2027-01-10', 'auto_renews' => true]);
        $this->contract($this->editor, null, ['name' => 'Spotify']);
        $this->contract($this->editor, null, ['name' => 'Old phone plan', 'end_date' => '2026-06-30']);
        $this->warranty($this->editor, $collection, ['name' => 'Dishwasher', 'provider' => 'Bosch', 'end_date' => '2027-02-01']);
        $this->warranty($this->editor, null, ['name' => 'Old toaster', 'end_date' => '2026-01-01']);
        $names = fn (array $query) => array_column($this->page($this->editor, $query)['contracts'], 'name');

        // what needs a decision first, open-ended ones after that, ended ones last
        $this->assertSame(['example.com', 'Dishwasher', 'Cloud server', 'Spotify', 'Old phone plan', 'Old toaster'], $names([]));
        $this->assertSame(['Spotify', 'Old phone plan', 'Old toaster'], $names(['in' => 'personal']));
        $this->assertSame(['example.com', 'Dishwasher', 'Cloud server'], $names(['in' => $collection->uuid]));
        // the kind filter, alone and with a place and words
        $this->assertSame(['example.com', 'Cloud server', 'Spotify', 'Old phone plan'], $names(['kind' => 'contract']));
        $this->assertSame(['Dishwasher', 'Old toaster'], $names(['kind' => 'warranty']));
        $this->assertSame(['Old toaster'], $names(['kind' => 'warranty', 'in' => 'personal']));
        $this->assertSame(['Dishwasher'], $names(['kind' => 'warranty', 'q' => 'bosch']));
        $this->assertSame([], $names(['kind' => 'contract', 'q' => 'bosch']));
        // categories are gone: the old filter is no filter
        $this->assertCount(6, $names(['category' => 'hosting']));
        $this->assertSame(['Cloud server'], $names(['q' => 'HETZNER']));
        $this->assertSame(['Cloud server'], $names(['q' => 'k-0815']));
        $this->assertSame(['example.com'], $names(['q' => 'discount']));
        $this->assertSame(['example.com'], $names(['q' => '100%']));
        $this->assertSame([], $names(['q' => '10_%']));
        $this->assertSame(['Spotify'], $names(['q' => 'spot', 'in' => 'personal']));

        $page = $this->page($this->editor);
        $this->assertSame(['personal' => 3, 'all' => 6, 'kinds' => ['contract' => 4, 'warranty' => 2]], $page['counts']);
        $this->assertSame(3, $page['collections'][0]['contracts_count']);
        $this->assertFalse($page['truncated']);
        // the kind counts are those of the open place, and only of what the reader may open
        $this->assertSame(['contract' => 2, 'warranty' => 1], $this->page($this->editor, ['in' => $collection->uuid, 'kind' => 'warranty'])['counts']['kinds']);
        $this->assertSame(['contract' => 0, 'warranty' => 0], $this->page($this->colleague)['counts']['kinds']);
    }

    public function test_collections_are_created_shared_and_people_invited(): void
    {
        $store = route('contracts.collections.store', $this->workspace->slug);
        $this->actingAs($this->viewer)->post($store, ['name' => 'Nope', 'visibility' => 'private'])->assertForbidden();
        $this->actingAs($this->outsider)->post($store, ['name' => 'Nope', 'visibility' => 'private'])->assertForbidden();
        $this->actingAs($this->editor)->post($store, ['name' => 'Private', 'visibility' => 'secret'])->assertSessionHasErrors('visibility');
        $this->actingAs($this->editor)->post($store, ['name' => '', 'visibility' => 'private'])->assertSessionHasErrors('name');
        $this->actingAs($this->editor)->post($store, ['name' => 'Private', 'visibility' => 'private', 'color' => 'red'])->assertSessionHasErrors('color');
        $this->actingAs($this->editor)->post($store, ['name' => 'Private', 'visibility' => 'private', 'color' => '#7C3AED'])
            ->assertRedirect(route('contracts.index', [$this->workspace->slug, 'in' => ContractCollection::sole()->uuid]));
        $this->actingAs($this->colleague)->post($store, ['name' => 'Private', 'visibility' => 'private']);
        // two people may have a collection of the same name
        [$first, $second] = ContractCollection::orderBy('id')->get()->all();
        $this->assertSame(['Private', 'Private', '#7C3AED', $this->editor->id], [$first->name, $second->name, $first->color, $first->created_by]);

        $people = route('contracts.collections.people.store', [$this->workspace->slug, $first->uuid]);
        $this->actingAs($this->editor)->post($people, ['user_id' => $this->outsider->id, 'role' => 'viewer'])->assertSessionHasErrors('user_id');
        $this->actingAs($this->editor)->post($people, ['user_id' => $this->viewer->id, 'role' => 'owner'])->assertSessionHasErrors('role');
        $this->actingAs($this->editor)->post($people, ['user_id' => $this->viewer->id, 'role' => 'viewer'])->assertRedirect();
        // the creator is not "invited" to their own collection
        $this->actingAs($this->editor)->post($people, ['user_id' => $this->editor->id, 'role' => 'viewer'])->assertRedirect();
        $this->assertSame([$this->viewer->id], $first->collaborators()->pluck('users.id')->all());
        $this->actingAs($this->viewer)->post($people, ['user_id' => $this->colleague->id, 'role' => 'editor'])->assertForbidden();
        $this->actingAs($this->colleague)->post($people, ['user_id' => $this->colleague->id, 'role' => 'editor'])->assertNotFound();

        $this->actingAs($this->editor)->get(route('contracts.index', [$this->workspace->slug, 'in' => $first->uuid]))->assertInertia(fn (Assert $page) => $page
            ->where('people.0.name', 'Vera Viewer')->where('people.0.role', 'viewer')->has('members', 4));
        // someone invited sees the collection, not who else is in it
        $this->actingAs($this->viewer)->get(route('contracts.index', [$this->workspace->slug, 'in' => $first->uuid]))->assertInertia(fn (Assert $page) => $page->where('people', null)->where('members', null));

        $person = route('contracts.collections.people.update', [$this->workspace->slug, $first->uuid, $this->viewer->id]);
        $this->actingAs($this->editor)->put($person, ['role' => 'editor'])->assertRedirect();
        $this->assertSame('editor', $first->collaborators()->first()->pivot->role);
        $this->actingAs($this->editor)->put(route('contracts.collections.people.update', [$this->workspace->slug, $first->uuid, $this->colleague->id]), ['role' => 'editor'])->assertNotFound();
        // only the people who manage the collection change who is in it
        foreach ([$this->viewer, $this->colleague] as $other) {
            $this->actingAs($other)->put($person, ['role' => 'viewer'])->assertStatus($other->is($this->viewer) ? 403 : 404);
            $this->actingAs($other)->delete($person)->assertStatus($other->is($this->viewer) ? 403 : 404);
        }
        $this->assertSame('editor', $first->collaborators()->first()->pivot->role);
        $this->actingAs($this->editor)->delete($person)->assertRedirect();
        $this->assertSame(0, $first->collaborators()->count());
        $this->actingAs($this->viewer)->get(route('contracts.index', [$this->workspace->slug, 'in' => $first->uuid]))->assertNotFound();
    }

    public function test_deleting_a_collection_takes_its_contracts_along(): void
    {
        $collection = $this->collection($this->editor);
        $this->contract($this->editor, $collection);
        $this->contract($this->colleague, $collection);
        $personal = $this->contract($this->editor);

        $this->actingAs($this->colleague)->delete(route('contracts.collections.destroy', [$this->workspace->slug, $collection->uuid]))->assertNotFound();
        $this->assertSame(3, Contract::count());
        $this->actingAs($this->editor)->delete(route('contracts.collections.destroy', [$this->workspace->slug, $collection->uuid]))
            ->assertRedirect(route('contracts.index', $this->workspace->slug))->assertSessionHas('success', 'Collection deleted');

        $this->assertSame([$personal->id], Contract::pluck('id')->all());
        $this->assertSame(0, ContractCollection::count());
    }

    public function test_urls_that_name_no_record_are_not_found(): void
    {
        $this->actingAs($this->editor)->get(route('contracts.show', [$this->workspace->slug, 'not-a-uuid']))->assertNotFound();
        $this->actingAs($this->editor)->put(route('contracts.update', [$this->workspace->slug, 'abc']), ['name' => 'x'])->assertNotFound();
        $this->actingAs($this->editor)->delete(route('contracts.collections.destroy', [$this->workspace->slug, 'abc']))->assertNotFound();
        $this->actingAs($this->editor)->get(route('contracts.index', [$this->workspace->slug, 'in' => 'abc']))->assertNotFound();
        $this->actingAs($this->editor)->get(route('contracts.show', [$this->workspace->slug, '0b0f8f0e-1111-4222-8333-444455556666']))->assertNotFound();
        $this->actingAs($this->editor)->post(route('contracts.reminders.stop', [$this->workspace->slug, 'abc']))->assertNotFound();
        // arrays where words are expected and a kind that does not exist are no filter, not an error
        $this->actingAs($this->editor)->get(route('contracts.index', $this->workspace->slug).'?q[]=x&kind[]=y&in[]=z')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters', ['in' => '', 'kind' => '', 'q' => '']));
        $this->assertSame('', $this->page($this->editor, ['kind' => 'lease'])['filters']['kind']);
        $this->post(route('logout'));
        $this->get(route('contracts.index', $this->workspace->slug))->assertRedirect(route('login'));
    }

    public function test_what_only_a_leaving_member_could_open_goes_to_the_workspace_owner(): void
    {
        $private = $this->collection($this->editor);
        $filed = $this->contract($this->editor, $private);
        $personal = $this->contract($this->editor, null, ['name' => 'Team phone plan']);
        $invited = $this->collection($this->colleague, 'private', 'Team');
        $invited->collaborators()->attach($this->editor->id, ['role' => 'editor']);
        // the owner was invited to what becomes theirs: no longer listed as a guest of their own collection
        $private->collaborators()->attach($this->owner->id, ['role' => 'viewer']);

        $this->workspace->removeUser($this->editor);

        $this->assertSame(0, $private->collaborators()->count());
        $this->assertSame($this->owner->id, $private->fresh()->created_by);
        $this->assertSame($this->owner->id, $personal->fresh()->created_by);
        // a contract in a collection keeps the name of the person who added it
        $this->assertSame($this->editor->id, $filed->fresh()->created_by);
        $this->assertSame(0, $invited->collaborators()->count());
        $this->actingAs($this->editor)->get(route('contracts.show', [$this->workspace->slug, $personal->uuid]))->assertForbidden();
        $this->actingAs($this->owner)->get(route('contracts.show', [$this->workspace->slug, $personal->uuid]))->assertOk();
        $this->assertSame(['Team phone plan'], array_column($this->page($this->owner, ['in' => 'personal'])['contracts'], 'name'));

        // a deleted account: the same hand-over, and contracts in a collection stay (without a creator)
        $mine = $this->contract($this->colleague);
        $theirs = $this->contract($this->colleague, $invited);
        UserDeletion::delete($this->colleague);
        $this->assertSame($this->owner->id, $mine->fresh()->created_by);
        $this->assertSame($this->owner->id, $invited->fresh()->created_by);
        $this->assertNull($theirs->fresh()->created_by);
    }
}
