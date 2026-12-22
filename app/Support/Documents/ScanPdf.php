<?php

namespace App\Support\Documents;

use InvalidArgumentException;

/**
 * Wraps scanned pages (JPEG files) into one PDF, a page per picture (v1.56.0). The JPEG bytes go in as they
 * are (DCTDecode): nothing is decoded or re-compressed, so it is fast, exact and needs no PDF library. Pages are
 * as wide as A4 (as tall as A4 when the picture is landscape) and keep the picture's proportions.
 */
final class ScanPdf
{
    private const A4_SHORT = 595.28;

    private const A4_LONG = 841.89;

    /**
     * @param  list<string>  $jpegPaths  readable JPEG files, in page order
     * @param  string  $target  the PDF file to write
     * @return int the number of pages
     *
     * @throws InvalidArgumentException a file is not a JPEG this writer can wrap
     */
    public static function write(array $jpegPaths, string $target): int
    {
        if ($jpegPaths === []) {
            throw new InvalidArgumentException('A scan needs at least one page.');
        }

        $pages = [];
        foreach ($jpegPaths as $path) {
            $info = @getimagesize($path);
            if ($info === false || $info[2] !== IMAGETYPE_JPEG || $info[0] < 1 || $info[1] < 1) {
                throw new InvalidArgumentException('A page is not a JPEG picture.');
            }
            $channels = (int) ($info['channels'] ?? 3);
            if (! in_array($channels, [1, 3], true) || (int) ($info['bits'] ?? 8) !== 8) {
                throw new InvalidArgumentException('A page uses a colour format that cannot be stored.');
            }
            $pages[] = ['path' => $path, 'w' => $info[0], 'h' => $info[1], 'space' => $channels === 1 ? '/DeviceGray' : '/DeviceRGB'];
        }

        $out = fopen($target, 'wb');
        if ($out === false) {
            throw new InvalidArgumentException('The PDF could not be written.');
        }

        $offsets = [];
        $position = 0;
        $put = function (string $bytes) use ($out, &$position): void {
            fwrite($out, $bytes);
            $position += strlen($bytes);
        };
        $object = function (int $number, string $body) use ($put, &$offsets, &$position): void {
            $offsets[$number] = $position;
            $put("{$number} 0 obj\n{$body}\nendobj\n");
        };

        $put("%PDF-1.4\n%\xE2\xE3\xCF\xD3\n");

        $count = count($pages);
        // 1 catalog, 2 page tree, then per page: the page, its content, its picture
        $kids = implode(' ', array_map(fn (int $i) => (3 + 3 * $i).' 0 R', range(0, $count - 1)));
        $object(1, '<< /Type /Catalog /Pages 2 0 R >>');
        $object(2, "<< /Type /Pages /Kids [{$kids}] /Count {$count} >>");

        foreach ($pages as $i => $page) {
            $pageNo = 3 + 3 * $i;
            $landscape = $page['w'] > $page['h'];
            $width = $landscape ? self::A4_LONG : self::A4_SHORT;
            $height = round($width * $page['h'] / $page['w'], 2);
            $box = self::number($width).' '.self::number($height);

            $object($pageNo, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.$box.'] /Resources << /XObject << /Im0 '.($pageNo + 2).' 0 R >> >> /Contents '.($pageNo + 1).' 0 R >>');

            $content = 'q '.self::number($width).' 0 0 '.self::number($height).' 0 0 cm /Im0 Do Q';
            $object($pageNo + 1, '<< /Length '.strlen($content)." >>\nstream\n{$content}\nendstream");

            $bytes = (int) filesize($page['path']);
            $offsets[$pageNo + 2] = $position;
            $put(($pageNo + 2)." 0 obj\n<< /Type /XObject /Subtype /Image /Width {$page['w']} /Height {$page['h']} /ColorSpace {$page['space']} /BitsPerComponent 8 /Filter /DCTDecode /Length {$bytes} >>\nstream\n");
            $in = fopen($page['path'], 'rb');
            $position += (int) stream_copy_to_stream($in, $out);
            fclose($in);
            $put("\nendstream\nendobj\n");
        }

        $total = 3 + 3 * $count;
        $xref = $position;
        $put("xref\n0 {$total}\n0000000000 65535 f \n");
        for ($n = 1; $n < $total; $n++) {
            $put(sprintf("%010d 00000 n \n", $offsets[$n]));
        }
        $put("trailer\n<< /Size {$total} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n");
        fclose($out);

        return $count;
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
