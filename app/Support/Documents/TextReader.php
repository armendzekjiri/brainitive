<?php

namespace App\Support\Documents;

use App\Models\Document;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Reads what is written in a document (v1.56.0), with programs on the server:
 *
 * - a PDF with a text layer: `pdftotext`;
 * - a scanned PDF: `pdftoppm` renders its pages, `tesseract` reads them (OCR);
 * - a picture: `tesseract`.
 *
 * All of them are optional. Without the one a file needs the answer is `unavailable`: the document stays, it
 * is only not found by its content. Programs get file paths as separate arguments (never a shell string), and
 * a program that runs too long or cannot start counts as failed, never as an exception.
 */
class TextReader
{
    /** Start of every temporary file and folder this feature makes in the system's temp folder. */
    public const TEMP_PREFIX = 'brainitive-doc-';

    /** Letters and digits a PDF's own text needs before it counts as "has text" (else it is a scan). */
    private const MIN_TEXT = 25;

    /**
     * @return array{status: string, text: ?string, source: ?string, pages: ?int}
     */
    public function read(string $path, string $mime): array
    {
        if (! config('documents.text.enabled')) {
            return self::result(Document::TEXT_UNAVAILABLE);
        }

        return $mime === 'application/pdf' ? $this->pdf($path) : $this->picture($path);
    }

    /** Can this server read text at all, and scans too? Shown to admins on the Documents page. */
    public function abilities(): array
    {
        $on = (bool) config('documents.text.enabled');

        return [
            'pdf' => $on && $this->has('pdftotext'),
            'ocr' => $on && $this->has('tesseract'),
            'scanned_pdf' => $on && $this->has('tesseract') && $this->has('pdftoppm'),
        ];
    }

    private function pdf(string $path): array
    {
        $pages = null;
        if ($this->has('pdftotext')) {
            $run = $this->run([$this->binary('pdftotext'), '-enc', 'UTF-8', '-layout', $path, '-']);
            if ($run?->successful()) {
                $raw = $run->output();
                // pdftotext ends every page with a form feed
                $pages = max(1, substr_count($raw, "\f"));
                $text = self::clean($raw);
                if (self::letters($text) >= self::MIN_TEXT) {
                    return self::result(Document::TEXT_READY, $text, 'pdf', $pages);
                }
            }
        }

        if (! $this->has('pdftoppm') || ! $this->has('tesseract')) {
            return self::result(Document::TEXT_UNAVAILABLE, pages: $pages);
        }

        // the system's temp folder (private to this user, cleaned by the system): a killed worker leaves nothing
        // in the app's storage
        $dir = sys_get_temp_dir().'/'.self::TEMP_PREFIX.'ocr-'.Str::uuid();
        File::makeDirectory($dir, 0700, true);
        try {
            // every page at most 2480 px on its long side (A4 at about 210 dpi), whatever size the PDF claims
            $render = $this->run([
                $this->binary('pdftoppm'), '-scale-to', '2480', '-gray', '-png', '-f', '1', '-l', (string) max(1, (int) config('documents.text.ocr_max_pages')), $path, $dir.'/page',
            ]);
            if (! $render?->successful()) {
                return self::result(Document::TEXT_FAILED, pages: $pages);
            }
            $images = File::glob($dir.'/page*.png');
            sort($images, SORT_NATURAL);
            $parts = [];
            foreach ($images as $image) {
                $parts[] = $this->ocr($image);
            }
            if ($images !== [] && array_filter($parts, fn ($part) => $part !== null) === []) {
                // not "nothing written on it": the reader itself failed on every page
                return self::result(Document::TEXT_FAILED, pages: $pages ?? count($images));
            }
            $text = self::clean(implode("\n\n", array_filter($parts, fn ($part) => $part !== null && $part !== '')));

            return self::result($text === '' ? Document::TEXT_EMPTY : Document::TEXT_READY, $text === '' ? null : $text, $text === '' ? null : 'ocr', $pages ?? (count($images) ?: null));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    private function picture(string $path): array
    {
        if (! $this->has('tesseract')) {
            return self::result(Document::TEXT_UNAVAILABLE, pages: 1);
        }
        $text = $this->ocr($path);
        if ($text === null) {
            return self::result(Document::TEXT_FAILED, pages: 1);
        }
        $text = self::clean($text);

        return self::result($text === '' ? Document::TEXT_EMPTY : Document::TEXT_READY, $text === '' ? null : $text, $text === '' ? null : 'ocr', 1);
    }

    /** The text of one picture, or null when tesseract could not read the file. */
    private function ocr(string $image): ?string
    {
        $command = [$this->binary('tesseract'), $image, 'stdout'];
        if (($languages = $this->languages()) !== '') {
            array_push($command, '-l', $languages);
        }
        $run = $this->run($command);

        return $run?->successful() ? $run->output() : null;
    }

    /** Run a program; null when it ran too long or could not be started at all. */
    private function run(array $command, ?int $timeout = null): ?ProcessResult
    {
        try {
            return Process::timeout($timeout ?? $this->timeout())->run($command);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** The configured languages that are installed ("eng+deu"); empty = tesseract's default. */
    private function languages(): string
    {
        static $installed = null;
        $wanted = array_values(array_filter(array_map('trim', explode('+', (string) config('documents.text.languages')))));
        if ($wanted === []) {
            return '';
        }
        if (is_array(config('documents.tools'))) {
            return implode('+', $wanted); // tests: no real program to ask
        }
        if ($installed === null) {
            $run = $this->run([$this->binary('tesseract'), '--list-langs'], 15);
            if (! $run?->successful()) {
                return ''; // not remembered: a long-running worker asks again next time
            }
            $installed = array_map('trim', preg_split('/\R/', $run->output()) ?: []);
        }

        return implode('+', array_values(array_intersect($wanted, $installed)));
    }

    private function has(string $tool): bool
    {
        $known = config('documents.tools');
        if (is_array($known)) {
            return in_array($tool, $known, true);
        }
        static $found = [];
        $binary = $this->binary($tool);

        return $found[$binary] ??= $binary !== '' && (is_executable($binary) || (new ExecutableFinder)->find($binary) !== null);
    }

    private function binary(string $tool): string
    {
        return (string) config("documents.binaries.{$tool}");
    }

    private function timeout(): int
    {
        return max(5, (int) config('documents.text.timeout'));
    }

    /** Valid UTF-8, no control characters, no runs of empty lines, capped. */
    public static function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\f"], ["\n", "\n", "\n\n"], $text);
        $text = (string) preg_replace('/[^\P{C}\n\t]+/u', '', $text);
        $text = (string) preg_replace('/[ \t]+\n/', "\n", $text);
        $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);

        return mb_substr(trim($text), 0, (int) config('documents.text.max_characters', 500000));
    }

    private static function letters(string $text): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}]/u', $text);
    }

    /** @return array{status: string, text: ?string, source: ?string, pages: ?int} */
    private static function result(string $status, ?string $text = null, ?string $source = null, ?int $pages = null): array
    {
        return ['status' => $status, 'text' => $text, 'source' => $source, 'pages' => $pages];
    }
}
