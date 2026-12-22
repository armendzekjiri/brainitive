<?php

namespace Tests\Feature\Documents;

use App\Models\Document;
use App\Models\DocumentCollection;
use App\Models\DocumentTag;
use App\Models\Workspace;
use App\Support\Admin\UserDeletion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/** The paperless archive (v1.56.0): uploads, the private inbox, collections and who sees what, tags, deleting. */
class DocumentsTest extends DocumentsTestCase
{
    public function test_an_upload_lands_in_the_uploaders_inbox_on_the_private_disk(): void
    {
        $this->upload($this->editor, [$this->pdf('Invoice_March.pdf')])->assertRedirect()->assertSessionHas('success', '“Invoice March” added');

        $document = Document::sole();
        $this->assertSame('Invoice March', $document->title);
        $this->assertSame('Invoice_March.pdf', $document->original_filename);
        $this->assertSame('application/pdf', $document->mime_type);
        $this->assertNull($document->collection_id);
        $this->assertSame($this->editor->id, $document->created_by);
        $this->assertSame(64, strlen($document->getAttribute('sha256')));
        // a random name under the workspace's folder, with the extension of the detected type
        $this->assertMatchesRegularExpression('#^documents/'.$this->workspace->id.'/[0-9a-f-]{36}\.pdf$#', $document->path);
        Storage::disk(Document::DISK)->assertExists($document->path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        // no text program on this server
        $this->assertSame(Document::TEXT_UNAVAILABLE, $document->text_status);
    }

    public function test_the_type_comes_from_the_content_and_other_files_are_refused(): void
    {
        // a PDF named .jpg is stored as a PDF
        $this->upload($this->editor, [$this->fileWith('holiday.jpg', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n")])->assertSessionHasNoErrors();
        $this->assertStringEndsWith('.pdf', Document::sole()->path);

        $this->upload($this->editor, [$this->fileWith('page.pdf', '<html><script>alert(1)</script></html>')])
            ->assertSessionHasErrors('files.0');
        $this->upload($this->editor, [$this->fileWith('run.pdf', "#!/bin/sh\necho hi\n")])->assertSessionHasErrors('files.0');
        $this->upload($this->editor, [$this->fileWith('drawing.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])->assertSessionHasErrors('files.0');
        $this->upload($this->editor, [])->assertSessionHasErrors('files');
        $this->assertSame(1, Document::count());

        $this->upload($this->editor, [UploadedFile::fake()->image('photo.png', 40, 40)])->assertSessionHasNoErrors();
        $this->assertSame('image/png', Document::latest('id')->first()->mime_type);
    }

    public function test_viewers_and_outsiders_cannot_upload(): void
    {
        $this->upload($this->viewer, [$this->pdf()])->assertForbidden();
        $this->upload($this->outsider, [$this->pdf()])->assertForbidden();
        $this->post(route('logout'));
        $this->post(route('documents.store', $this->workspace->slug), ['files' => [$this->pdf()]])->assertRedirect(route('login'));
        $this->assertSame(0, Document::count());
    }

    public function test_an_inbox_is_private_even_from_the_workspace_admin(): void
    {
        $document = $this->document($this->editor, null, ['title' => 'Payslip']);

        $this->actingAs($this->editor)->get(route('documents.show', [$this->workspace->slug, $document->uuid]))->assertOk();
        foreach ([$this->owner, $this->colleague, $this->viewer] as $other) {
            $this->actingAs($other)->get(route('documents.show', [$this->workspace->slug, $document->uuid]))->assertNotFound();
            $this->actingAs($other)->get(route('documents.file', [$this->workspace->slug, $document->uuid]))->assertNotFound();
            $this->actingAs($other)->put(route('documents.update', [$this->workspace->slug, $document->uuid]), ['title' => 'x'])->assertNotFound();
            $this->actingAs($other)->delete(route('documents.destroy', [$this->workspace->slug, $document->uuid]))->assertNotFound();
            $this->actingAs($other)->get(route('documents.index', $this->workspace->slug))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('documents', [])->where('counts.all', 0));
        }
        $this->actingAs($this->outsider)->get(route('documents.show', [$this->workspace->slug, $document->uuid]))->assertForbidden();
        $this->assertSame('Payslip', $document->fresh()->title);
    }

    public function test_a_private_collection_is_for_its_creator_the_invited_and_admins(): void
    {
        $collection = $this->collection($this->editor);
        $document = $this->document($this->editor, $collection, ['title' => 'Contract']);
        $collection->collaborators()->attach($this->viewer->id, ['role' => 'viewer']);
        $show = fn () => route('documents.show', [$this->workspace->slug, $document->uuid]);
        $update = fn () => route('documents.update', [$this->workspace->slug, $document->uuid]);

        // creator and workspace admin manage it
        foreach ([$this->editor, $this->owner] as $manager) {
            $this->actingAs($manager)->get($show())->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.update', true)->where('can.delete', true));
            $this->actingAs($manager)->put(route('documents.collections.update', [$this->workspace->slug, $collection->uuid]), ['name' => 'Invoices', 'visibility' => 'private'])->assertRedirect();
        }
        // invited as viewer: reads, changes nothing
        $this->actingAs($this->viewer)->get($show())->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.update', false));
        $this->actingAs($this->viewer)->put($update(), ['title' => 'Mine now'])->assertForbidden();
        $this->actingAs($this->viewer)->delete(route('documents.destroy', [$this->workspace->slug, $document->uuid]))->assertForbidden();
        $this->upload($this->viewer, [$this->pdf()], $collection)->assertForbidden();
        $this->actingAs($this->viewer)->put(route('documents.collections.update', [$this->workspace->slug, $collection->uuid]), ['name' => 'x', 'visibility' => 'workspace'])->assertForbidden();
        // not invited: it does not exist
        $this->actingAs($this->colleague)->get($show())->assertNotFound();
        $this->actingAs($this->colleague)->get(route('documents.index', [$this->workspace->slug, 'in' => $collection->uuid]))->assertNotFound();
        $this->upload($this->colleague, [$this->pdf()], $collection)->assertNotFound();
        $this->actingAs($this->colleague)->get(route('documents.index', $this->workspace->slug))
            ->assertInertia(fn (Assert $page) => $page->where('collections', [])->where('documents', []));

        // invited as editor: adds and changes documents, but does not manage the collection
        $collection->collaborators()->attach($this->colleague->id, ['role' => 'editor']);
        $this->actingAs($this->colleague)->put($update(), ['title' => 'Contract 2026'])->assertRedirect();
        $this->upload($this->colleague, [$this->pdf('addendum.pdf')], $collection)->assertSessionHasNoErrors();
        $this->assertSame(2, $collection->documents()->count());
        $this->actingAs($this->colleague)->delete(route('documents.collections.destroy', [$this->workspace->slug, $collection->uuid]))->assertForbidden();
        $this->assertSame('Contract 2026', $document->fresh()->title);
    }

    public function test_a_workspace_collection_is_read_by_everyone_and_changed_by_editors(): void
    {
        $collection = $this->collection($this->editor, 'workspace', 'Handbook');
        $document = $this->document($this->editor, $collection);

        $this->actingAs($this->viewer)->get(route('documents.index', [$this->workspace->slug, 'in' => $collection->uuid]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('documents', 1)->where('collections.0.access', 'viewer')->where('can.upload', false)->where('people', null));
        $this->actingAs($this->viewer)->put(route('documents.update', [$this->workspace->slug, $document->uuid]), ['title' => 'x'])->assertForbidden();
        $this->actingAs($this->colleague)->put(route('documents.update', [$this->workspace->slug, $document->uuid]), ['title' => 'Handbook v2'])->assertRedirect();
        $this->actingAs($this->colleague)->get(route('documents.index', [$this->workspace->slug, 'in' => $collection->uuid]))
            ->assertInertia(fn (Assert $page) => $page->where('collections.0.access', 'editor')->where('can.upload', true));
        $this->actingAs($this->outsider)->get(route('documents.index', $this->workspace->slug))->assertForbidden();
    }

    public function test_the_file_is_served_only_to_people_who_may_open_the_document(): void
    {
        $this->upload($this->editor, [$this->pdf('Offer.pdf')]);
        $document = Document::sole();
        $url = route('documents.file', [$this->workspace->slug, $document->uuid]);

        $inline = $this->actingAs($this->editor)->get($url)->assertOk();
        $this->assertSame('application/pdf', $inline->headers->get('Content-Type'));
        $this->assertSame('nosniff', $inline->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $inline->headers->get('Cache-Control'));
        $this->assertStringStartsWith('inline', (string) $inline->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-1.4', $inline->streamedContent());

        $download = $this->actingAs($this->editor)->get($url.'?download=1')->assertOk();
        $this->assertStringContainsString('attachment; filename=Offer.pdf', (string) $download->headers->get('Content-Disposition'));

        $this->actingAs($this->colleague)->get($url)->assertNotFound();
        $this->post(route('logout'));
        $this->get($url)->assertRedirect(route('login'));
        // and there is no public address for it (the private disk answers only signed links, which nothing here makes)
        $this->get('/storage/'.$document->path)->assertForbidden();
    }

    public function test_a_document_from_another_workspace_is_not_found_under_this_one(): void
    {
        $other = $this->outsider->ownedWorkspaces()->first();
        $foreign = Document::factory()->create(['workspace_id' => $other->id, 'created_by' => $this->outsider->id]);
        $foreignCollection = DocumentCollection::factory()->create(['workspace_id' => $other->id, 'created_by' => $this->outsider->id]);
        $other->addUser($this->editor, 'editor');

        $this->actingAs($this->outsider)->get(route('documents.show', [$this->workspace->slug, $foreign->uuid]))->assertForbidden();
        $this->workspace->addUser($this->outsider, 'editor');
        $this->actingAs($this->outsider)->get(route('documents.show', [$this->workspace->slug, $foreign->uuid]))->assertNotFound();
        // a collection of another workspace is no target, even one the user could open there
        $foreignCollection->update(['visibility' => 'workspace']);
        $this->upload($this->editor, [$this->pdf()], $foreignCollection)->assertNotFound();
        $mine = $this->document($this->editor);
        $this->actingAs($this->editor)->put(route('documents.update', [$this->workspace->slug, $mine->uuid]), ['collection' => $foreignCollection->uuid])->assertNotFound();
        $this->assertNull($mine->fresh()->collection_id);
    }

    public function test_filing_a_document_details_and_tags(): void
    {
        $document = $this->document($this->editor, null, ['title' => 'Scan 12']);
        $collection = $this->collection($this->editor);
        $update = route('documents.update', [$this->workspace->slug, $document->uuid]);

        $this->actingAs($this->editor)->put($update, [
            'title' => 'Electricity bill', 'document_date' => '2026-11-30', 'sender' => 'Stadtwerke', 'notes' => 'Paid by transfer',
            'collection' => $collection->uuid, 'tags' => ['Tax 2026', ' paid ', 'tax-2026', ''],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $document->refresh();
        $this->assertSame(['Electricity bill', '2026-11-30', 'Stadtwerke', 'Paid by transfer', $collection->id], [$document->title, $document->document_date->format('Y-m-d'), $document->sender, $document->notes, $document->collection_id]);
        // the same tag twice (by slug) is one tag
        $this->assertEqualsCanonicalizing(['paid', 'Tax 2026'], $document->tags->pluck('name')->all());
        $this->assertSame(2, DocumentTag::where('workspace_id', $this->workspace->id)->count());

        // one field at a time: nothing else changes
        $this->actingAs($this->editor)->put($update, ['sender' => null])->assertRedirect();
        $this->actingAs($this->editor)->put($update, ['tags' => ['paid']])->assertRedirect();
        $document->refresh();
        $this->assertSame(['Electricity bill', null, $collection->id, ['paid']], [$document->title, $document->sender, $document->collection_id, $document->tags->pluck('name')->all()]);

        $this->actingAs($this->editor)->put($update, ['title' => '', 'document_date' => '30.11.2026'])->assertSessionHasErrors(['title', 'document_date']);

        // back to the inbox: only its uploader has one for it
        $collection->collaborators()->attach($this->colleague->id, ['role' => 'editor']);
        $this->actingAs($this->colleague)->put($update, ['collection' => null])->assertForbidden();
        $this->actingAs($this->editor)->put($update, ['collection' => null])->assertRedirect();
        $this->assertNull($document->fresh()->collection_id);
    }

    public function test_the_list_filters_by_place_tag_and_words(): void
    {
        $collection = $this->collection($this->editor);
        $bill = $this->document($this->editor, $collection, ['title' => 'Electricity bill', 'sender' => 'Stadtwerke', 'text' => 'Kilowatt hours 4200']);
        $payslip = $this->document($this->editor, null, ['title' => 'Payslip', 'text' => 'Net salary']);
        $bill->tags()->attach(DocumentTag::create(['workspace_id' => $this->workspace->id, 'name' => 'Tax', 'color' => '#0E83DC']));
        $titles = fn (array $query) => collect($this->actingAs($this->editor)->get(route('documents.index', [$this->workspace->slug, ...$query]))->assertOk()->viewData('page')['props']['documents'])->pluck('title')->all();

        $this->assertSame(['Payslip', 'Electricity bill'], $titles([]));
        $this->assertSame(['Payslip'], $titles(['in' => 'inbox']));
        $this->assertSame(['Electricity bill'], $titles(['in' => $collection->uuid]));
        $this->assertSame(['Electricity bill'], $titles(['tag' => 'tax']));
        $this->assertSame(['Electricity bill'], $titles(['q' => 'KILOWATT']));
        $this->assertSame(['Electricity bill'], $titles(['q' => 'stadtwerke']));
        $this->assertSame([], $titles(['q' => '100%']));

        $this->actingAs($this->editor)->get(route('documents.index', $this->workspace->slug))->assertInertia(fn (Assert $page) => $page
            ->where('counts', ['inbox' => 1, 'all' => 2])
            ->where('collections.0.documents_count', 1)
            ->where('tags.0.documents_count', 1)
            // never the path, the hash or the full text
            ->missing('documents.0.path')->missing('documents.0.sha256')->missing('documents.0.text'));
        // tag counts only count what the reader may open
        $this->actingAs($this->colleague)->get(route('documents.index', $this->workspace->slug))->assertInertia(fn (Assert $page) => $page->where('tags.0.documents_count', 0));
    }

    public function test_deleting_removes_the_file_and_a_collection_takes_its_documents_along(): void
    {
        $collection = $this->collection($this->editor);
        $this->upload($this->editor, [$this->pdf('a.pdf', 'a'), $this->pdf('b.pdf', 'b')], $collection)->assertSessionHas('success', '2 documents added');
        $this->upload($this->editor, [$this->pdf('c.pdf', 'c')]);
        [$a, $b, $c] = Document::orderBy('id')->get()->all();

        $this->actingAs($this->editor)->delete(route('documents.destroy', [$this->workspace->slug, $a->uuid]))
            ->assertRedirect(route('documents.index', [$this->workspace->slug, 'in' => $collection->uuid]));
        Storage::disk(Document::DISK)->assertMissing($a->path);
        Storage::disk(Document::DISK)->assertExists($b->path);

        $this->actingAs($this->colleague)->delete(route('documents.collections.destroy', [$this->workspace->slug, $collection->uuid]))->assertNotFound();
        $this->actingAs($this->editor)->delete(route('documents.collections.destroy', [$this->workspace->slug, $collection->uuid]))->assertRedirect();
        $this->assertSame([$c->id], Document::pluck('id')->all());
        $this->assertSame(0, DocumentCollection::count());
        Storage::disk(Document::DISK)->assertMissing($b->path);
        Storage::disk(Document::DISK)->assertExists($c->path);
    }

    public function test_the_same_file_twice_is_stored_and_named_in_the_message(): void
    {
        $this->upload($this->editor, [$this->pdf('first.pdf', 'same')]);
        $this->upload($this->editor, [$this->pdf('second.pdf', 'same')])->assertSessionHas('success', '“second” added. Already here before: second');
        // someone else's private copy is not given away
        $this->upload($this->colleague, [$this->pdf('third.pdf', 'same')])->assertSessionHas('success', '“third” added');
        $this->assertSame(3, Document::count());
    }

    public function test_collections_are_created_shared_and_people_invited(): void
    {
        $this->actingAs($this->viewer)->post(route('documents.collections.store', $this->workspace->slug), ['name' => 'Nope', 'visibility' => 'private'])->assertForbidden();
        $this->actingAs($this->editor)->post(route('documents.collections.store', $this->workspace->slug), ['name' => 'Contracts', 'visibility' => 'secret'])->assertSessionHasErrors('visibility');
        $this->actingAs($this->editor)->post(route('documents.collections.store', $this->workspace->slug), ['name' => 'Contracts', 'visibility' => 'private', 'color' => '#7C3AED']);
        $this->actingAs($this->colleague)->post(route('documents.collections.store', $this->workspace->slug), ['name' => 'Contracts', 'visibility' => 'private']);
        // two people may have a collection of the same name
        [$first, $second] = DocumentCollection::orderBy('id')->get()->all();
        $this->assertSame(['Contracts', 'Contracts', '#7C3AED'], [$first->name, $second->name, $first->color]);

        $people = route('documents.collections.people.store', [$this->workspace->slug, $first->uuid]);
        $this->actingAs($this->editor)->post($people, ['user_id' => $this->outsider->id, 'role' => 'viewer'])->assertSessionHasErrors('user_id');
        $this->actingAs($this->editor)->post($people, ['user_id' => $this->viewer->id, 'role' => 'owner'])->assertSessionHasErrors('role');
        $this->actingAs($this->editor)->post($people, ['user_id' => $this->viewer->id, 'role' => 'viewer'])->assertRedirect();
        $this->actingAs($this->viewer)->post($people, ['user_id' => $this->colleague->id, 'role' => 'editor'])->assertForbidden();

        $this->actingAs($this->editor)->get(route('documents.index', [$this->workspace->slug, 'in' => $first->uuid]))->assertInertia(fn (Assert $page) => $page
            ->where('people.0.name', 'Vera Viewer')->where('people.0.role', 'viewer')->has('members', 4));
        // someone invited sees the collection, not who else is in it
        $this->actingAs($this->viewer)->get(route('documents.index', [$this->workspace->slug, 'in' => $first->uuid]))->assertInertia(fn (Assert $page) => $page->where('people', null)->where('members', null));

        $person = route('documents.collections.people.update', [$this->workspace->slug, $first->uuid, $this->viewer->id]);
        $this->actingAs($this->editor)->put($person, ['role' => 'editor'])->assertRedirect();
        $this->assertSame('editor', $first->collaborators()->first()->pivot->role);
        // only the people who manage the collection change who is in it
        foreach ([$this->viewer, $this->colleague] as $other) {
            $this->actingAs($other)->put($person, ['role' => 'viewer'])->assertStatus($other->is($this->viewer) ? 403 : 404);
            $this->actingAs($other)->delete($person)->assertStatus($other->is($this->viewer) ? 403 : 404);
        }
        $this->assertSame('editor', $first->collaborators()->first()->pivot->role);
        $this->actingAs($this->editor)->delete($person)->assertRedirect();
        $this->assertSame(0, $first->collaborators()->count());
        $this->actingAs($this->viewer)->get(route('documents.index', [$this->workspace->slug, 'in' => $first->uuid]))->assertNotFound();
    }

    public function test_tags_are_renamed_and_deleted_by_editors(): void
    {
        $document = $this->document($this->editor);
        $this->actingAs($this->editor)->put(route('documents.update', [$this->workspace->slug, $document->uuid]), ['tags' => ['Tax', 'Paid']]);
        $tax = DocumentTag::where('slug', 'tax')->sole();

        $this->actingAs($this->viewer)->put(route('documents.tags.update', [$this->workspace->slug, $tax->id]), ['name' => 'x', 'color' => '#000000'])->assertForbidden();
        $this->actingAs($this->colleague)->put(route('documents.tags.update', [$this->workspace->slug, $tax->id]), ['name' => 'Paid', 'color' => '#000000'])->assertSessionHasErrors('name');
        $this->actingAs($this->colleague)->put(route('documents.tags.update', [$this->workspace->slug, $tax->id]), ['name' => 'Taxes 2026', 'color' => '#DC2626'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['Taxes 2026', 'taxes-2026', '#DC2626'], [$tax->fresh()->name, $tax->fresh()->slug, $tax->fresh()->color]);

        $this->actingAs($this->outsider)->delete(route('documents.tags.destroy', [$this->workspace->slug, $tax->id]))->assertForbidden();
        $this->actingAs($this->colleague)->delete(route('documents.tags.destroy', [$this->workspace->slug, $tax->id]))->assertRedirect();
        $this->assertSame(['Paid'], $document->fresh()->tags->pluck('name')->all());
    }

    public function test_tag_names_without_latin_letters_and_with_symbols_stay_one_tag_each(): void
    {
        $document = $this->document($this->editor);
        $update = route('documents.update', [$this->workspace->slug, $document->uuid]);

        foreach (range(1, 3) as $ignored) {
            $this->actingAs($this->editor)->put($update, ['tags' => ['請求書', '🔥', 'C++', 'C#', 'C']])->assertSessionHasNoErrors();
        }

        $this->assertEqualsCanonicalizing(['請求書', '🔥', 'C++', 'C#', 'C'], DocumentTag::where('workspace_id', $this->workspace->id)->pluck('name')->all());
        $this->assertCount(5, $document->fresh()->tags);
        $this->assertSame('c', DocumentTag::where('name', 'C')->sole()->slug);
    }

    public function test_urls_that_name_no_record_are_not_found(): void
    {
        $this->actingAs($this->editor)->get(route('documents.show', [$this->workspace->slug, 'not-a-uuid']))->assertNotFound();
        $this->actingAs($this->editor)->get(route('documents.file', [$this->workspace->slug, 'abc']))->assertNotFound();
        $this->actingAs($this->editor)->delete(route('documents.collections.destroy', [$this->workspace->slug, 'abc']))->assertNotFound();
        $this->actingAs($this->editor)->delete(route('documents.tags.destroy', [$this->workspace->slug, 'abc']))->assertNotFound();
        $this->actingAs($this->editor)->get(route('documents.index', [$this->workspace->slug, 'in' => 'abc']))->assertNotFound();
        // arrays where words are expected are no filter, not an error
        $this->actingAs($this->editor)->get(route('documents.index', $this->workspace->slug).'?q[]=x&tag[]=y&in[]=z')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters', ['in' => '', 'tag' => '', 'q' => '']));
    }

    public function test_an_account_deleted_with_its_own_workspace_takes_the_document_files_along(): void
    {
        $solo = Workspace::factory()->create(['owner_id' => $this->outsider->id]);
        $solo->addUser($this->outsider, 'admin');
        $this->actingAs($this->outsider)->post(route('documents.store', $solo->slug), ['files' => [$this->pdf('theirs.pdf', 'theirs')]])->assertSessionHasNoErrors();
        $this->upload($this->editor, [$this->pdf('ours.pdf', 'ours')]);
        [$theirs, $ours] = [Document::where('workspace_id', $solo->id)->sole(), Document::where('workspace_id', $this->workspace->id)->sole()];
        Storage::disk(Document::DISK)->assertExists($theirs->path);

        UserDeletion::delete($this->outsider);

        // the database deleted the workspace and its rows; the files of exactly that workspace are gone
        $this->assertNull(Document::find($theirs->id));
        Storage::disk(Document::DISK)->assertMissing($theirs->path);
        Storage::disk(Document::DISK)->assertExists($ours->path);
    }

    public function test_what_only_a_leaving_member_could_open_goes_to_the_workspace_owner(): void
    {
        $private = $this->collection($this->editor);
        $filed = $this->document($this->editor, $private);
        $inbox = $this->document($this->editor);
        $invited = $this->collection($this->colleague, 'private', 'Team');
        $invited->collaborators()->attach($this->editor->id, ['role' => 'editor']);
        // the owner was invited to what becomes theirs: no longer listed as a guest of their own collection
        $private->collaborators()->attach($this->owner->id, ['role' => 'viewer']);

        $this->workspace->removeUser($this->editor);

        $this->assertSame(0, $private->collaborators()->count());

        $this->assertSame($this->owner->id, $private->fresh()->created_by);
        $this->assertSame($this->owner->id, $inbox->fresh()->created_by);
        $this->assertSame($this->editor->id, $filed->fresh()->created_by);
        $this->assertSame(0, $invited->collaborators()->count());
        $this->actingAs($this->editor)->get(route('documents.show', [$this->workspace->slug, $inbox->uuid]))->assertForbidden();
        $this->actingAs($this->owner)->get(route('documents.show', [$this->workspace->slug, $inbox->uuid]))->assertOk();

        // a deleted account: the same hand-over, and filed documents stay (without an uploader)
        $mine = $this->document($this->colleague);
        $theirs = $this->document($this->colleague, $invited);
        UserDeletion::delete($this->colleague);
        $this->assertSame($this->owner->id, $mine->fresh()->created_by);
        $this->assertSame($this->owner->id, $invited->fresh()->created_by);
        $this->assertNull($theirs->fresh()->created_by);
    }
}
