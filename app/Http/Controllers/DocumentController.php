<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentCollection;
use App\Models\DocumentTag;
use App\Models\User;
use App\Models\Workspace;
use App\Policies\DocumentCollectionPolicy;
use App\Support\Documents\Documents;
use App\Support\Documents\TextReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Documents (v1.56.0): the paperless archive of a workspace — upload or scan, sort into collections, tag,
 * find by content. Files are private: only `file()` serves them, after the view policy.
 */
class DocumentController extends Controller
{
    private const PER_PAGE = 60;

    /** Characters of the read text the document page gets. */
    private const TEXT_SHOWN = 60000;

    public function index(Request $request, Workspace $workspace, TextReader $reader): Response
    {
        $this->authorize('view', $workspace);
        $user = $request->user();

        $collections = $workspace->documentCollections()->visibleTo($user)->with('creator:id,name')->get();
        $access = self::accessMap($workspace, $user, $collections);

        // strings only: `?q[]=x` is no search
        $text = fn (string $key) => is_string($value = $request->query($key)) ? trim($value) : '';
        $in = $text('in');
        $active = null;
        if ($in !== '' && $in !== 'inbox') {
            $active = $collections->firstWhere('uuid', strtolower($in));
            abort_if($active === null, 404);
        }
        $filters = ['in' => $in, 'tag' => $text('tag'), 'q' => mb_substr($text('q'), 0, 200)];

        $documents = Documents::listed($workspace, $user, $filters, $active, Documents::contentMatches($workspace, $user, $filters['q']))
            ->with(['collection:id,uuid,name,color,visibility', 'tags', 'creator:id,name'])
            ->latest('id')
            ->simplePaginate(self::PER_PAGE)
            ->withQueryString();

        $visible = fn () => Document::query()->where('workspace_id', $workspace->id)->visibleTo($user);
        $counts = $visible()->whereNotNull('collection_id')->selectRaw('collection_id, count(*) as n')->groupBy('collection_id')->pluck('n', 'collection_id');
        $inbox = Document::query()->where('workspace_id', $workspace->id)->whereNull('collection_id')->where('created_by', $user->id)->count();

        // one grouped query for every tag's count (only documents the reader may open), not a subquery per tag
        $tagCounts = $visible()->join('document_document_tag as dt', 'dt.document_id', '=', 'documents.id')
            ->selectRaw('dt.document_tag_id, count(*) as n')->groupBy('dt.document_tag_id')->pluck('n', 'document_tag_id');
        $tags = DocumentTag::query()->where('workspace_id', $workspace->id)->orderBy('name')->get();

        $canCreate = $user->can('create', [DocumentCollection::class, $workspace]);
        $manages = $active !== null && ($access[$active->id] ?? null) === 'manager';

        return Inertia::render('Documents/Index', [
            'workspace' => $workspace->only(['id', 'name', 'slug']),
            'filters' => $filters,
            'documents' => collect($documents->items())->map(fn (Document $d) => Documents::present($d))->all(),
            'pagination' => ['next' => $documents->nextPageUrl(), 'prev' => $documents->previousPageUrl()],
            'collections' => $collections->map(fn (DocumentCollection $c) => self::presentCollection($c, $access[$c->id] ?? 'viewer', (int) ($counts[$c->id] ?? 0)))->values(),
            'tags' => $tags->map(fn (DocumentTag $t) => ['id' => $t->id, 'name' => $t->name, 'slug' => $t->slug, 'color' => $t->color, 'documents_count' => (int) ($tagCounts[$t->id] ?? 0)])->values(),
            'counts' => ['inbox' => $inbox, 'all' => $inbox + (int) $counts->sum()],
            // who is invited, and who could be: only for the people who manage the open collection
            'people' => $manages ? $active->collaborators()->orderBy('name')->get(['users.id', 'users.name', 'users.email'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->pivot->role])->values() : null,
            'members' => $manages ? $workspace->users()->orderBy('name')->get(['users.id', 'users.name', 'users.email'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email])->values() : null,
            'can' => [
                'create' => $canCreate,
                // into the open collection, or else into one's own inbox
                'upload' => $active !== null ? in_array($access[$active->id] ?? null, ['manager', 'editor'], true) : $canCreate,
                'manageTags' => $canCreate,
            ],
            'reading' => $reader->abilities(),
            'limits' => ['uploadKb' => (int) config('documents.max_upload_kb'), 'scanPages' => (int) config('documents.scan.max_pages')],
        ]);
    }

    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        $this->authorize('view', $workspace);
        $data = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => Documents::fileRules(),
            'collection' => ['nullable', 'uuid'],
        ], ['files.*.mimetypes' => 'Only PDF files and pictures (JPEG, PNG, WebP) can be stored.']);
        $collection = $this->target($request, $workspace, $data['collection'] ?? null);

        $stored = [];
        foreach ($request->file('files') as $file) {
            $stored[] = Documents::store($workspace, $request->user(), $file, $collection);
        }

        $twins = array_filter(array_map(fn (Document $d) => Documents::hasTwin($d, $request->user()) ? $d->title : null, $stored));
        $message = count($stored) === 1 ? '“'.$stored[0]->title.'” added' : count($stored).' documents added';
        if ($twins !== []) {
            $message .= '. Already here before: '.implode(', ', array_slice($twins, 0, 3)).(count($twins) > 3 ? ' …' : '');
        }

        return back()->with('success', $message);
    }

    /** "Scan pages": pictures of the pages, in order, become one PDF document. */
    public function scan(Request $request, Workspace $workspace): RedirectResponse
    {
        $this->authorize('view', $workspace);
        $data = $request->validate([
            'pages' => ['required', 'array', 'min:1', 'max:'.(int) config('documents.scan.max_pages')],
            'pages.*' => Documents::pageRules(),
            // how many pages the browser sent: PHP silently drops files beyond its `max_file_uploads`
            'count' => ['required', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:250'],
            'collection' => ['nullable', 'uuid'],
        ]);
        if ((int) $data['count'] !== count($request->file('pages'))) {
            return back()->withErrors(['pages' => 'Not every page arrived at the server. Save the scan in smaller parts.']);
        }
        $collection = $this->target($request, $workspace, $data['collection'] ?? null);

        try {
            $document = Documents::storeScan($workspace, $request->user(), array_values($request->file('pages')), $data['title'] ?? null, $collection);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['pages' => $e->getMessage()]);
        }

        return redirect()->route('documents.show', [$workspace->slug, $document->uuid])->with('success', 'Scan saved');
    }

    public function show(Request $request, Workspace $workspace, Document $document): Response
    {
        $this->visible($request, $workspace, $document);
        $user = $request->user();
        $document->load(['collection:id,uuid,name,color,visibility,workspace_id,created_by', 'tags', 'creator:id,name']);

        $collections = $workspace->documentCollections()->visibleTo($user)->get();
        $access = self::accessMap($workspace, $user, $collections);
        $text = (string) $document->text;

        return Inertia::render('Documents/Show', [
            'workspace' => $workspace->only(['id', 'name', 'slug']),
            'document' => [
                ...Documents::present($document),
                'notes' => $document->notes,
                'text' => mb_substr($text, 0, self::TEXT_SHOWN),
                'text_truncated' => mb_strlen($text) > self::TEXT_SHOWN,
                'text_source' => $document->text_source,
                'file_url' => route('documents.file', [$workspace->slug, $document->uuid]),
                'download_url' => route('documents.file', [$workspace->slug, $document->uuid, 'download' => 1]),
            ],
            // where it may be moved to
            'collections' => $collections
                ->filter(fn (DocumentCollection $c) => in_array($access[$c->id] ?? null, ['manager', 'editor'], true))
                ->map(fn (DocumentCollection $c) => ['uuid' => $c->uuid, 'name' => $c->name, 'color' => $c->color, 'visibility' => $c->visibility])->values(),
            'tags' => DocumentTag::query()->where('workspace_id', $workspace->id)->orderBy('name')->get(['id', 'name', 'slug', 'color']),
            'can' => [
                'update' => $user->can('update', $document),
                'delete' => $user->can('delete', $document),
                'toInbox' => $document->created_by === $user->id,
            ],
        ]);
    }

    public function update(Request $request, Workspace $workspace, Document $document): RedirectResponse
    {
        $this->visible($request, $workspace, $document);
        $this->authorize('update', $document);

        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:250'],
            'document_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'sender' => ['sometimes', 'nullable', 'string', 'max:160'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'collection' => ['sometimes', 'nullable', 'uuid'],
            'tags' => ['sometimes', 'array', 'max:20'],
            'tags.*' => ['nullable', 'string', 'max:60'],
        ]);

        $changes = array_intersect_key($data, array_flip(['title', 'document_date', 'sender', 'notes']));
        if (array_key_exists('collection', $data)) {
            if ($data['collection'] === null) {
                // back to an inbox: only its uploader has one for it
                abort_unless($document->created_by === $request->user()->id, 403);
                $changes['collection_id'] = null;
            } else {
                $changes['collection_id'] = $this->target($request, $workspace, $data['collection'])->id;
            }
        }
        if ($changes !== []) {
            $document->update($changes);
        }
        if (array_key_exists('tags', $data)) {
            Documents::syncTags($document, $data['tags']);
        }

        return back();
    }

    public function destroy(Request $request, Workspace $workspace, Document $document): RedirectResponse
    {
        $this->visible($request, $workspace, $document);
        $this->authorize('delete', $document);

        $in = $document->collection?->uuid ?? 'inbox';
        $document->delete();

        return redirect()->route('documents.index', [$workspace->slug, 'in' => $in])->with('success', 'Document deleted');
    }

    /** Read the text again (a scan that failed, or the server got its OCR programs since). */
    public function reread(Request $request, Workspace $workspace, Document $document): RedirectResponse
    {
        $this->visible($request, $workspace, $document);
        $this->authorize('update', $document);

        Documents::readText($document);

        return back()->with('success', 'Reading the text again');
    }

    /** The file itself: shown in the page, or downloaded with `?download=1`. Never cached by shared caches. */
    public function file(Request $request, Workspace $workspace, Document $document): StreamedResponse
    {
        $this->visible($request, $workspace, $document);
        abort_unless(isset(Document::TYPES[$document->mime_type]) && Storage::disk(Document::DISK)->exists($document->path), 404);

        return Storage::disk(Document::DISK)->response($document->path, $document->downloadName(), [
            'Content-Type' => $document->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], $request->boolean('download') ? 'attachment' : 'inline');
    }

    /** 404 for a document of another workspace or one the user may not open (its existence stays unknown). */
    private function visible(Request $request, Workspace $workspace, Document $document): void
    {
        $this->authorize('view', $workspace);
        abort_unless($document->workspace_id === $workspace->id && $request->user()->can('view', $document), 404);
    }

    /** Where an upload goes: the named collection (the user must be able to add to it) or their inbox. */
    private function target(Request $request, Workspace $workspace, ?string $uuid): ?DocumentCollection
    {
        if ($uuid === null) {
            $this->authorize('create', [DocumentCollection::class, $workspace]);

            return null;
        }
        $collection = DocumentCollection::where('workspace_id', $workspace->id)->where('uuid', $uuid)->first();
        abort_unless($collection && $request->user()->can('view', $collection), 404);
        $this->authorize('contribute', $collection);

        return $collection;
    }

    /**
     * Each collection's access for the user (manager | editor | viewer) in two queries, as
     * DocumentCollection::accessOf() computes it one by one.
     *
     * @param  Collection<int, DocumentCollection>  $collections
     * @return array<int, string>
     */
    public static function accessMap(Workspace $workspace, User $user, Collection $collections): array
    {
        $role = $user->workspaceRole($workspace);
        $admin = in_array($role, DocumentCollectionPolicy::ADMIN_ROLES, true);
        $invited = DB::table('document_collection_collaborators')->where('user_id', $user->id)
            ->whereIn('document_collection_id', $collections->pluck('id'))->pluck('role', 'document_collection_id');

        $map = [];
        foreach ($collections as $collection) {
            $map[$collection->id] = match (true) {
                $admin || $collection->created_by === $user->id => 'manager',
                ($invited[$collection->id] ?? null) === 'editor' => 'editor',
                $collection->visibility === 'workspace' && $role === 'editor' => 'editor',
                default => 'viewer',
            };
        }

        return $map;
    }

    public static function presentCollection(DocumentCollection $collection, string $access, int $count): array
    {
        return [
            'uuid' => $collection->uuid,
            'name' => $collection->name,
            'description' => $collection->description,
            'color' => $collection->color,
            'visibility' => $collection->visibility,
            'documents_count' => $count,
            'access' => $access,
            'creator' => $collection->creator ? ['id' => $collection->creator->id, 'name' => $collection->creator->name] : null,
        ];
    }

    /** Validation of a collection's own fields (create and update). */
    public static function collectionRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'visibility' => ['required', Rule::in(DocumentCollection::VISIBILITIES)],
        ];
    }
}
