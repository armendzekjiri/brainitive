<?php

namespace Tests\Feature\Contracts;

use App\Models\DataExport;
use App\Models\Document;
use App\Support\Admin\UserDeletion;
use App\Support\Search\SearchService;
use App\Support\Search\SearchTypes;
use App\Support\Sidebar\SidebarPreferences;
use Illuminate\Support\Facades\Storage;

/** Contracts (v1.56.0) in "Find anything" and in the personal data export. */
class ContractSearchTest extends ContractsTestCase
{
    /** @return list<string> ids of what the user finds, sorted */
    private function found($user, string $words, bool $web = true): array
    {
        return collect(app(SearchService::class)->search($user, SearchService::queryFrom(['q' => $words], $user, web: $web))['results'])
            ->pluck('id')->sort(fn ($a, $b) => strnatcmp($a, $b))->values()->all();
    }

    public function test_search_finds_a_contract_for_the_people_who_may_open_it(): void
    {
        $private = $this->collection($this->editor);
        $private->collaborators()->attach($this->viewer->id, ['role' => 'viewer']);
        $filed = $this->contract($this->editor, $private, ['name' => 'Cloud server', 'provider' => 'Quokkahost', 'reference' => 'KD-4711', 'notes' => 'Falkenstein, backups nightly']);
        $personal = $this->warranty($this->editor, null, ['name' => 'Quokkahost router', 'reference' => 'SN-99', 'notes' => 'My own mailbox']);

        $this->assertSame(["contract:{$filed->id}", "contract:{$personal->id}"], $this->found($this->editor, 'quokkahost'));
        $this->assertSame(["contract:{$filed->id}"], $this->found($this->editor, 'backups'));
        $this->assertSame(["contract:{$filed->id}"], $this->found($this->editor, 'KD-4711'));
        // what kind of entry it is, is searched too — and nothing of the categories there once were
        $this->assertSame(["contract:{$personal->id}"], $this->found($this->editor, 'warranty'));
        $this->assertSame(["contract:{$personal->id}"], $this->found($this->editor, 'SN-99'));
        $this->assertSame([], $this->found($this->editor, 'hosting'));
        // the admin and someone invited: the collection, never a personal contract
        $this->assertSame(["contract:{$filed->id}"], $this->found($this->owner, 'quokkahost'));
        $this->assertSame(["contract:{$filed->id}"], $this->found($this->viewer, 'quokkahost'));
        $this->assertSame([], $this->found($this->colleague, 'quokkahost'));
        $this->assertSame([], $this->found($this->outsider, 'quokkahost'));

        $hit = collect(app(SearchService::class)->search($this->editor, SearchService::queryFrom(['q' => 'backups'], $this->editor, web: true))['results'])->sole();
        $this->assertSame(
            ['Contract', 'contracts', 'Cloud server', route('contracts.show', [$this->workspace->slug, $filed->uuid]), $this->workspace->name.' · IT & subscriptions', $this->workspace->name],
            [$hit['label'], $hit['group'], $hit['title'], $hit['url'], $hit['context'], $hit['workspace']],
        );
        $mine = collect(app(SearchService::class)->search($this->editor, SearchService::queryFrom(['q' => 'mailbox'], $this->editor, web: true))['results'])->sole();
        $this->assertSame($this->workspace->name.' · Personal (private)', $mine['context']);
        // the filter group of the search page
        $only = app(SearchService::class)->search($this->editor, SearchService::queryFrom(['q' => 'quokkahost', 'type' => 'contracts'], $this->editor, web: true));
        $this->assertCount(2, $only['results']);

        // moved, shared, deleted: the index follows
        $personal->update(['collection_id' => $private->id]);
        $this->assertCount(2, $this->found($this->viewer, 'quokkahost'));
        $private->collaborators()->detach($this->viewer->id);
        $this->assertSame([], $this->found($this->viewer, 'quokkahost'));
        $filed->delete();
        $this->assertSame(["contract:{$personal->id}"], $this->found($this->editor, 'quokkahost'));

        // the account of the person who added it goes: what is in a collection stays findable for the others
        $private->update(['visibility' => 'workspace']);
        UserDeletion::delete($this->editor);
        $this->assertNull($personal->fresh()->created_by);
        $this->assertSame(["contract:{$personal->id}"], $this->found($this->colleague, 'quokkahost'));
    }

    public function test_a_personal_contract_handed_over_is_found_by_its_new_owner_only(): void
    {
        $personal = $this->contract($this->editor, null, ['name' => 'Numbat insurance']);
        $this->assertSame(["contract:{$personal->id}"], $this->found($this->editor, 'numbat'));
        $this->assertSame([], $this->found($this->owner, 'numbat'));

        $this->workspace->removeUser($this->editor);

        $this->assertSame([], $this->found($this->editor, 'numbat'));
        $this->assertSame(["contract:{$personal->id}"], $this->found($this->owner, 'numbat'));
    }

    public function test_only_the_web_app_finds_contracts_for_now(): void
    {
        $contract = $this->contract($this->editor, null, ['name' => 'Numbat lease']);
        $search = app(SearchService::class);

        // the App API, the MCP connector and the extension build their query without `web`
        $this->assertSame([], $this->found($this->editor, 'numbat', web: false));
        $this->assertSame([], $search->search($this->editor, SearchService::queryFrom(['q' => 'numbat', 'type' => 'contracts'], $this->editor))['results']);
        $this->assertSame([], $search->recent($this->editor, SearchService::queryFrom([], $this->editor))['results']);
        $this->assertNotContains('contracts', SearchTypes::externalGroups());
        $this->assertContains(SearchTypes::CONTRACT, SearchTypes::WEB_ONLY);
        $this->assertSame(["contract:{$contract->id}"], $this->found($this->editor, 'numbat'));
        // and the apps' navigation has no entry they could not open
        $this->assertContains('contracts', SidebarPreferences::NAV);
        $this->assertContains('contracts', SidebarPreferences::NAV_WEB_ONLY);
    }

    public function test_the_personal_data_export_has_the_persons_contracts(): void
    {
        Storage::fake('local');
        $collection = $this->collection($this->editor, 'private', 'Household');
        $scan = Document::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->editor->id, 'title' => 'Lease, signed']);
        $notMine = Document::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $this->colleague->id, 'title' => 'Someone else’s scan']);
        $this->contract($this->editor, $collection, [
            'name' => 'Flat', 'provider' => 'Hausverwaltung Nord', 'reference' => 'M-22', 'amount' => '950.00', 'cycle_months' => 1,
            'start_date' => '2024-05-01', 'end_date' => '2027-04-30', 'auto_renews' => true, 'notice_days' => 90,
            'reminder_amount' => 3, 'reminder_unit' => 'months', 'reminder_repeat_days' => 3, 'reminder_times' => 5, 'reminders_stopped_for' => '2027-04-30',
            'url' => 'https://portal.example/m-22', 'payment_method' => 'Standing order', 'notes' => 'Deposit: three months', 'document_id' => $scan->id,
        ]);
        $this->warranty($this->editor, null, ['name' => 'Gym bike', 'provider' => 'Decathlon', 'amount' => 399, 'start_date' => '2026-03-01', 'end_date' => '2028-03-01', 'document_id' => $notMine->id]);
        $this->contract($this->colleague, $collection, ['name' => 'Cora’s phone plan']);

        $this->actingAs($this->editor)->postJson(route('profile.data-export.store'))->assertStatus(202);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path(DataExport::latest('id')->firstOrFail()->file_path)));

        $contracts = json_decode((string) $zip->getFromName('contracts.json'), true);
        $this->assertSame(['Flat', 'Gym bike'], array_column($contracts, 'name'));
        $this->assertSame([
            'kind' => 'contract', 'name' => 'Flat', 'workspace' => $this->workspace->name, 'collection' => 'Household', 'provider' => 'Hausverwaltung Nord',
            'reference' => 'M-22', 'amount' => 950.0, 'currency' => 'EUR', 'paid_every_months' => 1, 'start_date' => '2024-05-01', 'end_date' => '2027-04-30',
            'auto_renews' => true, 'notice_days' => 90,
            'reminder' => ['first' => '3 months before', 'every_days' => 3, 'times' => 5, 'stopped_for_term_ending' => '2027-04-30'],
            'cancelled_at' => null, 'url' => 'https://portal.example/m-22',
            'payment_method' => 'Standing order', 'notes' => 'Deposit: three months', 'document' => 'Lease, signed',
        ], array_diff_key($contracts[0], ['created_at' => 1, 'updated_at' => 1]));
        $this->assertNotNull($contracts[0]['created_at']);
        // personal, and its scan is someone else's document: not named
        $this->assertSame(['warranty', null, null, 399.0, 'Decathlon', '2028-03-01', null], [$contracts[1]['kind'], $contracts[1]['collection'], $contracts[1]['document'], $contracts[1]['amount'], $contracts[1]['provider'], $contracts[1]['end_date'], $contracts[1]['reminder']]);
        $this->assertArrayNotHasKey('category', $contracts[0]);
        $this->assertSame('Household', json_decode((string) $zip->getFromName('contract_collections.json'), true)[0]['name']);
        $this->assertStringNotContainsString('phone plan', (string) $zip->getFromName('contracts.json'));
        $this->assertStringContainsString('contracts.json', (string) $zip->getFromName('README.txt'));
        $zip->close();
    }
}
