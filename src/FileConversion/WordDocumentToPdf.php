<?php

namespace Bherila\GenAiLaravel\FileConversion;

use Bherila\GenAiLaravel\Exceptions\GenAiFatalException;
use Bherila\GenAiLaravel\Exceptions\GenAiFileTooLargeException;
use Bherila\GenAiLaravel\FileLimits;
use Dompdf\Dompdf;
use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\Element\Image;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\Media;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Style;

/**
 * Converts Word-format documents (doc, docx, odt, rtf) into PDF bytes so they
 * can be sent as provider-native document blocks.
 *
 * Anthropic accepts only PDF and plain text, and Gemini only gets real vision
 * understanding on PDF. Rendering through PhpWord → PDF preserves layout, fonts,
 * and tables — so the model sees the same document the author did, rather than
 * a stripped text extract.
 *
 * Requires phpoffice/phpword *and* dompdf/dompdf. Both are declared as
 * `suggest` entries — isAvailable() returns false when either is missing and
 * the client falls back to the standard upfront error. PhpWord can also render
 * through mpdf or TCPDF, but they are never used here: PhpWord's intermediate
 * HTML can carry markup the document smuggled into it, and those renderers
 * fetch the URLs it names. Before that HTML is written, the values PhpWord
 * copies into it unescaped are cleaned (DocumentMarkupSanitizer) and its output
 * escaping is turned on for the document's text. Dompdf then runs with remote
 * loading off, only raster `data:` images allowed, and a chroot, font
 * directory and font cache of its own (HardenedDomPdfWriter).
 *
 * Each conversion runs in a fresh private directory that is removed
 * afterwards. PhpWord's temp dir points into it for the duration, so the
 * images it extracts stay in it. PhpWord's MsDoc reader ignores that setting
 * and writes a `.doc`'s pictures to the system temp dir as `PHPWord_MsDoc*`;
 * the ones the loaded document draws are deleted afterwards. When reading a
 * `.doc` fails part way, the ones that appeared while it was being read are
 * deleted instead, which in that window could include another process's.
 *
 * Not safe to run concurrently within one process. PhpWord's temp dir, ZIP
 * backend, output escaping and default font are process-wide static settings,
 * set for the duration of a conversion and then restored (a document's own
 * default font would otherwise apply to every later conversion), and its
 * style and media registries are emptied afterwards. Two conversions
 * interleaved in one process (Octane or Swoole coroutines, Fibers) would see
 * each other's settings. Convert through IsolatedConverter there: each
 * conversion runs in a child process of its own.
 */
final class WordDocumentToPdf
{
    /**
     * MIME types this converter can render to PDF.
     *
     * @return list<string>
     */
    public static function supportedMimeTypes(): array
    {
        return [
            'application/msword', // .doc (PhpWord's MsDoc reader — limited but usable for text)
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document', // .docx
            'application/vnd.oasis.opendocument.text', // .odt
            'application/rtf',
            'text/rtf',
        ];
    }

    public static function supports(string $mimeType): bool
    {
        return in_array($mimeType, self::supportedMimeTypes(), true);
    }

    /**
     * True when phpoffice/phpword and dompdf/dompdf are both installed.
     */
    public static function isAvailable(): bool
    {
        return class_exists(IOFactory::class) && class_exists(Dompdf::class);
    }

    /**
     * Decode base64 Word-doc bytes and return a base64-encoded PDF rendering.
     *
     * Returned value is ready to drop into a `document` content block with
     * mime_type `application/pdf`.
     */
    public static function convert(string $base64, string $mimeType, ?ConversionLimits $limits = null): string
    {
        $limits ??= ConversionLimits::fromConfig();
        $deadline = microtime(true) + $limits->maxSeconds;

        if (! class_exists(IOFactory::class)) {
            throw new GenAiFatalException(
                'WordDocumentToPdf requires phpoffice/phpword. Install with: '
                .'composer require phpoffice/phpword'
            );
        }

        if (! class_exists(Dompdf::class)) {
            throw new GenAiFatalException(
                'WordDocumentToPdf requires dompdf/dompdf. Install with: composer require dompdf/dompdf. '
                .'mpdf/mpdf and tecnickcom/tcpdf are not used: they fetch URLs a document can smuggle into the HTML PhpWord renders.'
            );
        }

        if (! self::supports($mimeType)) {
            throw new GenAiFatalException(sprintf(
                'WordDocumentToPdf cannot convert %s. Supported MIME types: %s.',
                $mimeType === '' ? '(no MIME type)' : $mimeType,
                implode(', ', self::supportedMimeTypes()),
            ));
        }

        $bytes = base64_decode($base64, true);
        if ($bytes === false) {
            throw new GenAiFatalException('WordDocumentToPdf: input is not valid base64.');
        }

        // This bounds the compressed upload, not what a DOCX or ODT unpacks
        // into — see ConversionLimits for why that is not a defence against a
        // hostile file. The archive checks below are.
        if (strlen($bytes) > $limits->maxInputBytes) {
            throw new GenAiFileTooLargeException(
                sprintf(
                    'WordDocumentToPdf: document is %s, above the %s conversion limit. '
                    .'Raise ConversionLimits::$maxInputBytes to accept documents this large.',
                    FileLimits::humanBytes(strlen($bytes)),
                    FileLimits::humanBytes($limits->maxInputBytes),
                ),
                actualBytes: strlen($bytes),
                limitBytes: $limits->maxInputBytes,
            );
        }

        $readerName = self::readerNameForMime($mimeType);
        $isArchive = in_array($readerName, ['Word2007', 'ODText'], true);
        // DOCX and ODT are ZIP containers, and PhpWord materialises their
        // contents before any ceiling here can run. The archive's own central
        // directory is the only thing that can refuse a bomb in time, so a
        // DOCX or ODT whose directory cannot be read is refused rather than
        // opened unchecked. A legacy .doc or .rtf is not an archive, so
        // unreadable bounds mean "not applicable" for those.
        $bounds = ZipBounds::read($bytes);
        if ($bounds === null && $isArchive) {
            throw new GenAiFatalException(
                'WordDocumentToPdf: the document archive\'s central directory could not be read, '
                .'so its size and entry names cannot be checked before it is opened.'
            );
        }
        $limits->assertArchiveWithinBounds($bounds, 'document');

        $workDir = TempDirectory::create('genai_word_', 'WordDocumentToPdf');
        $inputTmp = $workDir.'/input';
        $outputTmp = $workDir.'/output.pdf';
        $previousTempDir = Settings::getTempDir();
        $previousZipClass = Settings::getZipClass();
        $previousEscaping = Settings::isOutputEscapingEnabled();
        $previousFont = [Settings::getDefaultFontName(), Settings::getDefaultFontSize(), Settings::getDefaultFontColor()];
        $msDocPictures = [];

        try {
            if (file_put_contents($inputTmp, $bytes) === false) {
                throw new GenAiFatalException('WordDocumentToPdf: failed to write temp input file.');
            }

            // PhpWord's Word2007 reader loads images as it reads, and an image
            // whose relationship is external is fetched from wherever it
            // points: a URL (SSRF) or a local file. Every external
            // relationship goes before the reader sees the file. Every
            // archive's entry names are checked as libzip reads them, since
            // PhpWord extracts an image to its temp dir under the entry's
            // name, then reads and deletes that path. An archive that cannot
            // be checked is refused rather than read unchecked.
            if ($readerName === 'Word2007') {
                WordArchiveSanitizer::sanitizeFile($inputTmp, $limits);
            } elseif ($readerName === 'ODText') {
                WordArchiveSanitizer::assertSafeArchive($inputTmp, $limits);
            }

            $phpWordTemp = TempDirectory::createIn($workDir, 'phpword', 'WordDocumentToPdf');
            $chroot = TempDirectory::createIn($workDir, 'chroot', 'WordDocumentToPdf');
            $rendererTemp = TempDirectory::createIn($workDir, 'dompdf', 'WordDocumentToPdf');
            $fontDir = TempDirectory::createIn($workDir, 'fonts', 'WordDocumentToPdf');
            Settings::setTempDir($phpWordTemp);
            // The archive was checked with ext-zip; PhpWord reads it with the
            // same library, not with the PclZip fallback a host may have set.
            Settings::setZipClass(Settings::ZIPARCHIVE);
            // PhpWord escapes the document's text in its HTML only with this
            // on, and it is off by default.
            Settings::setOutputEscapingEnabled(true);
            // A Word2007 document's default font goes into these process-wide
            // settings, so each conversion starts from PhpWord's own.
            self::setDefaultFont(Settings::DEFAULT_FONT_NAME, Settings::DEFAULT_FONT_SIZE, Settings::DEFAULT_FONT_COLOR);

            $msDocFilesBefore = $readerName === 'MsDoc' ? self::msDocTempFiles() : [];
            try {
                $phpWord = IOFactory::load($inputTmp, $readerName);
            } catch (\Throwable $e) {
                // The reader writes each picture before it adds it, so a
                // picture it then rejects is left behind, and the document
                // that named it is gone.
                $leaked = $readerName === 'MsDoc' ? array_values(array_diff(self::msDocTempFiles(), $msDocFilesBefore)) : [];
                foreach ($leaked as $file) {
                    @unlink($file);
                }

                throw new GenAiFatalException(
                    'WordDocumentToPdf: failed to read document — '.self::withoutPath($e->getMessage(), $workDir, $leaked),
                    0,
                    $e,
                );
            }

            if ($readerName === 'MsDoc') {
                $msDocPictures = self::msDocPictureFiles($phpWord);
            }
            DocumentMarkupSanitizer::sanitize($phpWord, $readerName);

            // Neither PhpWord nor the PDF renderer can be interrupted from here,
            // so the budget is checked between them: a document that already
            // spent it parsing does not also get to spend it rendering.
            self::assertBudgetRemaining($deadline, $limits, 'reading the document');

            try {
                (new HardenedDomPdfWriter($phpWord, $chroot, $rendererTemp, $fontDir))->renderTo($outputTmp);
            } catch (\Throwable $e) {
                throw new GenAiFatalException(
                    'WordDocumentToPdf: failed to render PDF — '.self::withoutPath($e->getMessage(), $workDir),
                    0,
                    $e,
                );
            }

            self::assertBudgetRemaining($deadline, $limits, 'rendering the PDF');

            $pdfBytes = file_get_contents($outputTmp);
            if ($pdfBytes === false || $pdfBytes === '') {
                throw new GenAiFatalException('WordDocumentToPdf: renderer produced an empty PDF.');
            }

            if (strlen($pdfBytes) > $limits->maxOutputBytes) {
                throw new GenAiFileTooLargeException(
                    sprintf(
                        'WordDocumentToPdf: rendered PDF is %s, above the %s conversion limit.',
                        FileLimits::humanBytes(strlen($pdfBytes)),
                        FileLimits::humanBytes($limits->maxOutputBytes),
                    ),
                    actualBytes: strlen($pdfBytes),
                    limitBytes: $limits->maxOutputBytes,
                );
            }

            return base64_encode($pdfBytes);
        } finally {
            Settings::setTempDir($previousTempDir);
            Settings::setZipClass($previousZipClass);
            Settings::setOutputEscapingEnabled($previousEscaping);
            self::setDefaultFont(...$previousFont);
            Style::resetStyles();
            Media::resetElements();
            TempDirectory::remove($workDir);
            foreach ($msDocPictures as $picture) {
                @unlink($picture);
            }
        }
    }

    /**
     * The files PhpWord's MsDoc reader made for this document's pictures. It
     * writes each picture to `tempnam(sys_get_temp_dir(), 'PHPWord_MsDoc')`
     * plus an extension, whatever PhpWord's own temp dir is set to, and never
     * deletes either file. Only the pictures this document draws are named,
     * so another process's conversion keeps its own.
     *
     * @return list<string>
     */
    private static function msDocPictureFiles(PhpWord $phpWord): array
    {
        $tempDir = realpath(sys_get_temp_dir());
        $files = [];
        $containers = $phpWord->getSections();
        while ($containers !== []) {
            $container = array_pop($containers);
            foreach ($container->getElements() as $element) {
                if ($element instanceof AbstractContainer) {
                    $containers[] = $element;
                }
                if (! $element instanceof Image) {
                    continue;
                }
                $source = $element->getSource();
                if (preg_match('/^(PHPWord_MsDoc[A-Za-z0-9]+)\.[A-Za-z0-9]{1,5}$/', basename($source), $match) !== 1
                    || $tempDir === false || realpath(dirname($source)) !== $tempDir) {
                    continue;
                }
                $files[] = $source;
                $files[] = dirname($source).DIRECTORY_SEPARATOR.$match[1];
            }
        }

        return $files;
    }

    /**
     * The picture files in the system temp dir that PhpWord's MsDoc reader
     * may have written.
     *
     * @return list<string>
     */
    private static function msDocTempFiles(): array
    {
        return glob(rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'PHPWord_MsDoc*') ?: [];
    }

    private static function setDefaultFont(string $name, int|float $size, string $color): void
    {
        Settings::setDefaultFontName($name);
        Settings::setDefaultFontSize($size);
        Settings::setDefaultFontColor($color);
    }

    /**
     * A library's message with this conversion's private directory, and any
     * temp file it names, taken out, so a caller that shows or logs it does
     * not learn the server's temp paths.
     *
     * @param  list<string>  $tempFiles
     */
    private static function withoutPath(string $message, string $workDir, array $tempFiles = []): string
    {
        // Longest first, so a name is not cut off where a shorter one ends.
        usort($tempFiles, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $message = str_replace($tempFiles, '<temp file>', $message);

        return str_replace([$workDir, (string) realpath($workDir)], '<conversion dir>', $message);
    }

    /**
     * Abort a conversion that has already outrun its wall-clock budget.
     *
     * @param  float  $deadline  microtime(true) value the conversion must finish by.
     * @param  string  $stage  What has just completed, named in the error.
     *
     * @throws GenAiFatalException
     */
    private static function assertBudgetRemaining(float $deadline, ConversionLimits $limits, string $stage): void
    {
        if (microtime(true) <= $deadline) {
            return;
        }

        throw new GenAiFatalException(sprintf(
            'WordDocumentToPdf: conversion exceeded its %.0fs budget while %s. '
            .'Raise ConversionLimits::$maxSeconds, or convert this document out of band.',
            $limits->maxSeconds,
            $stage,
        ));
    }

    private static function readerNameForMime(string $mimeType): string
    {
        return match ($mimeType) {
            'application/msword' => 'MsDoc',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'Word2007',
            'application/vnd.oasis.opendocument.text' => 'ODText',
            'application/rtf', 'text/rtf' => 'RTF',
            default => 'Word2007',
        };
    }
}
