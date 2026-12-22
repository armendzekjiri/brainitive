<?php

namespace Tests\Feature\Documents;

use App\Models\Document;
use App\Models\DocumentCollection;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * People of the documents tests (v1.56.0): the workspace owner (admin), an editor, another editor, a viewer and
 * someone from another workspace. The private disk is faked; no text program is "installed" unless a test says so.
 */
abstract class DocumentsTestCase extends TestCase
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
        Storage::fake('public');
        config(['documents.tools' => []]);

        $this->owner = User::factory()->create(['name' => 'Olga Owner']);
        $this->workspace = Workspace::factory()->create(['owner_id' => $this->owner->id]);
        $this->workspace->addUser($this->owner, 'admin');
        $this->editor = $this->member('Eddie Editor', 'editor');
        $this->colleague = $this->member('Cora Colleague', 'editor');
        $this->viewer = $this->member('Vera Viewer', 'viewer');

        $this->outsider = User::factory()->create(['name' => 'Otto Other']);
        Workspace::factory()->create(['owner_id' => $this->outsider->id])->addUser($this->outsider, 'admin');
    }

    protected function member(string $name, string $role): User
    {
        $user = User::factory()->create(['name' => $name]);
        $this->workspace->addUser($user, $role);

        return $user;
    }

    protected function collection(User $creator, string $visibility = 'private', string $name = 'Invoices'): DocumentCollection
    {
        return DocumentCollection::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $creator->id, 'name' => $name, 'visibility' => $visibility]);
    }

    protected function document(User $creator, ?DocumentCollection $collection = null, array $attributes = []): Document
    {
        return Document::factory()->create(['workspace_id' => $this->workspace->id, 'created_by' => $creator->id, 'collection_id' => $collection?->id, ...$attributes]);
    }

    /** A file the server detects as a PDF. */
    protected function pdf(string $name = 'invoice.pdf', string $body = 'hello'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n% {$body}\n%%EOF\n");
    }

    /** A real temporary file: its type is detected from the content (a fake file reports the type of its name). */
    protected function fileWith(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'doc');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    protected function upload(User $user, array $files, ?DocumentCollection $collection = null)
    {
        return $this->actingAs($user)->from(route('documents.index', $this->workspace->slug))
            ->post(route('documents.store', $this->workspace->slug), ['files' => $files, 'collection' => $collection?->uuid]);
    }
}
