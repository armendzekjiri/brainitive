<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\BrainitiveServer;
use App\Mcp\Tools\CreateDocumentCollectionTool;
use App\Mcp\Tools\GetDocumentTool;
use App\Mcp\Tools\ListDocumentsTool;
use App\Mcp\Tools\UpdateDocumentTool;
use App\Models\Document;
use App\Models\DocumentCollection;
use App\Models\User;
use App\Support\Documents\Documents;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\Fluent\AssertableJson;
use Tests\Feature\Documents\DocumentsTestCase;
use Tests\Feature\Mcp\Concerns\ChecksOutputSchema;

/**
 * The MCP document tools (v1.56.2): an AI client reads and files what the signed-in user could on the Documents
 * page, and nothing else. Uploading and deleting stay in the app.
 */
class DocumentToolsTest extends DocumentsTestCase
{
    use ChecksOutputSchema;

    private function args(array $extra = []): array
    {
        return ['workspace' => $this->workspace->slug] + $extra;
    }

    /** @return list<string> the titles list_documents answers */
    private function titles(User $user, array $extra = []): array
    {
        $titles = [];
        BrainitiveServer::actingAs($user)->tool(ListDocumentsTool::class, $this->args($extra))->assertOk()
            ->assertStructuredContent(function (AssertableJson $json) use (&$titles) {
                $titles = array_column($json->toArray()['documents'], 'title');

                return $json->etc();
            });
        sort($titles);

        return $titles;
    }

    public function test_list_shows_only_what_the_user_may_open(): void
    {
        $private = $this->collection($this->owner, 'private', 'Tax');
        $shared = $this->collection($this->owner, 'workspace', 'Invoices');
        $this->document($this->owner, $private, ['title' => 'Tax return']);
        $this->document($this->owner, $shared, ['title' => 'Hetzner invoice', 'sender' => 'Hetzner']);
        $this->document($this->owner, null, ['title' => 'Owner inbox']);
        $this->document($this->editor, null, ['title' => 'Editor inbox']);

        $this->assertSame(['Hetzner invoice', 'Owner inbox', 'Tax return'], $this->titles($this->owner));
        // an editor: the shared collection and their own inbox — not the private collection, not another inbox
        $this->assertSame(['Editor inbox', 'Hetzner invoice'], $this->titles($this->editor));
        $this->assertSame(['Hetzner invoice'], $this->titles($this->viewer));
        $this->assertSame(['Editor inbox'], $this->titles($this->editor, ['in' => 'inbox']));
        $this->assertSame(['Hetzner invoice'], $this->titles($this->editor, ['in' => 'invoices']));
        $this->assertSame(['Hetzner invoice'], $this->titles($this->editor, ['in' => $shared->uuid]));
        $this->assertSame(['Hetzner invoice'], $this->titles($this->owner, ['q' => 'hetzner']));

        BrainitiveServer::actingAs($this->editor)->tool(ListDocumentsTool::class, $this->args())
            ->assertStructuredContent(fn (AssertableJson $j) => $j
                ->where('count', 2)->where('has_more', false)->where('inbox_documents', 1)
                ->has('collections', 1)->where('collections.0.name', 'Invoices')->where('collections.0.access', 'editor')->where('collections.0.documents', 1)
                ->etc());

        // a collection the user may not open is one that does not exist — and the answer names only theirs
        BrainitiveServer::actingAs($this->editor)->tool(ListDocumentsTool::class, $this->args(['in' => 'Tax']))
            ->assertHasErrors(['No document collection "Tax" that you can open. Collections: "Invoices".']);
        BrainitiveServer::actingAs($this->editor)->tool(ListDocumentsTool::class, $this->args(['in' => $private->uuid]))->assertHasErrors();
        BrainitiveServer::actingAs($this->outsider)->tool(ListDocumentsTool::class, $this->args())->assertHasErrors();
    }

    public function test_list_by_tag_and_in_pages(): void
    {
        $shared = $this->collection($this->owner, 'workspace');
        $first = $this->document($this->owner, $shared, ['title' => 'One']);
        $this->document($this->owner, $shared, ['title' => 'Two']);
        $this->document($this->owner, $shared, ['title' => 'Three']);
        Documents::syncTags($first, ['Tax 2026']);

        $this->assertSame(['One'], $this->titles($this->viewer, ['tag' => 'Tax 2026']));
        $this->assertSame(['One'], $this->titles($this->viewer, ['tag' => 'tax-2026']));
        BrainitiveServer::actingAs($this->viewer)->tool(ListDocumentsTool::class, $this->args(['tag' => 'Nope']))
            ->assertHasErrors(['No tag "Nope" in this workspace. Tags: Tax 2026.']);

        // newest first, two per page
        BrainitiveServer::actingAs($this->viewer)->tool(ListDocumentsTool::class, $this->args(['limit' => 2]))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('count', 2)->where('has_more', true)
                ->where('documents.0.title', 'Three')->where('documents.1.title', 'Two')->where('tags', ['Tax 2026'])->etc());
        BrainitiveServer::actingAs($this->viewer)->tool(ListDocumentsTool::class, $this->args(['limit' => 2, 'page' => 2]))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('count', 1)->where('has_more', false)
                ->where('documents.0.title', 'One')->where('documents.0.tags', ['Tax 2026'])->etc());
    }

    public function test_get_answers_the_fields_and_the_text_in_parts(): void
    {
        $shared = $this->collection($this->owner, 'workspace');
        $document = $this->document($this->owner, $shared, [
            'title' => 'Lease', 'sender' => 'Landlord', 'document_date' => '2026-03-01', 'notes' => 'Ends 2028',
            'text' => str_repeat('a', 600).str_repeat('b', 300), 'text_source' => 'ocr', 'page_count' => 3,
        ]);

        BrainitiveServer::actingAs($this->viewer)->tool(GetDocumentTool::class, $this->args(['document' => $document->uuid, 'max_chars' => 600]))->assertOk()
            ->assertStructuredContent(fn (AssertableJson $j) => $j
                ->where('title', 'Lease')->where('sender', 'Landlord')->where('document_date', '2026-03-01')->where('notes', 'Ends 2028')
                ->where('collection', 'Invoices')->where('in_inbox', false)->where('file_type', 'pdf')->where('pages', 3)
                ->where('text', str_repeat('a', 600))->where('text_chars', 900)->where('next_text_offset', 600)
                ->where('text_source', 'ocr')->where('can_update', false)
                ->where('url', route('documents.show', [$this->workspace->slug, $document->uuid]))
                ->missing('path')->missing('sha256')->etc());

        BrainitiveServer::actingAs($this->viewer)->tool(GetDocumentTool::class, $this->args(['document' => $document->uuid, 'max_chars' => 600, 'text_offset' => 600]))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('text', str_repeat('b', 300))->where('next_text_offset', 0)->etc());
    }

    public function test_get_hides_what_the_user_may_not_open(): void
    {
        $inbox = $this->document($this->owner, null, ['title' => 'Private letter', 'text' => 'secret']);
        $private = $this->document($this->owner, $this->collection($this->owner, 'private'), ['title' => 'Private too']);
        $missing = 'No document with that uuid in this workspace. Call list_documents to see the documents and their uuids.';

        foreach ([$inbox, $private] as $document) {
            BrainitiveServer::actingAs($this->editor)->tool(GetDocumentTool::class, $this->args(['document' => $document->uuid]))->assertHasErrors([$missing]);
        }
        // the same answer as for nothing at all, and for something that is no uuid
        BrainitiveServer::actingAs($this->editor)->tool(GetDocumentTool::class, $this->args(['document' => '0b0e7d0c-6a55-4a6e-9d3c-3f1d2c5b7a10']))->assertHasErrors([$missing]);
        BrainitiveServer::actingAs($this->editor)->tool(GetDocumentTool::class, $this->args(['document' => "1' or 1=1"]))->assertHasErrors([$missing]);
        // a document of another workspace, even for its own owner, is not in this one
        $elsewhere = Document::factory()->create(['created_by' => $this->outsider->id, 'workspace_id' => $this->outsider->workspaces()->first()->id]);
        BrainitiveServer::actingAs($this->owner)->tool(GetDocumentTool::class, $this->args(['document' => $elsewhere->uuid]))->assertHasErrors([$missing]);
        // workspace admins do not read another person's inbox either
        BrainitiveServer::actingAs($this->owner)->tool(GetDocumentTool::class, $this->args(['document' => $this->document($this->editor)->uuid]))->assertHasErrors([$missing]);
    }

    public function test_update_files_a_document(): void
    {
        $shared = $this->collection($this->owner, 'workspace', 'Invoices');
        $document = $this->document($this->editor, null, ['title' => 'scan 0012', 'document_date' => '2026-01-01', 'sender' => 'Old']);

        BrainitiveServer::actingAs($this->editor)->tool(UpdateDocumentTool::class, $this->args([
            'document' => $document->uuid, 'title' => 'Hetzner invoice December', 'document_date' => '2026-12-01', 'sender' => 'Hetzner',
            'notes' => 'Paid', 'tags' => ['Hosting', 'Tax 2026'], 'collection' => 'invoices',
        ]))->assertOk()->assertStructuredContent(fn (AssertableJson $j) => $j
            ->where('updated', true)->where('document.title', 'Hetzner invoice December')->where('document.document_date', '2026-12-01')
            ->where('document.collection', 'Invoices')->where('document.in_inbox', false)->where('document.tags', ['Hosting', 'Tax 2026'])
            ->where('location.type', 'document')->where('location.breadcrumb', $this->workspace->name.' / Documents / Invoices / Hetzner invoice December')
            ->where('location.url', route('documents.show', [$this->workspace->slug, $document->uuid]))->etc());

        $document->refresh();
        $this->assertSame([$shared->id, 'Hetzner', 'Paid'], [$document->collection_id, $document->sender, $document->notes]);

        // only the passed fields change; an empty string clears; [] removes the tags
        BrainitiveServer::actingAs($this->editor)->tool(UpdateDocumentTool::class, $this->args(['document' => $document->uuid, 'document_date' => '', 'sender' => '', 'tags' => []]))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('document.document_date', '')->where('document.sender', '')->where('document.tags', [])
                ->where('document.title', 'Hetzner invoice December')->etc());
        $this->assertSame('Paid', $document->refresh()->notes);

        // back to the inbox: its uploader only
        BrainitiveServer::actingAs($this->owner)->tool(UpdateDocumentTool::class, $this->args(['document' => $document->uuid, 'collection' => 'inbox']))
            ->assertHasErrors(['Only the person who uploaded a document can move it back to their inbox.']);
        BrainitiveServer::actingAs($this->editor)->tool(UpdateDocumentTool::class, $this->args(['document' => $document->uuid, 'collection' => 'inbox']))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('document.in_inbox', true)->where('location.breadcrumb', $this->workspace->name.' / Documents / Inbox / Hetzner invoice December')->etc());

        // nothing passed: nothing changes
        BrainitiveServer::actingAs($this->editor)->tool(UpdateDocumentTool::class, $this->args(['document' => $document->uuid]))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('updated', false)->etc());
    }

    public function test_update_keeps_the_rules_of_the_page(): void
    {
        $shared = $this->collection($this->owner, 'workspace', 'Invoices');
        $private = $this->collection($this->owner, 'private', 'Tax');
        $private->collaborators()->attach($this->colleague->id, ['role' => 'viewer']);
        $document = $this->document($this->owner, $shared, ['title' => 'Original']);

        // a viewer reads, never writes
        BrainitiveServer::actingAs($this->viewer)->tool(UpdateDocumentTool::class, $this->args(['document' => $document->uuid, 'title' => 'Hacked']))->assertHasErrors();
        // an editor may not move it into a collection they only read; one they cannot see does not exist
        BrainitiveServer::actingAs($this->colleague)->tool(UpdateDocumentTool::class, $this->args(['document' => $document->uuid, 'title' => 'Moved', 'collection' => 'Tax']))
            ->assertHasErrors(['This action is not allowed for your account.']);
        BrainitiveServer::actingAs($this->editor)->tool(UpdateDocumentTool::class, $this->args(['document' => $document->uuid, 'title' => 'Moved', 'collection' => 'Tax']))
            ->assertHasErrors(['No document collection "Tax" that you can open.']);
        // a bad value changes nothing, also not the valid fields sent with it
        BrainitiveServer::actingAs($this->editor)->tool(UpdateDocumentTool::class, $this->args(['document' => $document->uuid, 'title' => 'New', 'document_date' => '12/01/2026']))->assertHasErrors();
        BrainitiveServer::actingAs($this->editor)->tool(UpdateDocumentTool::class, $this->args(['document' => $document->uuid, 'title' => '']))->assertHasErrors();

        $document->refresh();
        $this->assertSame(['Original', $shared->id], [$document->title, $document->collection_id]);
    }

    public function test_create_collection_is_repeatable_by_name(): void
    {
        BrainitiveServer::actingAs($this->editor)->tool(CreateDocumentCollectionTool::class, $this->args(['name' => 'Insurance', 'description' => 'Policies']))->assertOk()
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('created', true)->where('collection.name', 'Insurance')
                ->where('collection.visibility', 'private')->where('collection.access', 'manager')->where('location.type', 'document collection')->etc());

        $collection = DocumentCollection::sole();
        $this->assertSame([$this->editor->id, 'Policies', $this->workspace->id], [$collection->created_by, $collection->description, $collection->workspace_id]);

        BrainitiveServer::actingAs($this->editor)->tool(CreateDocumentCollectionTool::class, $this->args(['name' => 'insurance', 'visibility' => 'workspace']))
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('created', false)->where('collection.uuid', $collection->uuid)->where('collection.visibility', 'private')->etc());
        $this->assertSame(1, DocumentCollection::count());

        // a viewer of the workspace adds no collections; a wrong visibility is refused
        BrainitiveServer::actingAs($this->viewer)->tool(CreateDocumentCollectionTool::class, $this->args(['name' => 'Mine']))->assertHasErrors();
        BrainitiveServer::actingAs($this->editor)->tool(CreateDocumentCollectionTool::class, $this->args(['name' => 'Public', 'visibility' => 'public']))->assertHasErrors();
        $this->assertSame(1, DocumentCollection::count());
    }

    public function test_a_collection_named_inbox_makes_the_word_ambiguous(): void
    {
        $twin = $this->collection($this->owner, 'workspace', 'Inbox');
        $document = $this->document($this->editor, $twin, ['title' => 'Shared scan']);
        $ambiguous = '"inbox" is ambiguous here: a collection is named "Inbox" too. Pass that collection\'s uuid ('.$twin->uuid.') to mean the collection.';

        // never a silent move out of the shared collection into a private inbox
        BrainitiveServer::actingAs($this->editor)->tool(UpdateDocumentTool::class, $this->args(['document' => $document->uuid, 'collection' => 'Inbox']))->assertHasErrors([$ambiguous]);
        BrainitiveServer::actingAs($this->editor)->tool(ListDocumentsTool::class, $this->args(['in' => 'inbox']))->assertHasErrors([$ambiguous]);
        $this->assertSame($twin->id, $document->refresh()->collection_id);
        $this->assertSame(['Shared scan'], $this->titles($this->editor, ['in' => $twin->uuid]));
    }

    public function test_update_trims_and_never_loads_the_text(): void
    {
        $document = $this->document($this->editor, null, ['title' => 'Old', 'sender' => 'Someone', 'notes' => 'Keep', 'text' => str_repeat('x', 5000)]);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        BrainitiveServer::actingAs($this->editor)->tool(UpdateDocumentTool::class, $this->args(['document' => $document->uuid, 'title' => '  New title  ', 'sender' => '   ', 'tags' => ['  Tax   2026 ']]))->assertOk()
            ->assertStructuredContent(fn (AssertableJson $j) => $j->where('document.title', 'New title')->where('document.sender', '')->where('document.tags', ['Tax 2026'])->etc());

        $during = $queries; // the tool's own queries: what the test reads below is not the tool's

        $document->refresh();
        $this->assertSame(['New title', null, 'Keep', 5000], [$document->title, $document->sender, $document->notes, mb_strlen($document->text)]);
        // megabytes of read text are not carried around to change a title
        $reads = array_filter($during, fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'from "documents"'));
        $this->assertNotEmpty($reads);
        foreach ($reads as $sql) {
            $this->assertStringNotContainsString('*', $sql);
            $this->assertStringNotContainsString('"text"', $sql);
        }
    }

    /** A bare document (no date, sender, notes, tags, text) and a full one: no declared string is ever null. */
    public function test_every_answer_matches_its_output_schema(): void
    {
        $shared = $this->collection($this->owner, 'workspace');
        $bare = $this->document($this->editor, null, ['page_count' => null, 'text_status' => Document::TEXT_PENDING]);
        $full = $this->document($this->owner, $shared, ['document_date' => '2026-03-01', 'sender' => 'Landlord', 'notes' => 'n', 'text' => 'hello', 'text_source' => 'pdf', 'page_count' => 2]);
        Documents::syncTags($full, ['Tax']);

        $this->assertAnswerMatchesSchema($this->editor, ListDocumentsTool::class, $this->args());
        foreach ([$bare, $full] as $document) {
            $this->assertAnswerMatchesSchema($this->editor, GetDocumentTool::class, $this->args(['document' => $document->uuid]));
            $this->assertAnswerMatchesSchema($this->editor, UpdateDocumentTool::class, $this->args(['document' => $document->uuid, 'notes' => '']));
        }
        $this->assertAnswerMatchesSchema($this->editor, CreateDocumentCollectionTool::class, $this->args(['name' => 'New']));
        $this->assertAnswerMatchesSchema($this->editor, CreateDocumentCollectionTool::class, $this->args(['name' => 'Invoices']));
    }
}
