<?php

namespace App\Services\CourseMaterial;

use Closure;

/**
 * Looks inside an uploaded file to see that it is the document its name says,
 * whatever extension and type it was sent with. Reads only the few parts that
 * tell, never the whole file.
 *
 * - PDF: its header.
 * - DOCX, PPTX, XLSX: a zip whose list of parts is a document of that kind.
 * - DOC, PPT, XLS: an OLE file with that program's main stream. Installers
 *   (.msi) are OLE files too, so the header alone says nothing.
 *
 * A virus scan would go next to this check, in MaterialUploads::verify().
 */
class MaterialFileInspector
{
    public const NOT_THE_TYPE = 'FILE_CONTENT_MISMATCH';

    public const HAS_MACROS = 'FILE_HAS_MACROS';

    public const PROTECTED = 'FILE_PASSWORD_PROTECTED';

    private const BLOCK = 65536;

    private const MAX_BLOCKS = 64;

    private const OLE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    private const ZIP_FOLDERS = ['docx' => 'word/', 'pptx' => 'ppt/', 'xlsx' => 'xl/'];

    private const OLE_STREAMS = ['doc' => ['WordDocument'], 'ppt' => ['PowerPoint Document'], 'xls' => ['Workbook', 'Book']];

    private array $blocks = [];

    /** @param Closure(int $offset, int $length): string $source reads part of the file */
    private function __construct(private Closure $source, private int $size) {}

    /** Null when the file is what the extension says, else one of the codes above. */
    public static function problem(string $extension, int $size, Closure $source): ?string
    {
        $file = new self($source, $size);
        $start = $file->read(0, 1024);

        if ($extension === 'pdf') {
            return preg_match('/^(\xEF\xBB\xBF)?\s*%PDF-\d/', $start) ? null : self::NOT_THE_TYPE;
        }
        $isOle = str_starts_with($start, self::OLE);
        if (isset(self::ZIP_FOLDERS[$extension])) {
            // Office wraps a password-protected document in an OLE file.
            if ($isOle) {
                return in_array('EncryptedPackage', $file->oleNames(), true) ? self::PROTECTED : self::NOT_THE_TYPE;
            }

            return str_starts_with($start, "PK\x03\x04") ? self::zipProblem($file->zipNames(), self::ZIP_FOLDERS[$extension]) : self::NOT_THE_TYPE;
        }
        $names = $isOle ? $file->oleNames() : [];

        return match (true) {
            ! array_intersect(self::OLE_STREAMS[$extension] ?? [], $names) => self::NOT_THE_TYPE,
            in_array('_VBA_PROJECT', $names, true) => self::HAS_MACROS,
            default => null,
        };
    }

    private static function zipProblem(array $names, string $folder): ?string
    {
        $inFolder = array_filter($names, fn (string $name) => str_starts_with($name, $folder));
        if (! $inFolder || ! in_array('[Content_Types].xml', $names, true)) {
            return self::NOT_THE_TYPE;
        }

        return array_filter($names, fn (string $name) => str_ends_with(strtolower($name), 'vbaproject.bin')) ? self::HAS_MACROS : null;
    }

    /** The names in the zip's directory, which is at its end. */
    private function zipNames(): array
    {
        $tailSize = min($this->size, 22 + 65535);
        $tail = $this->read($this->size - $tailSize, $tailSize);
        $end = strrpos($tail, "PK\x05\x06");
        if ($end === false || strlen($tail) < $end + 22) {
            return [];
        }
        ['size' => $length, 'offset' => $offset] = unpack('Vsize/Voffset', $tail, $end + 12);
        $directory = $length <= self::BLOCK * 32 ? $this->read($offset, $length) : '';

        $names = [];
        for ($at = 0; substr($directory, $at, 4) === "PK\x01\x02" && strlen($directory) >= $at + 46;) {
            ['name' => $name, 'extra' => $extra, 'comment' => $comment] = unpack('vname/vextra/vcomment', $directory, $at + 28);
            $names[] = substr($directory, $at + 46, $name);
            $at += 46 + $name + $extra + $comment;
        }

        return $names;
    }

    /** The names of the streams and folders in an OLE file. */
    private function oleNames(): array
    {
        $header = $this->read(0, 512);
        if (strlen($header) < 512) {
            return [];
        }
        $shift = unpack('v', $header, 30)[1];
        if ($shift !== 9 && $shift !== 12) {
            return [];
        }
        $size = 1 << $shift;
        $sector = fn (int $number) => $this->read(($number + 1) * $size, $size);
        $isSector = fn (int $number) => $number < 0xFFFFFFFA;
        $numbers = fn (string $data) => array_values(unpack('V*', $data) ?: []);

        // Which sectors hold the table that says what sector follows another.
        $tables = $numbers(substr($header, 76, 436));
        $next = unpack('V', $header, 68)[1];
        for ($i = 0; $isSector($next) && $i < 64; $i++) {
            $more = $numbers($sector($next));
            $next = array_pop($more) ?? 0xFFFFFFFE;
            array_push($tables, ...$more);
        }

        $names = [];
        $current = unpack('V', $header, 48)[1];
        for ($i = 0; $isSector($current) && $i < 256; $i++) {
            foreach (str_split($sector($current), 128) as $entry) {
                $length = strlen($entry) === 128 ? unpack('v', $entry, 64)[1] : 0;
                if ($length > 2 && $length <= 64) {
                    $names[] = mb_convert_encoding(substr($entry, 0, $length - 2), 'UTF-8', 'UTF-16LE');
                }
            }
            $table = $tables[intdiv($current, $size / 4)] ?? 0xFFFFFFFF;
            $links = $isSector($table) ? $numbers($sector($table)) : [];
            $current = $links[$current % ($size / 4)] ?? 0xFFFFFFFE;
        }

        return $names;
    }

    /** Part of the file, fetched in blocks that are kept. Past its end, or past the limit, there is nothing. */
    private function read(int $offset, int $length): string
    {
        $data = '';
        $end = min($offset + $length, $this->size);
        for ($at = max(0, $offset); $at < $end; $at = ($block + 1) * self::BLOCK) {
            $block = intdiv($at, self::BLOCK);
            if (! isset($this->blocks[$block])) {
                if (count($this->blocks) >= self::MAX_BLOCKS) {
                    return $data;
                }
                $start = $block * self::BLOCK;
                $this->blocks[$block] = ($this->source)($start, min(self::BLOCK, $this->size - $start));
            }
            $data .= substr($this->blocks[$block], $at - $block * self::BLOCK, $end - $at);
        }

        return $data;
    }
}
