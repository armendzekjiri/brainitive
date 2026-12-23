<?php

namespace Tests\Feature\Documents;

use App\Jobs\ExtractDocumentText;
use App\Models\DataExport;
use App\Models\Document;
use App\Models\DocumentTag;
use App\Models\WorkspaceUsage;
use App\Support\Admin\UserDeletion;
use App\Support\Documents\Documents;
use App\Support\Documents\ScanPdf;
use App\Support\Documents\TextReader;
use App\Support\Entitlements\ConfigEntitlements;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\WorkspaceUsageMeter;
use App\Support\Search\SearchService;
use App\Support\Search\SearchTypes;
use App\Support\Sidebar\SidebarPreferences;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use InvalidArgumentException;

/**
 * Reading the text of documents (v1.56.0) with the server's programs (faked: `Process::fake`), scans as one PDF,
 * finding documents in the global search, and the bytes a document takes of the workspace's file storage.
 */
class DocumentTextTest extends DocumentsTestCase
{
    public function test_a_pdf_with_a_text_layer_is_read_with_pdftotext(): void
    {
        config(['documents.tools' => ['pdftotext', 'pdftoppm', 'tesseract']]);
        Process::fake(['*pdftotext*' => Process::result("Invoice 2026-114\r\nTotal due: 1.200,00 EUR\x07\n\n\n\n\fSecond page of the invoice\f")]);

        $this->upload($this->editor, [$this->pdf('Invoice.pdf')]);

        $document = Document::sole();
        $this->assertSame([Document::TEXT_READY, 'pdf', 2], [$document->text_status, $document->text_source, $document->page_count]);
        // line ends normalised, the control character gone, pages apart by one empty line
        $this->assertSame("Invoice 2026-114\nTotal due: 1.200,00 EUR\n\nSecond page of the invoice", $document->text);
        Process::assertRanTimes(fn (PendingProcess $process) => is_array($process->command) && $process->command[0] === 'pdftotext' && str_ends_with($process->command[4], '.pdf'), 1);
        Process::assertDidntRun(fn (PendingProcess $process) => $process->command[0] !== 'pdftotext');
    }

    public function test_a_scanned_pdf_falls_back_to_ocr(): void
    {
        config(['documents.tools' => ['pdftotext', 'pdftoppm', 'tesseract'], 'documents.text.languages' => 'eng+deu']);
        $before = glob(sys_get_temp_dir().'/'.TextReader::TEMP_PREFIX.'*') ?: [];
        Process::fake(function (PendingProcess $process) {
            $command = $process->command;
            if ($command[0] === 'pdftoppm') {
                // what the real program does: one picture per page next to the given prefix
                file_put_contents(end($command).'-1.png', 'png');
                file_put_contents(end($command).'-2.png', 'png');

                return Process::result('');
            }

            return $command[0] === 'pdftotext' ? Process::result("  \f \f") : Process::result(str_contains($command[1], '-1.png') ? "Mahnung\n" : "Zahlbar bis 31.12.\n");
        });

        $this->upload($this->editor, [$this->pdf('scan.pdf')]);

        $document = Document::sole();
        $this->assertSame([Document::TEXT_READY, 'ocr', 2], [$document->text_status, $document->text_source, $document->page_count]);
        $this->assertSame("Mahnung\n\nZahlbar bis 31.12.", $document->text);
        Process::assertRan(fn (PendingProcess $process) => $process->command[0] === 'tesseract' && array_slice($process->command, 2) === ['stdout', '-l', 'eng+deu']);
        // the copy of the file and the rendered pages are removed again
        $this->assertSame($before, glob(sys_get_temp_dir().'/'.TextReader::TEMP_PREFIX.'*') ?: []);
    }

    public function test_without_the_programs_a_document_is_stored_but_not_read(): void
    {
        // pdftotext alone: a scan has no text layer, and nothing here can do OCR
        config(['documents.tools' => ['pdftotext']]);
        Process::fake(['*' => Process::result("\f")]);
        $this->upload($this->editor, [$this->pdf('scan.pdf'), UploadedFile::fake()->image('photo.jpg', 30, 30)]);

        $this->assertSame([Document::TEXT_UNAVAILABLE, Document::TEXT_UNAVAILABLE], Document::orderBy('id')->pluck('text_status')->all());
        $this->assertSame(['pdf' => true, 'ocr' => false, 'scanned_pdf' => false], app(TextReader::class)->abilities());
    }

    public function test_switched_off_no_program_runs_at_all(): void
    {
        config(['documents.tools' => ['pdftotext', 'pdftoppm', 'tesseract'], 'documents.text.enabled' => false]);
        Process::fake();

        $this->upload($this->editor, [$this->pdf('later.pdf')]);

        Process::assertNothingRan();
        $this->assertSame(Document::TEXT_UNAVAILABLE, Document::sole()->text_status);
        $this->assertSame(['pdf' => false, 'ocr' => false, 'scanned_pdf' => false], app(TextReader::class)->abilities());
    }

    public function test_a_picture_is_read_with_ocr_and_reading_again_is_for_people_who_may_change_it(): void
    {
        config(['documents.tools' => ['tesseract']]);
        Process::fake(['*' => Process::result('', 'cannot read', 1)]);
        $this->upload($this->editor, [UploadedFile::fake()->image('receipt.jpg', 30, 30)]);
        $document = Document::sole();
        $this->assertSame(Document::TEXT_FAILED, $document->text_status);

        Process::fake(['*' => Process::result("REWE\nSumme 12,40\n")]);
        $this->actingAs($this->colleague)->post(route('documents.reread', [$this->workspace->slug, $document->uuid]))->assertNotFound();
        $this->actingAs($this->editor)->post(route('documents.reread', [$this->workspace->slug, $document->uuid]))->assertRedirect();
        $this->assertSame([Document::TEXT_READY, 'ocr', "REWE\nSumme 12,40"], [$document->fresh()->text_status, $document->fresh()->text_source, $document->fresh()->text]);

        // nothing written on it
        Process::fake(['*' => Process::result("  \n")]);
        (new ExtractDocumentText($document->id))->handle(app(TextReader::class));
        $this->assertSame([Document::TEXT_EMPTY, null], [$document->fresh()->text_status, $document->fresh()->text]);

        // a file that vanished from the disk, and a document that is gone
        Storage::disk(Document::DISK)->delete($document->path);
        (new ExtractDocumentText($document->id))->handle(app(TextReader::class));
        $this->assertSame(Document::TEXT_FAILED, $document->fresh()->text_status);
        (new ExtractDocumentText(999999))->handle(app(TextReader::class));
    }

    public function test_scanned_pages_become_one_pdf_document(): void
    {
        $pages = [UploadedFile::fake()->image('1.jpg', 600, 800), UploadedFile::fake()->image('2.jpg', 900, 600)];

        $response = $this->actingAs($this->editor)->post(route('documents.scan', $this->workspace->slug), ['pages' => $pages, 'count' => 2, 'title' => 'Rental contract']);

        $document = Document::sole();
        $response->assertRedirect(route('documents.show', [$this->workspace->slug, $document->uuid]));
        $this->assertSame(['Rental contract', 'Rental contract.pdf', 'application/pdf', 2], [$document->title, $document->original_filename, $document->mime_type, $document->page_count]);

        $pdf = Storage::disk(Document::DISK)->get($document->path);
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertSame($document->size, strlen($pdf));
        $this->assertSame(2, substr_count($pdf, '/Type /Page '));
        $this->assertSame(2, substr_count($pdf, '/Filter /DCTDecode'));
        // portrait pages are A4 wide, landscape ones A4 long
        $this->assertStringContainsString('/MediaBox [0 0 595.28 793.71]', $pdf);
        $this->assertStringContainsString('/MediaBox [0 0 841.89 561.26]', $pdf);
        // every object starts where the cross-reference table says
        preg_match('/startxref\n(\d+)\n%%EOF/', $pdf, $start);
        $this->assertSame('xref', substr($pdf, (int) $start[1], 4));
        preg_match_all('/^(\d{10}) 00000 n $/m', substr($pdf, (int) $start[1]), $entries);
        $this->assertCount(8, $entries[1]);
        foreach ($entries[1] as $i => $offset) {
            $this->assertSame(($i + 1).' 0 obj', substr($pdf, (int) $offset, strlen(($i + 1).' 0 obj')));
        }

        // without a title it is named after the time; pictures only, as JPEG
        $this->actingAs($this->editor)->post(route('documents.scan', $this->workspace->slug), ['pages' => [$pages[0]], 'count' => 1])->assertRedirect();
        $this->assertStringStartsWith('Scan 20', Document::latest('id')->first()->title);
        $this->actingAs($this->editor)->post(route('documents.scan', $this->workspace->slug), ['pages' => [UploadedFile::fake()->image('1.png', 10, 10)], 'count' => 1])->assertSessionHasErrors('pages.0');
        $this->actingAs($this->editor)->post(route('documents.scan', $this->workspace->slug), ['pages' => [], 'count' => 0])->assertSessionHasErrors('pages');
        // the server dropped pages on the way in (PHP's max_file_uploads): no half scan is saved as if it were whole
        $this->actingAs($this->editor)->post(route('documents.scan', $this->workspace->slug), ['pages' => [$pages[0]], 'count' => 3])->assertSessionHasErrors('pages');
        $this->actingAs($this->viewer)->post(route('documents.scan', $this->workspace->slug), ['pages' => [$pages[0]], 'count' => 1])->assertForbidden();
        $this->assertSame(2, Document::count());
        $this->assertSame(20, config('documents.scan.max_pages'));

        $this->expectException(InvalidArgumentException::class);
        ScanPdf::write([$this->pdf()->getRealPath()], tempnam(sys_get_temp_dir(), 'pdf'));
    }

    public function test_search_finds_a_document_by_its_text_for_the_people_who_may_open_it(): void
    {
        $private = $this->collection($this->editor);
        $private->collaborators()->attach($this->viewer->id, ['role' => 'viewer']);
        $filed = $this->document($this->editor, $private, ['title' => 'Lease', 'text' => 'The tenant pays a deposit of three months quokka']);
        $inbox = $this->document($this->editor, null, ['title' => 'Quokka receipt', 'sender' => 'Zoo shop']);
        $filed->tags()->attach(DocumentTag::create(['workspace_id' => $this->workspace->id, 'name' => 'Wombat', 'color' => '#0E83DC']));
        $filed->touch();

        $found = fn ($user, string $words) => collect(app(SearchService::class)->search($user, SearchService::queryFrom(['q' => $words], $user, web: true))['results'])->pluck('id')->sort(fn ($a, $b) => strnatcmp($a, $b))->values()->all();

        $this->assertSame(["document:{$filed->id}", "document:{$inbox->id}"], $found($this->editor, 'quokka'));
        $this->assertSame(["document:{$filed->id}"], $found($this->editor, 'wombat'));
        $this->assertSame(["document:{$inbox->id}"], $found($this->editor, 'zoo'));
        // the admin and someone invited: the collection, never the inbox
        $this->assertSame(["document:{$filed->id}"], $found($this->owner, 'quokka'));
        $this->assertSame(["document:{$filed->id}"], $found($this->viewer, 'quokka'));
        $this->assertSame([], $found($this->colleague, 'quokka'));
        $this->assertSame([], $found($this->outsider, 'quokka'));

        $hit = collect(app(SearchService::class)->search($this->editor, SearchService::queryFrom(['q' => 'deposit'], $this->editor, web: true))['results'])->sole();
        $this->assertSame(['Document', 'documents', route('documents.show', [$this->workspace->slug, $filed->uuid]), $this->workspace->name.' · Invoices'], [$hit['label'], $hit['group'], $hit['url'], $hit['context']]);

        // moved, shared, deleted: the index follows
        $inbox->update(['collection_id' => $private->id]);
        $this->assertCount(2, $found($this->viewer, 'quokka'));
        $private->collaborators()->detach($this->viewer->id);
        $this->assertSame([], $found($this->viewer, 'quokka'));
        $filed->delete();
        $this->assertSame(["document:{$inbox->id}"], $found($this->editor, 'quokka'));

        // the uploader's account goes: what they filed stays findable for the others
        $private->update(['visibility' => 'workspace']);
        UserDeletion::delete($this->editor);
        $this->assertNull($inbox->fresh()->created_by);
        $this->assertSame(["document:{$inbox->id}"], $found($this->colleague, 'quokka'));
    }

    public function test_the_personal_data_export_has_the_persons_documents_and_their_files(): void
    {
        $collection = $this->collection($this->editor, 'private', 'Invoices');
        $this->upload($this->editor, [$this->pdf('Offer.pdf', 'offer')], $collection);
        $mine = Document::sole();
        $mine->update(['sender' => 'Stadtwerke', 'text' => 'Angebot Nr. 7', 'text_status' => Document::TEXT_READY]);
        Documents::syncTags($mine, ['Tax']);
        $this->document($this->colleague, null, ['title' => 'Someone else\'s payslip']);

        $this->actingAs($this->editor)->postJson(route('profile.data-export.store'))->assertStatus(202);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path(DataExport::latest('id')->firstOrFail()->file_path)));

        $documents = json_decode((string) $zip->getFromName('documents.json'), true);
        $this->assertCount(1, $documents);
        $this->assertSame(['Offer', 'Invoices', 'Stadtwerke', ['Tax'], 'Angebot Nr. 7'], [$documents[0]['title'], $documents[0]['collection'], $documents[0]['sender'], $documents[0]['tags'], $documents[0]['text']]);
        $this->assertStringStartsWith('%PDF-1.4', (string) $zip->getFromName($documents[0]['file']));
        $this->assertSame('Invoices', json_decode((string) $zip->getFromName('document_collections.json'), true)[0]['name']);
        $this->assertStringNotContainsString('payslip', (string) $zip->getFromName('documents.json'));
        $zip->close();
    }

    public function test_only_the_web_app_finds_documents_for_now(): void
    {
        $document = $this->document($this->editor, null, ['title' => 'Numbat letter', 'text' => 'numbat']);
        $search = app(SearchService::class);

        // the App API, the MCP connector and the extension build their query without `web`
        $this->assertSame([], $search->search($this->editor, SearchService::queryFrom(['q' => 'numbat'], $this->editor))['results']);
        $this->assertSame([], $search->search($this->editor, SearchService::queryFrom(['q' => 'numbat', 'type' => 'documents'], $this->editor))['results']);
        $this->assertSame([], $search->recent($this->editor, SearchService::queryFrom([], $this->editor))['results']);
        $this->assertNotContains('documents', SearchTypes::externalGroups());
        $this->assertContains('files', SearchTypes::externalGroups());
        $this->assertSame("document:{$document->id}", $search->search($this->editor, SearchService::queryFrom(['q' => 'numbat'], $this->editor, web: true))['results'][0]['id']);
        // and the apps' navigation has no entry they could not open
        $this->assertContains('documents', SidebarPreferences::NAV);
        $this->assertContains('documents', SidebarPreferences::NAV_WEB_ONLY);
    }

    public function test_the_list_finds_a_document_by_its_text_through_the_search_index(): void
    {
        $this->document($this->editor, null, ['title' => 'Letter', 'text' => str_repeat('lorem ', 200).'Kontoauszug vom Dezember']);
        $this->document($this->colleague, null, ['title' => 'Not mine', 'text' => 'Kontoauszug']);

        $this->actingAs($this->editor)->get(route('documents.index', [$this->workspace->slug, 'q' => 'kontoauszug']))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('documents', 1)->where('documents.0.title', 'Letter'));
        $this->assertSame([], Documents::contentMatches($this->workspace, $this->editor, 'k'));
    }

    public function test_a_reader_that_fails_or_times_out_never_throws_and_keeps_what_was_read(): void
    {
        config(['documents.tools' => ['pdftotext', 'pdftoppm', 'tesseract']]);
        // every page fails in the reader: "failed", not "nothing written on it"
        Process::fake(function (PendingProcess $process) {
            if ($process->command[0] === 'pdftoppm') {
                file_put_contents(end($process->command).'-1.png', 'png');

                return Process::result('');
            }

            return $process->command[0] === 'pdftotext' ? Process::result("\f") : Process::result('', 'no language data', 1);
        });
        $this->upload($this->editor, [$this->pdf('scan.pdf')]);
        $document = Document::sole();
        $this->assertSame(Document::TEXT_FAILED, $document->text_status);

        // a program that runs too long is a failed read, not an exception
        Process::fake(fn () => throw new \RuntimeException('The process exceeded the timeout of 120 seconds.'));
        $this->assertSame(Document::TEXT_FAILED, app(TextReader::class)->read($this->pdf()->getRealPath(), 'application/pdf')['status']);

        // reading again without success keeps the text that was read before
        $document->update(['text' => 'Read last week', 'text_status' => Document::TEXT_READY, 'text_source' => 'ocr']);
        (new ExtractDocumentText($document->id))->handle(app(TextReader::class));
        $this->assertSame(['Read last week', Document::TEXT_READY, 'ocr'], [$document->fresh()->text, $document->fresh()->text_status, $document->fresh()->text_source]);
    }

    public function test_documents_count_against_the_workspaces_file_storage(): void
    {
        $this->upload($this->editor, [$this->pdf('a.pdf', str_repeat('a', 5000))]);
        $document = Document::sole();

        $this->assertSame($document->size, app(WorkspaceUsageMeter::class)->fileBytes($this->workspace));
        $this->assertGreaterThan(5000, $document->size);

        $document->delete();
        $this->assertSame(0, app(WorkspaceUsageMeter::class)->fileBytes($this->workspace));
    }

    public function test_a_full_file_storage_refuses_uploads_and_scans(): void
    {
        $this->app->instance(Entitlements::class, new ConfigEntitlements(['enforced' => true, 'file_bytes' => 10 * 1024]));
        WorkspaceUsage::create(['workspace_id' => $this->workspace->id, 'file_bytes' => 10 * 1024 - 100]);

        $this->upload($this->editor, [$this->pdf('big.pdf', str_repeat('x', 5000))])->assertSessionHas('limit_reached', fn ($payload) => $payload['kind'] === 'files');
        $this->actingAs($this->editor)->post(route('documents.scan', $this->workspace->slug), ['pages' => [UploadedFile::fake()->image('1.jpg', 400, 600)], 'count' => 1])
            ->assertSessionHas('limit_reached');
        $this->assertSame(0, Document::count());
        $this->assertSame([], Storage::disk(Document::DISK)->allFiles());

        // a deleted document gives its bytes back, and a small one fits again
        WorkspaceUsage::where('workspace_id', $this->workspace->id)->update(['file_bytes' => 0]);
        $this->upload($this->editor, [$this->pdf('small.pdf')])->assertSessionHasNoErrors();
        $document = Document::sole();
        $this->assertSame($document->size, (int) WorkspaceUsage::where('workspace_id', $this->workspace->id)->value('file_bytes'));
        $document->delete();
        $this->assertSame(0, (int) WorkspaceUsage::where('workspace_id', $this->workspace->id)->value('file_bytes'));
    }
}
