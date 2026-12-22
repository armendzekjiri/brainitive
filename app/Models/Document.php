<?php

namespace App\Models;

use App\Support\Files\WorkspaceFiles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * One stored file of the paperless archive (v1.56.0): a PDF or a picture, with the text read from it
 * (ExtractDocumentText). It lives in a collection, or — `collection_id` null — in its uploader's private inbox.
 *
 * The file is on the private disk (`Document::DISK`), never the public one: it is only served by
 * DocumentController::file after the view policy. Deleting the row deletes the file and gives its bytes back
 * to the workspace's file storage; create documents through App\Support\Documents\Documents (it reserves them).
 */
class Document extends Model
{
    use HasFactory;

    public const DISK = 'local';

    /** Detected content type => stored extension. Nothing else is accepted. */
    public const TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public const TEXT_PENDING = 'pending';

    public const TEXT_READY = 'ready';

    /** Read, and there is nothing written on it. */
    public const TEXT_EMPTY = 'empty';

    /** The server has no tool for this file (pdftotext / tesseract not installed). */
    public const TEXT_UNAVAILABLE = 'unavailable';

    public const TEXT_FAILED = 'failed';

    /** What lists read: everything but the text, which can be megabytes per row. */
    public const LIST_COLUMNS = [
        'id', 'uuid', 'workspace_id', 'collection_id', 'created_by', 'title', 'original_filename', 'path', 'mime_type', 'size',
        'sha256', 'page_count', 'document_date', 'sender', 'text_status', 'text_source', 'created_at', 'updated_at',
    ];

    protected $fillable = [
        'uuid', 'workspace_id', 'collection_id', 'created_by', 'title', 'original_filename', 'path', 'mime_type', 'size',
        'sha256', 'page_count', 'document_date', 'sender', 'notes', 'text', 'text_status', 'text_source',
    ];

    /** The text can be megabytes and the path is internal: pages ask for what they show. */
    protected $hidden = ['text', 'path', 'sha256'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'page_count' => 'integer', 'document_date' => 'date:Y-m-d'];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Document $document) {
            $document->uuid ??= (string) Str::uuid();
        });

        static::deleted(function (Document $document) {
            if ($document->path) {
                Storage::disk(self::DISK)->delete($document->path);
            }
            WorkspaceFiles::released($document->workspace, (int) $document->size);
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** Anything but a uuid in the URL is no record: 404, not a database error (the column is a native uuid). */
    public function resolveRouteBinding($value, $field = null)
    {
        return is_string($value) && Str::isUuid($value) ? parent::resolveRouteBinding($value, $field) : null;
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(DocumentCollection::class, 'collection_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(DocumentTag::class, 'document_document_tag')->orderBy('document_tags.name');
    }

    /** Documents the user may open (DocumentPolicy::view): in a collection they see, or in their own inbox. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(fn ($q) => $q
            ->where(fn ($inbox) => $inbox->whereNull('collection_id')->where('created_by', $user->id))
            // only collections of the user's own workspaces: without this the subquery reads every collection
            // of the whole installation on each call
            ->orWhereIn('collection_id', DocumentCollection::query()
                ->whereIn('workspace_id', DB::table('workspace_user')->where('user_id', $user->id)->select('workspace_id'))
                ->visibleTo($user)
                ->select('id')));
    }

    public function isPdf(): bool
    {
        return $this->mime_type === 'application/pdf';
    }

    /** A name for the browser's download: the title with the stored type's extension. */
    public function downloadName(): string
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', ' ', (string) $this->title)) ?: 'document';
        $ext = self::TYPES[$this->mime_type] ?? 'bin';

        return Str::endsWith(Str::lower($name), '.'.$ext) ? $name : $name.'.'.$ext;
    }
}
