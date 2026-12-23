<?php

namespace App\Support\Documents;

use App\Jobs\ExtractDocumentText;
use App\Models\Document;
use App\Models\DocumentCollection;
use App\Models\DocumentTag;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Entitlements\LimitReached;
use App\Support\Files\WorkspaceFiles;
use App\Support\Search\SearchService;
use App\Support\Search\SearchTypes;
use App\Support\Webhooks\WebhookDispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The paperless archive (v1.56.0): storing, scanning, moving and deleting documents. Callers authorize first
 * (DocumentPolicy / DocumentCollectionPolicy) and validate with the rules here.
 *
 * Every file goes to the private disk under `documents/<workspace id>/` with a random name and the extension
 * of its detected type, and reserves its bytes in the workspace's file storage (released by Document::deleted).
 */
final class Documents
{
    /** One uploaded file: a PDF or a picture, by content. */
    public static function fileRules(): array
    {
        return ['required', 'file', 'max:'.(int) config('documents.max_upload_kb'), 'mimetypes:'.implode(',', array_keys(Document::TYPES))];
    }

    /** One scanned page: a JPEG (the browser shrinks and converts what the camera took). */
    public static function pageRules(): array
    {
        return ['required', 'file', 'max:'.(int) config('documents.scan.max_page_kb'), 'mimetypes:image/jpeg'];
    }

    /**
     * Keep an uploaded file as a document, in the collection or (null) the uploader's inbox.
     *
     * @throws LimitReached the workspace's file storage is full (402)
     */
    public static function store(Workspace $workspace, User $user, UploadedFile $file, ?DocumentCollection $collection = null): Document
    {
        $mime = (string) $file->getMimeType();
        abort_unless(isset(Document::TYPES[$mime]), 422, 'This file type cannot be stored as a document.');

        return self::keep($workspace, $user, $file->getRealPath(), $mime, self::titleOf($file->getClientOriginalName()), self::displayName($file->getClientOriginalName()), $collection);
    }

    /**
     * Keep scanned pages (JPEG files, in order) as one PDF document.
     *
     * @param  list<UploadedFile>  $pages
     *
     * @throws LimitReached
     */
    public static function storeScan(Workspace $workspace, User $user, array $pages, ?string $title, ?DocumentCollection $collection = null): Document
    {
        $title = trim((string) $title) !== '' ? Str::limit(trim((string) $title), 250, '') : 'Scan '.now($user->localTimezone())->format('Y-m-d H:i');
        $pdf = tempnam(sys_get_temp_dir(), 'scan');
        try {
            $count = ScanPdf::write(array_map(fn (UploadedFile $page) => $page->getRealPath(), $pages), $pdf);
            $document = self::keep($workspace, $user, $pdf, 'application/pdf', $title, $title.'.pdf', $collection, $count);
        } finally {
            @unlink($pdf);
        }

        return $document;
    }

    private static function keep(Workspace $workspace, User $user, string $source, string $mime, string $title, string $filename, ?DocumentCollection $collection, ?int $pages = null): Document
    {
        $size = (int) filesize($source);
        $directory = 'documents/'.$workspace->id;
        $name = Str::uuid().'.'.Document::TYPES[$mime];

        $document = WorkspaceFiles::reserving($workspace, $size, function () use ($workspace, $user, $source, $mime, $title, $filename, $collection, $pages, $size, $directory, $name) {
            $path = Storage::disk(Document::DISK)->putFileAs($directory, new File($source), $name);
            abort_if($path === false, 500, 'The file could not be stored.');
            try {
                return Document::create([
                    'workspace_id' => $workspace->id,
                    'collection_id' => $collection?->id,
                    'created_by' => $user->id,
                    'title' => $title,
                    'original_filename' => $filename,
                    'path' => $path,
                    'mime_type' => $mime,
                    'size' => $size,
                    'sha256' => hash_file('sha256', $source),
                    'page_count' => $pages ?? ($mime === 'application/pdf' ? null : 1),
                    'text_status' => Document::TEXT_PENDING,
                ]);
            } catch (Throwable $e) {
                Storage::disk(Document::DISK)->delete($path);

                throw $e;
            }
        });

        self::readText($document);

        return $document;
    }

    /** Queue reading the text; on a sync queue after the response, so an upload never waits for OCR. */
    public static function readText(Document $document): void
    {
        if ($document->text_status !== Document::TEXT_PENDING) {
            $document->update(['text_status' => Document::TEXT_PENDING]);
        }
        $job = new ExtractDocumentText($document->id);
        if (WebhookDispatcher::syncQueue() && ! app()->runningInConsole()) {
            dispatch($job)->afterResponse();
        } else {
            dispatch($job);
        }
    }

    /** Is the same file already here, in a document the user can see (a double scan)? */
    public static function hasTwin(Document $document, User $user): bool
    {
        return Document::query()
            ->where('workspace_id', $document->workspace_id)
            ->where('sha256', $document->getAttribute('sha256'))
            ->whereKeyNot($document->id)
            ->visibleTo($user)
            ->exists();
    }

    /**
     * Set a document's tags by name: known ones by slug, new ones created with the next colour.
     *
     * @param  list<string>  $names
     */
    public static function syncTags(Document $document, array $names): void
    {
        $ids = [];
        foreach ($names as $name) {
            $name = Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $name)), 60, '');
            if ($name === '') {
                continue;
            }
            $slug = DocumentTag::slugOf($name);
            // firstOrCreate re-reads when two saves create the same tag at once (unique workspace + slug)
            $tag = DocumentTag::firstOrCreate(['workspace_id' => $document->workspace_id, 'slug' => $slug], [
                'name' => $name,
                'color' => DocumentTag::COLORS[DocumentTag::where('workspace_id', $document->workspace_id)->count() % count(DocumentTag::COLORS)],
            ]);
            $ids[$tag->id] = true;
        }
        $document->tags()->sync(array_keys($ids));
        // tags are part of what search finds: the pivot change alone raises no model event
        $document->touch();
    }

    /** Delete a collection with every document in it (each through the model: file gone, bytes back). */
    public static function deleteCollection(DocumentCollection $collection): void
    {
        // again until none is left: a document added meanwhile must not fall into its uploader's inbox when the
        // collection row goes (collection_id is set null then). Never the text: it can be megabytes per row.
        do {
            $collection->documents()->select(self::MOVE_COLUMNS)->lazyById(200)
                ->each(fn (Document $document) => $document->setRelation('workspace', $collection->workspace)->delete());
        } while ($collection->documents()->exists());
        $collection->delete();
    }

    /** What deleting or re-assigning a document reads (the model's `deleted` hook needs path, size, workspace). */
    private const MOVE_COLUMNS = ['id', 'workspace_id', 'collection_id', 'created_by', 'path', 'size'];

    /**
     * Workspaces whose rows the database deleted (with their owner's account, or e2e:prune): no model event ran
     * for their documents, so their files are removed here. Workspaces that still exist are left alone.
     *
     * @param  iterable<int|string>  $workspaceIds
     */
    public static function forgetWorkspaces(iterable $workspaceIds): void
    {
        $ids = collect($workspaceIds)->map(fn ($id) => (int) $id)->filter()->unique();
        $alive = DB::table('workspaces')->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach ($ids->diff($alive) as $id) {
            Storage::disk(Document::DISK)->deleteDirectory('documents/'.$id);
        }
    }

    /**
     * Someone leaves the workspace (removed, or their account is deleted): their collections and the documents
     * in their inbox go to the workspace owner, so nothing stays where nobody can open it.
     */
    public static function handOver(Workspace $workspace, int $fromUserId): void
    {
        $owner = (int) $workspace->owner_id;
        if ($owner === 0 || $owner === $fromUserId) {
            return;
        }
        $theirs = DB::table('document_collections')->where('workspace_id', $workspace->id)->where('created_by', $fromUserId)->pluck('id');
        DB::table('document_collections')->whereIn('id', $theirs)->update(['created_by' => $owner]);
        // the new owner of a collection is not also "invited" to it
        DB::table('document_collection_collaborators')->whereIn('document_collection_id', $theirs)->where('user_id', $owner)->delete();
        // only the inbox changes hands; filed documents keep their uploader's name
        Document::where('workspace_id', $workspace->id)->where('created_by', $fromUserId)->whereNull('collection_id')
            ->select(self::MOVE_COLUMNS)->lazyById(200)
            ->each(fn (Document $document) => $document->update(['created_by' => $owner]));
        DB::table('document_collection_collaborators')
            ->where('user_id', $fromUserId)
            ->whereIn('document_collection_id', DB::table('document_collections')->where('workspace_id', $workspace->id)->select('id'))
            ->delete();
    }

    /**
     * The list of a view: `in` = "inbox", a collection's uuid, or nothing (everything the user may see).
     *
     * `$collection` is one the caller already checked the user may open. Words are matched in title, sender, file
     * name, notes and tag names here; `$contentIds` are the documents whose *text* matches — from the search index
     * (contentMatches), never a LIKE over megabytes of text per row.
     *
     * @param  array{in?: ?string, tag?: ?string, q?: ?string}  $filters
     * @param  list<int>  $contentIds
     */
    public static function listed(Workspace $workspace, User $user, array $filters, ?DocumentCollection $collection, array $contentIds = []): Builder
    {
        $query = Document::query()->select(Document::LIST_COLUMNS)->where('workspace_id', $workspace->id);

        // the direct predicate where the place says who sees it (the planner then uses the place's index)
        if (($filters['in'] ?? null) === 'inbox') {
            $query->whereNull('collection_id')->where('created_by', $user->id);
        } elseif ($collection) {
            $query->where('collection_id', $collection->id);
        } else {
            $query->visibleTo($user);
        }
        if (($tag = trim((string) ($filters['tag'] ?? ''))) !== '') {
            $query->whereHas('tags', fn ($t) => $t->where('document_tags.slug', $tag));
        }
        if (($q = trim((string) ($filters['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn ($w) => $w
                ->whereLike('title', $like)
                ->orWhereLike('sender', $like)
                ->orWhereLike('original_filename', $like)
                ->orWhereLike('notes', $like)
                ->orWhereHas('tags', fn ($t) => $t->whereLike('document_tags.name', $like))
                ->when($contentIds !== [], fn ($c) => $c->orWhereIn('id', $contentIds)));
        }

        return $query;
    }

    /**
     * Documents of the workspace whose content matches the words, best first, through the search index (which
     * holds the read text and applies the same visibility). At most CONTENT_MATCHES.
     *
     * @return list<int>
     */
    public static function contentMatches(Workspace $workspace, User $user, string $words): array
    {
        if (mb_strlen(trim($words)) < 2) {
            return [];
        }
        $found = app(SearchService::class)->search($user, SearchService::queryFrom(
            ['q' => $words, 'type' => SearchTypes::groupOf(SearchTypes::DOCUMENT), 'workspace' => [$workspace->id]],
            $user, self::CONTENT_MATCHES, withCounts: false, web: true,
        ));

        return array_map(fn (array $hit) => (int) $hit['source_id'], $found['results']);
    }

    public const CONTENT_MATCHES = 50;

    /**
     * What can be changed on a document besides where it lies (the document page and the MCP `update_document`):
     * only the sent fields; `tags` replaces the tags, by name.
     *
     * @return array<string, list<string>>
     */
    public static function editRules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:250'],
            'document_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'sender' => ['sometimes', 'nullable', 'string', 'max:160'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'tags' => ['sometimes', 'array', 'max:20'],
            'tags.*' => ['nullable', 'string', 'max:60'],
        ];
    }

    /** What the pages show of a document (never its path, hash or full text). */
    public static function present(Document $document): array
    {
        return [
            'uuid' => $document->uuid,
            'title' => $document->title,
            'original_filename' => $document->original_filename,
            'mime_type' => $document->mime_type,
            'size' => $document->size,
            'page_count' => $document->page_count,
            'document_date' => $document->document_date?->format('Y-m-d'),
            'sender' => $document->sender,
            'text_status' => $document->text_status,
            'created_at' => $document->created_at?->toIso8601String(),
            'collection' => $document->collection ? ['uuid' => $document->collection->uuid, 'name' => $document->collection->name, 'color' => $document->collection->color, 'visibility' => $document->collection->visibility] : null,
            'tags' => $document->tags->map(fn (DocumentTag $tag) => ['id' => $tag->id, 'name' => $tag->name, 'slug' => $tag->slug, 'color' => $tag->color])->values()->all(),
            'creator' => $document->creator ? ['id' => $document->creator->id, 'name' => $document->creator->name] : null,
        ];
    }

    private static function titleOf(string $clientName): string
    {
        $name = pathinfo(self::displayName($clientName), PATHINFO_FILENAME);
        $name = trim((string) preg_replace('/[_]+/', ' ', $name));

        return $name !== '' ? Str::limit($name, 250, '') : 'Document';
    }

    /** The client's file name for display only: no path, no control characters. */
    private static function displayName(string $clientName): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', $clientName)));

        return Str::limit($name !== '' ? $name : 'document', 250, '');
    }
}
