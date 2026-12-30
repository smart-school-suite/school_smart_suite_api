<?php

namespace Tests\Concerns;

use PhpOffice\PhpSpreadsheet\Shared\OLE;
use PhpOffice\PhpSpreadsheet\Shared\OLE\PPS\File;
use PhpOffice\PhpSpreadsheet\Shared\OLE\PPS\Root;
use ZipArchive;

/** Small files of each kind, as the programs that make them lay them out. */
trait MakesDocuments
{
    protected function pdf(string $text = 'Lecture notes'): string
    {
        return "%PDF-1.7\n1 0 obj << /Title ({$text}) >> endobj\n%%EOF";
    }

    /** @param string[] $parts */
    protected function zip(array $parts, string $comment = ''): string
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($parts as $part) {
            $zip->addFromString($part, "content of {$part}");
        }
        $zip->setArchiveComment($comment);
        $zip->close();
        $data = file_get_contents($path);
        unlink($path);

        return $data;
    }

    /** @param array<string, string> $streams */
    protected function ole(array $streams): string
    {
        $files = [];
        foreach ($streams as $name => $data) {
            $file = new File(OLE::ascToUcs($name));
            $file->append($data);
            $files[] = $file;
        }
        $path = tempnam(sys_get_temp_dir(), 'ole');
        $handle = fopen($path, 'wb');
        (new Root(1_700_000_000, 1_700_000_000, $files))->save($handle);
        fclose($handle);
        $data = file_get_contents($path);
        unlink($path);

        return $data;
    }
}
