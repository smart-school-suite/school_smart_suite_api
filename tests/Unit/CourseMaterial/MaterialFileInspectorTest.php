<?php

namespace Tests\Unit\CourseMaterial;

use App\Services\CourseMaterial\MaterialFileInspector as Inspector;
use App\Services\CourseMaterial\MaterialFileTypes;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\MakesDocuments;

class MaterialFileInspectorTest extends TestCase
{
    use MakesDocuments;

    private int $bytesRead = 0;

    private function problem(string $extension, string $file): ?string
    {
        $this->bytesRead = 0;

        return Inspector::problem($extension, strlen($file), function (int $offset, int $length) use ($file) {
            $this->assertLessThanOrEqual(strlen($file), $offset + $length);
            $this->bytesRead += $length;

            return substr($file, $offset, $length);
        });
    }

    public function test_each_kind_of_document_is_recognised_and_no_other(): void
    {
        $files = [
            'pdf' => $this->pdf(),
            'docx' => $this->zip(['[Content_Types].xml', 'word/document.xml']),
            // Office 365 sometimes numbers the main part.
            'pptx' => $this->zip(['[Content_Types].xml', '_rels/.rels', 'ppt/presentation2.xml'], str_repeat('comment ', 50)),
            'xlsx' => $this->zip(['[Content_Types].xml', 'xl/workbook.xml']),
            'doc' => $this->ole(['WordDocument' => str_repeat('text', 3000), '1Table' => 'x']),
            'ppt' => $this->ole(['Current User' => 'x', 'PowerPoint Document' => str_repeat('slide', 3000)]),
            'xls' => $this->ole(['Workbook' => str_repeat('cell', 3000)]),
        ];
        foreach ($files as $actual => $file) {
            foreach (array_keys(MaterialFileTypes::MIME_TYPES) as $claimed) {
                $this->assertSame($claimed === $actual ? null : Inspector::NOT_THE_TYPE, $this->problem($claimed, $file), "{$actual} sent as {$claimed}");
            }
        }
    }

    public function test_real_spreadsheets_pass(): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setCellValue('A1', 'Marks');
        foreach (['Xlsx', 'Xls'] as $format) {
            $path = tempnam(sys_get_temp_dir(), 'book');
            IOFactory::createWriter($book, $format)->save($path);
            $this->assertNull($this->problem(strtolower($format), file_get_contents($path)), $format);
            unlink($path);
        }
    }

    public static function badFiles(): array
    {
        return [
            'a Windows program as pdf' => ['pdf', "MZ\x90\0 %PDF-1.4"],
            'a web page as pdf' => ['pdf', '<html><script>alert(1)</script></html>'],
            'an empty office file' => ['docx', 'PK'],
            'a cut-off zip' => ['docx', "PK\x03\x04" . str_repeat("\0", 200)],
            'a zip whose directory points nowhere' => ['docx', "PK\x03\x04PK\x05\x06" . pack('vvvvVVv', 0, 0, 1, 1, 0xFFFFFFFF, 0xFFFFFFF0, 0)],
            'an OLE header only' => ['doc', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"],
            'an OLE file going round in circles' => ['doc', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 22) . "\x09\0" . str_repeat("\0", 4096)],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_other_and_damaged_files_are_refused(string $extension, string $file): void
    {
        $this->assertSame(Inspector::NOT_THE_TYPE, $this->problem($extension, $file));
    }

    public function test_archives_installers_macros_and_passwords_are_refused(): void
    {
        $this->assertSame(Inspector::NOT_THE_TYPE, $this->problem('docx', $this->zip(['virus.exe', 'word.txt'])));
        $this->assertSame(Inspector::NOT_THE_TYPE, $this->problem('doc', $this->ole(['SummaryInformation' => 'installer'])));
        $this->assertSame(Inspector::HAS_MACROS, $this->problem('docx', $this->zip(['[Content_Types].xml', 'word/document.xml', 'word/vbaProject.bin'])));
        $this->assertSame(Inspector::HAS_MACROS, $this->problem('doc', $this->ole(['WordDocument' => 'x', '_VBA_PROJECT' => 'x'])));
        $this->assertSame(Inspector::PROTECTED, $this->problem('xlsx', $this->ole(['EncryptionInfo' => 'x', 'EncryptedPackage' => 'x'])));
    }

    public function test_only_a_little_of_a_large_file_is_read(): void
    {
        // Over 7 MB, where an OLE file's sector table no longer fits in its header.
        $slides = $this->ole(['PowerPoint Document' => random_bytes(9_000_000)]);
        $this->assertNull($this->problem('ppt', $slides));
        $this->assertLessThan(600_000, $this->bytesRead);
        $this->assertNull($this->problem('pdf', $this->pdf(str_repeat('x', 5_000_000))));
        $this->assertLessThan(70_000, $this->bytesRead);
    }

    public function test_file_names_are_made_safe(): void
    {
        $this->assertSame('docx', MaterialFileTypes::extensionOf('Week 1.DOCX'));
        $this->assertNull(MaterialFileTypes::extensionOf('notes.pdf.exe'));
        $this->assertNull(MaterialFileTypes::extensionOf('notes'));
        $this->assertSame('passwd.pdf', MaterialFileTypes::safeName('../../etc/passwd.pdf', 'pdf'));
        $this->assertSame('Leçon 1 a b.pdf', MaterialFileTypes::safeName("C:\\docs\\Leçon 1\r\n a\"b.pdf", 'pdf'));
        $this->assertSame('document.pdf', MaterialFileTypes::safeName('...pdf', 'pdf'));
        $this->assertSame(154, mb_strlen(MaterialFileTypes::safeName(str_repeat('é', 250) . '.pdf', 'pdf')));
    }
}
