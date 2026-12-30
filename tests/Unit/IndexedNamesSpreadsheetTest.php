<?php

namespace Bherila\GenAiLaravel\Tests\Unit;

use Bherila\GenAiLaravel\FileConversion\IndexedNamesSpreadsheet;
use Bherila\GenAiLaravel\FileConversion\SpreadsheetToText;
use Bherila\GenAiLaravel\FileConversion\XlsxPartRecorder;
use Orchestra\Testbench\TestCase;
use PhpOffice\PhpSpreadsheet\NamedFormula;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;

final class IndexedNamesSpreadsheetTest extends TestCase
{
    /** @return array<string, array{string, string|null, string|null}> */
    public static function lookups(): array
    {
        return [
            'of the workbook and of one sheet' => ['Rate', '$A$1', '$A$2'],
            'in other capitals' => ['rATE', '$A$1', '$A$2'],
            'of one sheet' => ['Only_Second', null, '$A$3'],
            'after its sheet' => ["'Second one'!Only_Second", null, '$A$3'],
            'with an accent' => ['índice.1', '=1+1', '=1+1'],
            'a cell' => ['A1', null, null],
            'nothing' => ['', null, null],
        ];
    }

    #[DataProvider('lookups')]
    public function test_it_finds_the_names_that_phpspreadsheet_finds(string $name, ?string $onFirst, ?string $onSecond): void
    {
        foreach ([new Spreadsheet, new IndexedNamesSpreadsheet] as $workbook) {
            $first = $workbook->getActiveSheet()->setTitle('First');
            $second = $workbook->createSheet()->setTitle('Second one');
            $workbook->addDefinedName(new NamedRange('Rate', $first, '$A$1'));
            $workbook->addDefinedName(new NamedRange('Rate', $second, '$A$2', true, $second));
            $workbook->addDefinedName(new NamedRange('Only_Second', $second, '$A$3', true, $second));
            $workbook->addDefinedName(new NamedFormula('Índice.1', $first, '=1+1'));

            $this->assertSame($onFirst, $workbook->getDefinedName($name, $first)?->getValue(), $workbook::class);
            $this->assertSame($onSecond, $workbook->getDefinedName($name, $second)?->getValue(), $workbook::class);
        }
    }

    public function test_a_removed_name_is_no_longer_found(): void
    {
        $workbook = new IndexedNamesSpreadsheet;
        $workbook->addDefinedName(new NamedRange('Rate', $workbook->getActiveSheet(), '$A$1'));
        $workbook->removeDefinedName('Rate');

        $this->assertNull($workbook->getDefinedName('Rate'));
    }

    public function test_a_missing_name_is_answered_without_reading_the_others(): void
    {
        $workbook = new IndexedNamesSpreadsheet;
        $sheet = $workbook->getActiveSheet();
        $name = new class('Rate', $sheet, '$A$1') extends NamedRange
        {
            public int $reads = 0;

            public function getName(): string
            {
                $this->reads++;

                return parent::getName();
            }
        };
        $workbook->addDefinedName($name);
        $name->reads = 0;

        $this->assertNull($workbook->getDefinedName('B2', $sheet));
        $this->assertSame(0, $name->reads);
        $this->assertSame($name, $workbook->getDefinedName('Rate', $sheet));
        $this->assertGreaterThan(0, $name->reads);
    }

    public function test_the_excel_reader_loads_into_it_and_formulas_still_use_the_names(): void
    {
        $workbook = new Spreadsheet;
        $sheet = $workbook->getActiveSheet()->setTitle('Sums');
        $sheet->fromArray([[2, 3, '=A1*Factor'], [4, 5, '=SUM(A1:B2)']]);
        $workbook->addNamedRange(new NamedRange('Factor', $sheet, '$B$1'));
        $path = (string) tempnam(sys_get_temp_dir(), 'genai_names_');

        try {
            $writer = new Xlsx($workbook);
            // Without stored results, so the conversion has to calculate them.
            $writer->setPreCalculateFormulas(false);
            $writer->save($path);
            $loaded = (new XlsxPartRecorder)->load($path);
            $bytes = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }

        $this->assertInstanceOf(IndexedNamesSpreadsheet::class, $loaded);
        $this->assertNotNull($loaded->getDefinedName('Factor'));
        $this->assertSame(
            "=== Sheet: Sums ===\n2\t3\t6\n4\t5\t14\n",
            SpreadsheetToText::convert(base64_encode($bytes), SpreadsheetToText::supportedMimeTypes()[0]),
        );
    }
}
