<?php

namespace App\Jobs;

use App\Models\Document;
use App\Support\Documents\TextReader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads the text of an uploaded document (v1.56.0) and stores it on the row, which puts it into the search
 * index (SearchIndexObserver). The file is copied out of the disk first, so it works on any disk driver.
 */
class ExtractDocumentText implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 900;

    public function __construct(public readonly int $documentId) {}

    /**
     * One reader per document at a time. OCR of a long scan can outlast the queue's `retry_after`: the second
     * pickup must not start the same work beside the first (dropped, not retried — the first one finishes).
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('document-text:'.$this->documentId))->dontRelease()->expireAfter($this->timeout)];
    }

    public function handle(TextReader $reader): void
    {
        $document = Document::find($this->documentId);
        if (! $document) {
            return;
        }

        $disk = Storage::disk(Document::DISK);
        $stream = $disk->exists($document->path) ? $disk->readStream($document->path) : null;
        if (! is_resource($stream)) {
            $document->update(['text_status' => Document::TEXT_FAILED]);

            return;
        }

        // a copy in the system's temp folder, readable by this user only
        $copy = sys_get_temp_dir().'/'.TextReader::TEMP_PREFIX.Str::uuid().'.'.(Document::TYPES[$document->mime_type] ?? 'bin');
        try {
            touch($copy);
            chmod($copy, 0600);
            file_put_contents($copy, $stream);
            $read = $reader->read($copy, (string) $document->mime_type);
        } finally {
            fclose($stream);
            @unlink($copy);
        }

        // reading again and not getting anywhere (the program is gone, it timed out) keeps what was read before
        $kept = in_array($read['status'], [Document::TEXT_FAILED, Document::TEXT_UNAVAILABLE], true) && (string) $document->text !== '';

        $document->update($kept ? ['text_status' => Document::TEXT_READY] : [
            'text' => $read['text'],
            'text_status' => $read['status'],
            'text_source' => $read['source'],
            'page_count' => $read['pages'] ?? $document->page_count,
        ]);
    }

    public function failed(?Throwable $e): void
    {
        Document::whereKey($this->documentId)->where('text_status', Document::TEXT_PENDING)->update(['text_status' => Document::TEXT_FAILED]);
    }
}
