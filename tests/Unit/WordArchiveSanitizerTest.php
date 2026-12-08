<?php

namespace Bherila\GenAiLaravel\Tests\Unit;

use Bherila\GenAiLaravel\Clients\GeminiClient;
use Bherila\GenAiLaravel\Exceptions\GenAiFatalException;
use Bherila\GenAiLaravel\FileConversion\ConversionLimits;
use Bherila\GenAiLaravel\FileConversion\DocumentFontsRefusedMetrics;
use Bherila\GenAiLaravel\FileConversion\HardenedDomPdfWriter;
use Bherila\GenAiLaravel\FileConversion\WordArchiveSanitizer;
use Bherila\GenAiLaravel\FileConversion\WordDocumentToPdf;
use Composer\Autoload\ClassLoader;
use Dompdf\Dompdf;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ZipArchive;

/**
 * PhpWord reads a .docx with image loading on, and for an image whose
 * relationship is `TargetMode="External"` it loads the target itself: a URL is
 * fetched by the server and a local file ends up in the PDF. The documents are
 * built here; `http` and `https` are served by a recording stream wrapper, so a
 * fetch is seen and nothing leaves the process.
 */
class WordArchiveSanitizerTest extends TestCase
{
    private const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    private const REMOTE_IMAGE = 'https://ssrf-probe.invalid/pixel.gif';

    protected function setUp(): void
    {
        parent::setUp();

        RecordingRemoteHost::$opened = [];
    }

    /**
     * Where a document can keep its external relationship, and the target.
     *
     * PhpWord reads every non-directory entry under `word/_rels/` as a
     * relationships part, whatever its suffix, keyed by the name without
     * `.xml.rels`, and a later entry replaces an earlier one with that key.
     *
     * @return array<string, array{string, string}>
     */
    public static function placements(): array
    {
        return [
            'the document part, over https' => ['document.xml.rels', self::REMOTE_IMAGE],
            'the document part, over http' => ['document.xml.rels', 'http://ssrf-probe.invalid/pixel.gif'],
            'a suffix-less word/_rels/document' => ['suffix-less document', self::REMOTE_IMAGE],
            'a later entry with the document key' => ['duplicate document key', self::REMOTE_IMAGE],
            'a suffix-less header part' => ['suffix-less header', self::REMOTE_IMAGE],
        ];
    }

    #[DataProvider('placements')]
    public function test_an_external_image_is_never_fetched_and_the_embedded_image_still_renders(string $placement, string $target): void
    {
        $docx = $this->docxWithExternalImage($placement, $target);

        $pdf = $this->withRecordingRemoteHost(
            fn (): string => (string) base64_decode(WordDocumentToPdf::convert(base64_encode($docx), self::DOCX_MIME), true),
        );

        $this->assertSame([], RecordingRemoteHost::$opened);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(1, $this->imageCount($pdf), 'The image inside the archive is drawn, and only that one.');
    }

    public function test_a_local_file_named_as_an_external_image_never_reaches_the_pdf(): void
    {
        $local = (string) tempnam(sys_get_temp_dir(), 'genai-local-secret-');
        $image = imagecreatetruecolor(7, 3);
        $this->assertNotFalse($image);
        imagegif($image, $local);

        try {
            $docx = $this->docxWithExternalImage('document.xml.rels', 'file://'.$local);
            $pdf = (string) base64_decode(WordDocumentToPdf::convert(base64_encode($docx), self::DOCX_MIME), true);
        } finally {
            @unlink($local);
        }

        $this->assertSame(1, $this->imageCount($pdf), 'Only the image inside the archive is drawn, not the local file.');
    }

    public function test_gemini_inline_files_are_cleaned_by_the_converter_itself(): void
    {
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'ok']]]]],
        ])]);
        $docx = $this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE);

        $this->withRecordingRemoteHost(function () use ($docx): void {
            (new GeminiClient(apiKey: 'test'))->converseWithInlineFile(base64_encode($docx), self::DOCX_MIME, 'Summarize.');
        });

        $this->assertSame([], RecordingRemoteHost::$opened);
        $sent = Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'generativelanguage'));
        $this->assertCount(1, $sent);
        $parts = $sent->first()[0]->data()['contents'][0]['parts'] ?? [];
        $pdfs = array_values(array_filter($parts, fn (array $part): bool => ($part['inline_data']['mime_type'] ?? '') === 'application/pdf'));
        $this->assertCount(1, $pdfs);
        $this->assertSame(1, $this->imageCount((string) base64_decode($pdfs[0]['inline_data']['data'], true)));
    }

    public function test_external_relationships_are_removed_from_every_part_and_internal_ones_kept(): void
    {
        $docx = $this->withArchive($this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE), function (ZipArchive $zip): void {
            $zip->addFromString(
                'word/_rels/header1.xml.rels',
                '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rIdHeaderRemote" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="file:///etc/passwd" TargetMode=" external "/>'
                .'<Other Id="rIdOddlyNamed" Target="http://ssrf-probe.invalid/odd" TargetMode="External"/>'
                .'</Relationships>',
            );
        });

        $parts = $this->relationshipsParts(WordArchiveSanitizer::withoutExternalRelationships($docx));

        $this->assertArrayHasKey('word/_rels/document.xml.rels', $parts);
        $this->assertStringNotContainsString('TargetMode', $parts['word/_rels/document.xml.rels']);
        $this->assertStringNotContainsString('ssrf-probe', $parts['word/_rels/document.xml.rels']);
        $this->assertStringContainsString('media/', $parts['word/_rels/document.xml.rels'], 'The embedded image relationship stays.');
        $this->assertArrayHasKey('word/_rels/header1.xml.rels', $parts);
        $this->assertStringNotContainsString('rIdHeaderRemote', $parts['word/_rels/header1.xml.rels']);
        $this->assertStringNotContainsString('rIdOddlyNamed', $parts['word/_rels/header1.xml.rels']);
    }

    public function test_a_document_with_no_external_relationship_is_passed_through_unchanged(): void
    {
        $word = new PhpWord;
        $word->addSection()->addText('Nothing external here.');
        $docx = $this->save($word);

        $this->assertSame($docx, WordArchiveSanitizer::withoutExternalRelationships($docx));
    }

    public function test_a_corrupt_archive_is_refused_rather_than_converted(): void
    {
        $corrupt = 'PK not really a zip archive';
        $path = $this->tempFile($corrupt);
        try {
            WordArchiveSanitizer::sanitizeFile($path);
            $this->fail('The sanitizer passed an archive it cannot open.');
        } catch (GenAiFatalException $e) {
            $this->assertStringContainsString('not a readable Word archive', $e->getMessage());
        } finally {
            @unlink($path);
        }

        $this->expectException(GenAiFatalException::class);
        $this->expectExceptionMessage('central directory could not be read');

        WordDocumentToPdf::convert(base64_encode($corrupt), self::DOCX_MIME);
    }

    // ── Entry names that climb out of PhpWord's temp dir ─────────────────────

    /**
     * PhpWord extracts an embedded image to `<temp dir>/word/<Target>`, then
     * reads and deletes that path. An entry libzip names `word/../../<file>`
     * therefore puts a file outside the temp dir into the PDF and deletes it.
     * ZipBounds reads the raw name, but libzip takes the Info-ZIP Unicode Path
     * extra field (0x7075) over it.
     */
    public function test_an_entry_libzip_names_through_a_unicode_path_field_is_refused(): void
    {
        [$victim, $original] = $this->victimFile();

        try {
            $refusal = $this->conversionRefusal($this->docxClimbingTo($victim, unicodePathField: true), self::DOCX_MIME);

            $this->assertFileExists($victim, 'The file outside the temp dir was deleted.');
            $this->assertSame($original, file_get_contents($victim));
            $this->assertNotNull($refusal, 'The document was converted instead of refused.');
            $this->assertStringContainsString('outside its own root', $refusal);
        } finally {
            @unlink($victim);
        }
    }

    /**
     * A fake end-of-directory record in the archive comment, with an offset
     * ZipBounds cannot follow, leaves it with no bounds at all. libzip finds
     * the real record and opens the archive regardless.
     */
    public function test_a_docx_whose_directory_the_preflight_cannot_read_is_refused(): void
    {
        $docx = $this->rebuiltZip($this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE), comment: $this->fakeEndOfDirectory());

        $this->assertConversionRefused($docx, self::DOCX_MIME, 'central directory could not be read');
    }

    public function test_a_fake_end_of_directory_record_does_not_hide_an_entry_that_climbs_out(): void
    {
        [$victim, $original] = $this->victimFile();

        try {
            $refusal = $this->conversionRefusal($this->docxClimbingTo($victim, unicodePathField: false, comment: $this->fakeEndOfDirectory()), self::DOCX_MIME);

            $this->assertFileExists($victim, 'The file outside the temp dir was deleted.');
            $this->assertSame($original, file_get_contents($victim));
            $this->assertNotNull($refusal, 'The document was converted instead of refused.');
        } finally {
            @unlink($victim);
        }
    }

    public function test_an_odt_entry_that_climbs_out_is_refused(): void
    {
        $word = new PhpWord;
        $word->addSection()->addText('An OpenDocument letter.');
        $odt = $this->save($word, 'ODText');

        $climbing = $this->rebuiltZip($odt, extra: [
            'Pictures/aa/aa/aa/x.png' => [$this->png(4, 4), 'Pictures/../../../x.png'],
        ]);

        $this->assertConversionRefused($climbing, 'application/vnd.oasis.opendocument.text', 'outside its own root');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeEntryNames(): array
    {
        return [
            'a parent segment' => ['word/../x.png'],
            'only a parent segment' => ['..'],
            'a leading slash' => ['/etc/passwd'],
            'a backslash' => ['word\\..\\x.png'],
            'a NUL' => ["word/x.png\0.xml"],
            'a drive letter' => ['C:/Windows/win.ini'],
            'an empty name' => [''],
        ];
    }

    #[DataProvider('unsafeEntryNames')]
    public function test_names_outside_the_archive_root_are_unsafe(string $name): void
    {
        $this->assertTrue(WordArchiveSanitizer::isUnsafeEntryName($name));
    }

    public function test_ordinary_office_names_are_safe(): void
    {
        foreach (['word/document.xml', '_rels/.rels', 'word/_rels/document.xml.rels', 'word/media/image1.png', 'word/media/a..b.png', '[Content_Types].xml'] as $name) {
            $this->assertFalse(WordArchiveSanitizer::isUnsafeEntryName($name), $name);
        }
    }

    public function test_the_archive_is_sized_from_libzips_view_too(): void
    {
        $path = $this->tempFile($this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE));

        try {
            $this->expectException(GenAiFatalException::class);
            WordArchiveSanitizer::assertSafeArchive($path, new ConversionLimits(maxArchiveEntries: 2));
        } finally {
            @unlink($path);
        }
    }

    // ── The renderer ─────────────────────────────────────────────────────────

    /**
     * PhpWord copies a run colour into its intermediate HTML unescaped, so a
     * document can put a real `<img>` tag in front of the renderer.
     */
    public function test_markup_smuggled_into_the_html_loads_no_url_and_no_local_file(): void
    {
        $local = (string) tempnam(sys_get_temp_dir(), 'genai-local-secret-');
        file_put_contents($local, $this->png(7, 3));

        try {
            $tags = '<img src="http://ssrf-probe.invalid/c.png"><img src="file://'.$local.'"><img src="'.$local.'">';
            $word = new PhpWord;
            $word->addSection()->addText('A letter.');
            $docx = $this->withArchive($this->save($word), function (ZipArchive $zip) use ($tags): void {
                $value = htmlspecialchars('000000">'.$tags.'<span x="', ENT_QUOTES | ENT_XML1);
                $run = '<w:p><w:r><w:rPr><w:color w:val="'.$value.'"/></w:rPr><w:t>x</w:t></w:r></w:p>';
                $document = (string) $zip->getFromName('word/document.xml');
                $zip->addFromString('word/document.xml', str_replace('<w:body>', '<w:body>'.$run, $document));
            });

            $pdf = $this->withRecordingRemoteHost(
                fn (): string => (string) base64_decode(WordDocumentToPdf::convert(base64_encode($docx), self::DOCX_MIME), true),
            );
        } finally {
            @unlink($local);
        }

        $this->assertSame([], RecordingRemoteHost::$opened);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(0, $this->imageCount($pdf), 'Neither the URL nor the local file was drawn.');
    }

    public function test_the_renderer_may_load_only_data_uris_inside_an_empty_chroot(): void
    {
        $chroot = sys_get_temp_dir();
        $options = HardenedDomPdfWriter::options($chroot, sys_get_temp_dir(), '/conversion/fonts');

        $this->assertFalse($options->getIsRemoteEnabled());
        $this->assertFalse($options->getIsPhpEnabled());
        $this->assertSame(['data://'], array_keys($options->getAllowedProtocols()));
        $this->assertSame([realpath($chroot)], $options->getChroot());
        $this->assertSame('/conversion/fonts', $options->getFontDir());
        $this->assertSame('/conversion/fonts', $options->getFontCache());
    }

    /**
     * The renderer PhpWord's save() builds is the hardened one. PhpWord 1.x
     * builds it through createExternalWriterInstance(), so this is what the
     * override has to replace.
     */
    public function test_the_writer_builds_its_renderer_with_the_hardened_options(): void
    {
        $writer = new HardenedDomPdfWriter(new PhpWord, sys_get_temp_dir(), sys_get_temp_dir(), '/conversion/fonts');

        $renderer = (new \ReflectionMethod($writer, 'createExternalWriterInstance'))->invoke($writer);

        $this->assertInstanceOf(Dompdf::class, $renderer);
        $this->assertSame('/conversion/fonts', $renderer->getOptions()->getFontDir());
        $this->assertSame('/conversion/fonts', $renderer->getOptions()->getFontCache());
        $this->assertFalse($renderer->getOptions()->getIsRemoteEnabled());
        $this->assertSame(['data://'], array_keys($renderer->getOptions()->getAllowedProtocols()));
        $this->assertSame([[HardenedDomPdfWriter::class, 'allowsDataUri']], $renderer->getOptions()->getAllowedProtocols()['data://']['rules']);
        $this->assertSame([sys_get_temp_dir()], $renderer->getOptions()->getChroot());
        $this->assertInstanceOf(DocumentFontsRefusedMetrics::class, $renderer->getFontMetrics());
        $this->assertInstanceOf(DocumentFontsRefusedMetrics::class, $renderer->getCss()->getFontMetrics());
    }

    /**
     * A style colour can close its CSS rule in PhpWord's HTML and declare an
     * `@font-face` from a `data:` URI. Dompdf installs such a font in its font
     * directory and records it in `installed-fonts.json`; in its own package
     * directory, every later render in any process would use it for that
     * family.
     */
    public function test_a_font_a_document_declares_is_never_installed_for_later_conversions(): void
    {
        $bundledFonts = dirname((string) (new \ReflectionClass(Dompdf::class))->getFileName(), 2).'/lib/fonts';
        $before = scandir($bundledFonts) ?: [];
        $font = (string) file_get_contents($bundledFonts.'/DejaVuSansMono.ttf');

        try {
            $word = new PhpWord;
            $word->addFontStyle('Smuggled', ['color' => 'FF0000']);
            $word->addSection()->addText('A letter in a smuggled font.', 'Smuggled');
            $crafted = $this->withArchive($this->save($word), function (ZipArchive $zip) use ($font): void {
                $css = "000000}@font-face{font-family:'arial';src:url(data:font/ttf;base64,".base64_encode($font).") format('truetype')}.x{color:#000000";
                $styles = (string) $zip->getFromName('word/styles.xml');
                $this->assertStringContainsString('<w:color w:val="FF0000"/>', $styles);
                $zip->addFromString('word/styles.xml', str_replace('<w:color w:val="FF0000"/>', '<w:color w:val="'.htmlspecialchars($css, ENT_QUOTES | ENT_XML1).'"/>', $styles));
            });

            $craftedPdf = (string) base64_decode(WordDocumentToPdf::convert(base64_encode($crafted), self::DOCX_MIME), true);
            $this->assertSame($before, scandir($bundledFonts) ?: [], 'Nothing was written to dompdf\'s own font directory.');
            $this->assertStringStartsWith('%PDF-', $craftedPdf);
            $this->assertStringNotContainsString('DejaVuSansMono', $craftedPdf, 'The document\'s own font was not used.');

            $plain = new PhpWord;
            $plain->addSection()->addText('A letter in the default font.');
            $cleanPdf = (string) base64_decode(WordDocumentToPdf::convert(base64_encode($this->save($plain)), self::DOCX_MIME), true);
            $this->assertStringNotContainsString('DejaVuSansMono', $cleanPdf, 'A later conversion still renders with the default font.');
        } finally {
            foreach (array_diff(scandir($bundledFonts) ?: [], $before) as $planted) {
                @unlink($bundledFonts.'/'.$planted);
            }
        }
    }

    /**
     * With dompdf missing, the converter refuses rather than falling back to
     * mpdf or TCPDF, which would fetch what the HTML names.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_only_dompdf_renders(): void
    {
        $this->assertFalse(class_exists(Dompdf::class, false), 'Dompdf must not be loaded before it is hidden.');
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $loader->setPsr4('Dompdf\\', []);
        }
        eval('namespace Mpdf; class Mpdf {}');
        $this->assertFalse(class_exists(Dompdf::class));

        $this->assertFalse(WordDocumentToPdf::isAvailable());
        $this->expectException(GenAiFatalException::class);
        $this->expectExceptionMessage('requires dompdf/dompdf');
        WordDocumentToPdf::convert(base64_encode($this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE)), self::DOCX_MIME);
    }

    // ── Temp files ───────────────────────────────────────────────────────────

    /**
     * PhpWord's MsDoc reader writes a `.doc`'s pictures to the system temp
     * dir with tempnam() whatever its own temp dir is, and never removes them.
     * The fixture is a Word 97 `.doc` with one inline JPEG.
     */
    public function test_a_doc_conversion_leaves_no_picture_files_and_spares_other_ones(): void
    {
        $pattern = sys_get_temp_dir().'/PHPWord_MsDoc*';
        $unrelated = sys_get_temp_dir().'/PHPWord_MsDoc_unrelated_'.bin2hex(random_bytes(4));
        file_put_contents($unrelated, 'not ours');
        $before = glob($pattern) ?: [];

        try {
            $doc = (string) file_get_contents(__DIR__.'/../fixtures/picture.doc');
            $pdf = (string) base64_decode(@WordDocumentToPdf::convert(base64_encode($doc), 'application/msword'), true);

            $this->assertSame(1, $this->imageCount($pdf), 'The picture is drawn.');
            $this->assertSame($before, glob($pattern) ?: [], 'No picture file is left behind.');
            $this->assertFileExists($unrelated, 'A file the conversion did not make is left alone.');
        } finally {
            @unlink($unrelated);
        }
    }

    /**
     * The MsDoc reader writes a picture to the system temp dir before it adds
     * it, so a picture it then rejects as invalid fails the read with the
     * files already written. The files that appeared during that read are
     * deleted, and the error does not name them.
     */
    public function test_a_doc_that_fails_part_way_leaves_no_picture_files(): void
    {
        $doc = (string) file_get_contents(__DIR__.'/../fixtures/picture.doc');
        $jpeg = strpos($doc, "\xFF\xD8\xFF");
        $this->assertIsInt($jpeg);
        $doc = substr_replace($doc, str_repeat("\0", 64), $jpeg + 3, 64);
        $pattern = sys_get_temp_dir().'/PHPWord_MsDoc*';
        $unrelated = sys_get_temp_dir().'/PHPWord_MsDoc_unrelated_'.bin2hex(random_bytes(4));
        file_put_contents($unrelated, 'not ours');
        $before = glob($pattern) ?: [];

        try {
            @WordDocumentToPdf::convert(base64_encode($doc), 'application/msword');
            $this->fail('A .doc with an invalid picture was converted.');
        } catch (GenAiFatalException $e) {
            $this->assertStringContainsString('Invalid image: <temp file>', $e->getMessage());
            $this->assertStringNotContainsString(sys_get_temp_dir(), $e->getMessage());
            $this->assertSame($before, glob($pattern) ?: [], 'No picture file is left behind.');
            $this->assertFileExists($unrelated);
        } finally {
            @unlink($unrelated);
        }
    }

    /**
     * Only the files a `.doc`'s own pictures were written to are deleted, so
     * a conversion in another process keeps the ones it is still reading.
     */
    public function test_only_the_picture_files_a_doc_draws_are_deleted(): void
    {
        $jpeg = function (): string {
            $image = imagecreatetruecolor(4, 4);
            $this->assertNotFalse($image);
            ob_start();
            imagejpeg($image);

            return (string) ob_get_clean();
        };
        $own = (string) tempnam(sys_get_temp_dir(), 'PHPWord_MsDoc');
        $others = (string) tempnam(sys_get_temp_dir(), 'PHPWord_MsDoc');
        $elsewhere = sys_get_temp_dir().'/genai-elsewhere-'.bin2hex(random_bytes(4));
        mkdir($elsewhere);
        foreach ([$own.'.jpg', $others.'.jpg', $elsewhere.'/PHPWord_MsDocAbc123.jpg'] as $picture) {
            file_put_contents($picture, $jpeg());
        }

        try {
            $word = new PhpWord;
            $section = $word->addSection();
            $section->addImage($own.'.jpg');
            $section->addImage($elsewhere.'/PHPWord_MsDocAbc123.jpg');

            $files = (new \ReflectionMethod(WordDocumentToPdf::class, 'msDocPictureFiles'))->invoke(null, $word);

            $this->assertSame([$own.'.jpg', $own], $files);
        } finally {
            foreach ([$own, $own.'.jpg', $others, $others.'.jpg'] as $file) {
                @unlink($file);
            }
            exec('rm -rf '.escapeshellarg($elsewhere));
        }
    }

    /**
     * The archive is checked with ext-zip, so PhpWord must read it with ext-zip
     * too, not with the PclZip fallback a host may have chosen: PclZip reads
     * entry names its own way. PhpWord loads PclZip, and defines
     * PCLZIP_TEMPORARY_DIR, the first time it uses it, so a fresh process
     * shows whether it did.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_phpwords_zip_backend_is_pinned_for_the_conversion_and_restored(): void
    {
        $docx = $this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE);
        $this->assertFalse(defined('PCLZIP_TEMPORARY_DIR'));
        Settings::setZipClass(Settings::PCLZIP);

        $pdf = (string) base64_decode(WordDocumentToPdf::convert(base64_encode($docx), self::DOCX_MIME), true);

        $this->assertFalse(defined('PCLZIP_TEMPORARY_DIR'), 'PhpWord read the archive with PclZip.');
        $this->assertSame(Settings::PCLZIP, Settings::getZipClass(), 'The host\'s choice is restored.');
        $this->assertSame(1, $this->imageCount($pdf));
    }

    /**
     * PhpWord names the file it was reading in some errors, here an image
     * whose part is missing: `zip://<path>#word/media/gone.png`.
     */
    public function test_a_failure_does_not_name_the_conversion_directory(): void
    {
        $word = new PhpWord;
        $word->addSection()->addText('A letter.');
        $docx = $this->withArchive($this->save($word), function (ZipArchive $zip): void {
            $rels = (string) $zip->getFromName('word/_rels/document.xml.rels');
            $zip->addFromString('word/_rels/document.xml.rels', str_replace('</Relationships>', '<Relationship Id="rIdGone" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/gone.png"/></Relationships>', $rels));
            $document = (string) $zip->getFromName('word/document.xml');
            $zip->addFromString('word/document.xml', str_replace('</w:body>', '<w:p><w:r><w:pict><v:shape><v:imagedata r:id="rIdGone"/></v:shape></w:pict></w:r></w:p></w:body>', $document));
        });

        try {
            WordDocumentToPdf::convert(base64_encode($docx), self::DOCX_MIME);
            $this->fail('A document whose image part is missing was converted.');
        } catch (GenAiFatalException $e) {
            $this->assertStringContainsString('word/media/gone.png', $e->getMessage(), 'The error still says what failed.');
            $this->assertStringNotContainsString('genai_word_', $e->getMessage());
        }
    }

    public function test_a_conversion_leaves_nothing_behind_and_restores_phpwords_temp_dir(): void
    {
        $hostTemp = sys_get_temp_dir().'/genai-host-temp-'.bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($hostTemp));
        $before = glob(sys_get_temp_dir().'/genai_word_*') ?: [];
        $previous = Settings::getTempDir();
        Settings::setTempDir($hostTemp);

        try {
            WordDocumentToPdf::convert(base64_encode($this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE)), self::DOCX_MIME);

            $this->assertSame($hostTemp, Settings::getTempDir(), 'The host\'s PhpWord temp dir is restored.');
            $this->assertSame([], array_values(array_diff(scandir($hostTemp) ?: [], ['.', '..'])), 'Nothing was extracted into the host\'s temp dir.');
            $this->assertSame($before, glob(sys_get_temp_dir().'/genai_word_*') ?: [], 'The conversion\'s own directory is removed.');
        } finally {
            Settings::setTempDir($previous);
            exec('rm -rf '.escapeshellarg($hostTemp));
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unreadableRelationships(): array
    {
        return [
            'not well-formed' => ['<Relationships><Relationship Id="rId1"', 'not well-formed XML'],
            'a document type declaration' => [
                '<?xml version="1.0"?><!DOCTYPE Relationships [<!ENTITY m "External">]>'
                .'<Relationships><Relationship Id="rIdRemote" Target="'.self::REMOTE_IMAGE.'" TargetMode="&m;"/></Relationships>',
                'declares a document type',
            ],
            'larger than any real one' => [
                // Distinct numbers, so the archive's compression ratio stays
                // ordinary and the part, not the archive, is what is refused.
                '<Relationships>'.implode(' ', range(1, 200_000)).'</Relationships>',
                'too large to check',
            ],
        ];
    }

    #[DataProvider('unreadableRelationships')]
    public function test_a_relationships_part_that_cannot_be_checked_is_refused(string $xml, string $reason): void
    {
        $docx = $this->withArchive($this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE), function (ZipArchive $zip) use ($xml): void {
            $zip->addFromString('word/_rels/document.xml.rels', $xml);
        });

        $this->expectException(GenAiFatalException::class);
        $this->expectExceptionMessage($reason);

        $this->withRecordingRemoteHost(fn (): string => WordDocumentToPdf::convert(base64_encode($docx), self::DOCX_MIME));
    }

    public function test_two_entries_with_one_name_are_refused(): void
    {
        $docx = $this->withArchive($this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE), function (ZipArchive $zip): void {
            // Same length as the real name, renamed below in the raw bytes,
            // which no ZIP library will write on purpose.
            $zip->addFromString('word/_rels/documenX.xml.rels', '<Relationships/>');
        });
        $docx = str_replace('word/_rels/documenX.xml.rels', 'word/_rels/document.xml.rels', $docx);

        $path = $this->tempFile($docx);
        try {
            WordArchiveSanitizer::sanitizeFile($path);
            $this->fail('An archive naming one relationships part twice was not refused.');
        } catch (GenAiFatalException $e) {
            $this->assertStringContainsString('more than once', $e->getMessage());
        } finally {
            @unlink($path);
        }

        $this->expectException(GenAiFatalException::class);
        $this->expectExceptionMessage('more than once');
        WordDocumentToPdf::convert(base64_encode($docx), self::DOCX_MIME);
    }

    /**
     * A one-page letter with a header, a hyperlink, and one image stored
     * inside the archive, plus a VML image whose relationship, marked external,
     * names $target. The relationship is kept where $placement says.
     */
    private function docxWithExternalImage(string $placement, string $target): string
    {
        $png = (string) tempnam(sys_get_temp_dir(), 'genai-docx-image-');
        $image = imagecreatetruecolor(4, 4);
        $this->assertNotFalse($image);
        imagepng($image, $png);

        try {
            $word = new PhpWord;
            $section = $word->addSection();
            $section->addHeader()->addText('Example letterhead');
            $section->addText('A letter with a picture.');
            $section->addLink('https://example.invalid/terms', 'Terms');
            $section->addImage($png, ['width' => 20, 'height' => 20]);
            $docx = $this->save($word);
        } finally {
            @unlink($png);
        }

        $external = '<Relationship Id="rIdRemote" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="'.$target.'" TargetMode="External"/>';
        $pict = '<w:p><w:r><w:pict><v:shape><v:imagedata r:id="rIdRemote"/></v:shape></w:pict></w:r></w:p>';

        return $this->withArchive($docx, function (ZipArchive $zip) use ($placement, $external, $pict): void {
            $documentRels = (string) $zip->getFromName('word/_rels/document.xml.rels');
            $this->assertStringContainsString('</Relationships>', $documentRels);
            $withExternal = str_replace('</Relationships>', $external.'</Relationships>', $documentRels);

            if ($placement === 'suffix-less header') {
                $header = (string) $zip->getFromName('word/header1.xml');
                $this->assertNotSame('', $header);
                $zip->addFromString('word/header1.xml', (string) preg_replace('#(<w:hdr\b[^>]*>)#', '$1'.$pict, $header, 1));
                $zip->deleteName('word/_rels/header1.xml.rels');
                $zip->addFromString('word/_rels/header1', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$external.'</Relationships>');

                return;
            }

            $document = (string) $zip->getFromName('word/document.xml');
            $this->assertStringContainsString('<w:body>', $document);
            $zip->addFromString('word/document.xml', str_replace('<w:body>', '<w:body>'.$pict, $document));

            if ($placement === 'suffix-less document') {
                $this->assertTrue($zip->deleteName('word/_rels/document.xml.rels'));
            }

            $this->assertTrue($zip->addFromString(match ($placement) {
                'document.xml.rels' => 'word/_rels/document.xml.rels',
                'suffix-less document', 'duplicate document key' => 'word/_rels/document',
                default => throw new \LogicException("Unknown placement {$placement}."),
            }, $withExternal));
        });
    }

    /**
     * A .docx with an embedded image whose relationship target climbs from
     * `word/` to $victim, and an entry libzip names `word/<that target>`. With
     * $unicodePathField the raw name is harmless and the climbing name is in
     * the 0x7075 extra field; without it the raw name itself climbs.
     */
    private function docxClimbingTo(string $victim, bool $unicodePathField, string $comment = ''): string
    {
        $target = str_repeat('../', 24).ltrim($victim, '/');

        $png = (string) tempnam(sys_get_temp_dir(), 'genai-docx-image-');
        file_put_contents($png, $this->png(4, 4));
        try {
            $word = new PhpWord;
            $section = $word->addSection();
            $section->addText('A letter with a picture.');
            $section->addImage($png, ['width' => 20, 'height' => 20]);
            $docx = $this->save($word);
        } finally {
            @unlink($png);
        }

        $docx = $this->withArchive($docx, function (ZipArchive $zip) use ($target): void {
            $rels = (string) $zip->getFromName('word/_rels/document.xml.rels');
            $zip->addFromString('word/_rels/document.xml.rels', str_replace(
                '</Relationships>',
                '<Relationship Id="rIdSlip" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="'.$target.'"/></Relationships>',
                $rels,
            ));
            $document = (string) $zip->getFromName('word/document.xml');
            // After the embedded image, so extracting that one has already
            // made `word/` in the temp dir and the climbing path resolves.
            $zip->addFromString('word/document.xml', str_replace('</w:body>', '<w:p><w:r><w:pict><v:shape><v:imagedata r:id="rIdSlip"/></v:shape></w:pict></w:r></w:p></w:body>', $document));
        });

        $name = 'word/'.$target;

        return $this->rebuiltZip($docx, extra: $unicodePathField
            ? ['word/media/'.str_repeat('aa/', 24).'x.png' => [$this->png(4, 4), $name]]
            : [$name => [$this->png(4, 4), null]], comment: $comment);
    }

    /**
     * The archive rewritten from scratch, entries stored, with $extra entries
     * appended (raw name => [bytes, Info-ZIP Unicode Path name or null]) and
     * $comment as the archive comment. No ZIP library writes these on purpose.
     *
     * @param  array<string, array{string, ?string}>  $extra
     */
    private function rebuiltZip(string $bytes, array $extra = [], string $comment = ''): string
    {
        $entries = [];
        $path = $this->tempFile($bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entries[] = [(string) $zip->getNameIndex($index), (string) $zip->getFromIndex($index), null];
        }
        $zip->close();
        @unlink($path);
        foreach ($extra as $name => [$data, $unicodeName]) {
            $entries[] = [$name, $data, $unicodeName];
        }

        $local = '';
        $central = '';
        foreach ($entries as [$name, $data, $unicodeName]) {
            $field = $unicodeName === null ? '' : pack('vvCV', 0x7075, 5 + strlen($unicodeName), 1, crc32($name)).$unicodeName;
            $fixed = pack('vvvvvVVVvv', 20, 0, 0, 0, 0x21, crc32($data), strlen($data), strlen($data), strlen($name), strlen($field));
            $central .= "PK\x01\x02".pack('v', 20).$fixed.pack('vvvVV', 0, 0, 0, 0, strlen($local)).$name.$field;
            $local .= "PK\x03\x04".$fixed.$name.$field.$data;
        }

        return $local.$central."PK\x05\x06".pack('vvvvVVv', 0, 0, count($entries), count($entries), strlen($central), strlen($local), strlen($comment)).$comment;
    }

    /**
     * An end-of-directory record whose directory offset ZipBounds cannot
     * follow. In the archive comment, it is the last record in the file.
     */
    private function fakeEndOfDirectory(): string
    {
        return "PK\x05\x06".pack('vvvvVVv', 0, 0, 1, 1, 46, 0xFFFFFFFF, 0);
    }

    /**
     * A 7x3 PNG outside any temp dir PhpWord uses, and its bytes.
     *
     * @return array{string, string}
     */
    private function victimFile(): array
    {
        $victim = sys_get_temp_dir().'/genai-victim-'.bin2hex(random_bytes(6)).'.png';
        $bytes = $this->png(7, 3);
        file_put_contents($victim, $bytes);

        return [$victim, $bytes];
    }

    private function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $this->assertNotFalse($image);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function assertConversionRefused(string $bytes, string $mime, string $reason): void
    {
        $refusal = $this->conversionRefusal($bytes, $mime);

        $this->assertNotNull($refusal, 'The document was converted instead of refused.');
        $this->assertStringContainsString($reason, $refusal);
    }

    /**
     * Why the conversion was refused, or null when it was not.
     */
    private function conversionRefusal(string $bytes, string $mime): ?string
    {
        try {
            $this->withRecordingRemoteHost(fn (): string => WordDocumentToPdf::convert(base64_encode($bytes), $mime));

            return null;
        } catch (GenAiFatalException $e) {
            return $e->getMessage();
        } finally {
            $this->assertSame([], RecordingRemoteHost::$opened);
        }
    }

    private function imageCount(string $pdf): int
    {
        return (int) preg_match_all('#/Subtype\s*/Image#', $pdf);
    }

    private function save(PhpWord $word, string $format = 'Word2007'): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'genai-docx-');
        IOFactory::createWriter($word, $format)->save($path);
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    private function tempFile(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'genai-docx-');
        file_put_contents($path, $bytes);

        return $path;
    }

    private function withArchive(string $bytes, callable $edit): string
    {
        $path = $this->tempFile($bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $edit($zip);
        $zip->close();
        $edited = (string) file_get_contents($path);
        @unlink($path);

        return $edited;
    }

    /**
     * @return array<string, string>
     */
    private function relationshipsParts(string $bytes): array
    {
        $path = $this->tempFile($bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $parts = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            if (str_ends_with($name, '.rels')) {
                $parts[$name] = (string) $zip->getFromIndex($index);
            }
        }
        $zip->close();
        @unlink($path);

        return $parts;
    }

    /**
     * Runs $convert with `http` and `https` served by the recording host.
     *
     * @template T
     *
     * @param  callable(): T  $convert
     * @return T
     */
    private function withRecordingRemoteHost(callable $convert): mixed
    {
        foreach (['http', 'https'] as $scheme) {
            stream_wrapper_unregister($scheme);
            stream_wrapper_register($scheme, RecordingRemoteHost::class);
        }

        try {
            return $convert();
        } finally {
            stream_wrapper_restore('http');
            stream_wrapper_restore('https');
        }
    }
}

/**
 * Stands in for every `http` host: records each open and serves a valid 1x1
 * GIF, so a fetch that happens is seen rather than failing the conversion.
 */
final class RecordingRemoteHost
{
    /** @var list<string> */
    public static array $opened = [];

    /** @var resource|null */
    public $context;

    private string $body = '';

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$opened[] = $path;
        $this->body = (string) base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true);

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr($this->body, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->body);
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['size' => strlen($this->body)];
    }

    /**
     * @return array<string, int>
     */
    public function url_stat(string $path, int $flags): array
    {
        self::$opened[] = $path;

        return ['size' => strlen($this->body)];
    }
}
