<?php

namespace Bherila\GenAiLaravel\Tests\Feature;

use Bherila\GenAiLaravel\Exceptions\GenAiFatalException;
use Bherila\GenAiLaravel\Exceptions\GenAiFileTooLargeException;
use Bherila\GenAiLaravel\FileConversion\ConversionLimits;
use Bherila\GenAiLaravel\FileConversion\IsolatedConverter;
use Bherila\GenAiLaravel\FileConversion\SpreadsheetToText;
use Bherila\GenAiLaravel\FileConversion\SpreadsheetTruncation;
use Orchestra\Testbench\TestCase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * The point of isolation is not that a limit trips — ConversionLimits already
 * trips limits. It is that when hostile input beats every in-process ceiling,
 * the *kernel* stops it, the upload is rejected, and the worker that accepted
 * it is still alive to say so.
 *
 * So these tests assert on the worker's survival, not just on the exception.
 */
final class IsolatedConverterTest extends TestCase
{
    private const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    protected function setUp(): void
    {
        parent::setUp();

        if (! IsolatedConverter::isSupported()) {
            $this->markTestSkipped('This host cannot enforce subprocess isolation.');
        }
    }

    public function test_an_ordinary_workbook_converts_isolated_and_matches_the_in_process_result(): void
    {
        $xlsx = $this->workbook();

        $isolated = (new IsolatedConverter)->spreadsheetToText($xlsx, self::XLSX_MIME);

        $this->assertStringContainsString('=== Sheet: Invoices ===', $isolated);
        $this->assertStringContainsString("INV-001\t1200.5", $isolated);
        // A drop-in replacement, not a different converter.
        $this->assertSame(
            SpreadsheetToText::convert($xlsx, self::XLSX_MIME),
            $isolated,
        );
    }

    /** The report crosses back from the child exactly as it is made in-process. */
    public function test_an_isolated_conversion_reports_a_value_lost_at_load(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'Client');
        $spreadsheet->getActiveSheet()->setCellValue('B100', '123-45-6789');
        $path = tempnam(sys_get_temp_dir(), 'test_isolated_sparse_');
        (new XlsxWriter($spreadsheet))->save($path);
        $sparse = base64_encode((string) file_get_contents($path));
        @unlink($path);
        $limits = new ConversionLimits(maxRowsPerSheet: 10);

        $isolated = (new IsolatedConverter(limits: $limits))->spreadsheetConversion($sparse, self::XLSX_MIME);

        $this->assertSame(SpreadsheetTruncation::RowLimit, $isolated->truncation);
        $this->assertEquals(SpreadsheetToText::convertWithReport($sparse, self::XLSX_MIME, $limits), $isolated);

        $whole = (new IsolatedConverter)->spreadsheetConversion($this->workbook(), self::XLSX_MIME);
        $this->assertTrue($whole->isComplete());
        $this->assertStringContainsString("INV-001\t1200.5", $whole->text);
    }

    /**
     * The case ConversionLimits cannot cover: memory exhausted inside a parse,
     * where no ceiling in this package holds control. The child is killed by
     * its address-space cap and the upload is rejected.
     */
    public function test_a_child_that_exhausts_its_memory_cap_is_killed_and_the_upload_rejected(): void
    {
        $converter = new IsolatedConverter(
            limits: new ConversionLimits(maxSeconds: 30.0),
            // Far below what opening any workbook needs, so the cap is reached
            // inside the parse rather than by a ceiling this package checks.
            memoryLimitBytes: 8 * 1024 * 1024,
        );

        try {
            $converter->spreadsheetToText($this->workbook(), self::XLSX_MIME);
            $this->fail('Expected the memory cap to stop the conversion.');
        } catch (GenAiFileTooLargeException $e) {
            $this->assertStringContainsString('was stopped', $e->getMessage());
            $this->assertStringContainsString('worker was not affected', $e->getMessage());
        }

        // The whole promise: this process is still healthy and can keep working.
        $this->assertSame(
            'still here',
            (static fn (): string => 'still here')(),
            'The parent process must survive a killed child.',
        );
        $this->assertStringContainsString(
            '=== Sheet: Invoices ===',
            (new IsolatedConverter)->spreadsheetToText($this->workbook(), self::XLSX_MIME),
            'The worker must still be able to convert after rejecting a hostile upload.',
        );
    }

    /** A rejection the runner recognised comes back as the same exception a direct call throws. */
    public function test_a_rejected_document_reports_the_same_failure_as_an_in_process_conversion(): void
    {
        $this->expectException(GenAiFatalException::class);
        (new IsolatedConverter)->spreadsheetToText(base64_encode('not a spreadsheet'), 'text/plain');
    }

    public function test_an_oversized_document_is_refused_before_starting_the_child(): void
    {
        $converter = new IsolatedConverter(limits: new ConversionLimits(maxInputBytes: 64), phpBinary: '/not-a-php-binary');

        $this->expectException(GenAiFileTooLargeException::class);
        $this->expectExceptionMessage('exceeds the conversion input limit');
        $converter->spreadsheetToText($this->workbook(), self::XLSX_MIME);
    }

    /**
     * The child's temp dir is one the parent makes and removes, so a child
     * killed before it can clean up leaves nothing behind. The stand-in for
     * PHP writes into the temp dir it was given, the way a conversion's work
     * dir would be, then kills itself.
     */
    public function test_a_killed_child_leaves_nothing_in_the_temp_dir(): void
    {
        $record = (string) tempnam(sys_get_temp_dir(), 'test_isolated_record_');
        $php = (string) tempnam(sys_get_temp_dir(), 'test_isolated_php_');
        file_put_contents($php, implode("\n", [
            '#!/bin/sh',
            'dir="${2#sys_temp_dir=}"',
            'mkdir "$dir/genai_word_left_behind" && echo tenant > "$dir/genai_word_left_behind/input"',
            'printf %s "$dir" > '.escapeshellarg($record),
            'kill -9 $$',
        ])."\n");
        chmod($php, 0700);

        try {
            (new IsolatedConverter(phpBinary: $php))->wordDocumentToPdf(base64_encode('a document'), 'application/rtf');
            $this->fail('A child that was killed reported a result.');
        } catch (GenAiFileTooLargeException $e) {
            $this->assertStringContainsString('was stopped', $e->getMessage());
        } finally {
            $scratch = (string) file_get_contents($record);
            @unlink($record);
            @unlink($php);
        }

        $this->assertStringStartsWith(sys_get_temp_dir().'/genai_isolated_', $scratch, 'The child was given a temp dir of its own.');
        $this->assertDirectoryDoesNotExist($scratch);
    }

    public function test_a_word_conversion_runs_in_a_temp_dir_that_is_removed(): void
    {
        $before = glob(sys_get_temp_dir().'/genai_{isolated,word}_*', GLOB_BRACE) ?: [];

        $pdf = (new IsolatedConverter)->wordDocumentToPdf(base64_encode('{\rtf1\ansi{\fonttbl{\f0 Times;}}\f0 A letter.\par}'), 'application/rtf');

        $this->assertStringStartsWith('%PDF-', (string) base64_decode($pdf, true));
        $this->assertSame($before, glob(sys_get_temp_dir().'/genai_{isolated,word}_*', GLOB_BRACE) ?: []);
    }

    /** @return string base64 of a small, entirely ordinary workbook */
    private function workbook(): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Invoices');
        $sheet->fromArray([
            ['Invoice', 'Amount'],
            ['INV-001', 1200.50],
            ['INV-002', 3400.00],
        ]);

        $tmp = tempnam(sys_get_temp_dir(), 'test_isolated_');
        (new XlsxWriter($spreadsheet))->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        $spreadsheet->disconnectWorksheets();

        return base64_encode($bytes);
    }
}
