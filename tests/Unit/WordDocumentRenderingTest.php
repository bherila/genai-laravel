<?php

namespace Bherila\GenAiLaravel\Tests\Unit;

use Bherila\GenAiLaravel\Exceptions\GenAiFatalException;
use Bherila\GenAiLaravel\FileConversion\DocumentMarkupSanitizer;
use Bherila\GenAiLaravel\FileConversion\HardenedDomPdfWriter;
use Bherila\GenAiLaravel\FileConversion\PhpWordFontDefaults;
use Bherila\GenAiLaravel\FileConversion\WordDocumentToPdf;
use Dompdf\Dompdf;
use Dompdf\Image\Cache;
use Orchestra\Testbench\TestCase;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\Media;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Style;
use PHPUnit\Framework\Attributes\DataProvider;
use ZipArchive;

/**
 * What reaches the renderer, and what the renderer may load.
 *
 * PhpWord copies some document values into the HTML Dompdf renders without
 * escaping them, so a document can write tags and CSS of its own. Two layers
 * answer that: the values are cleaned before the HTML is written, and Dompdf
 * may load nothing but a raster `data:` image. Each is tested on its own, so
 * either one failing is seen even while the other holds.
 */
class WordDocumentRenderingTest extends TestCase
{
    private const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            is_dir($path) ? exec('rm -rf '.escapeshellarg($path)) : @unlink($path);
        }
        Style::resetStyles();
        Media::resetElements();

        parent::tearDown();
    }

    // ── What the renderer may load ───────────────────────────────────────────

    /**
     * Dompdf matches the scheme case-insensitively, but php-svg-lib decodes
     * only a lower-case `data:` and passes `DATA:…` to file_get_contents(),
     * where PHP reads it as a relative path that `..` takes to any file. An
     * SVG image linking to one drew that file into the PDF.
     */
    public function test_an_svg_cannot_draw_a_local_file_through_an_upper_case_data_uri(): void
    {
        $victim = $this->file($this->png(7, 3), '.png');
        $href = 'DATA:image/gif,GIF89a%01%00%01%00/'.str_repeat('../', 30).ltrim($victim, '/');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="100" height="100">'
            .'<image width="100" height="100" xlink:href="'.htmlspecialchars($href).'"/></svg>';

        $pdf = $this->render('<p>x</p><img src="data:image/svg+xml;base64,'.base64_encode($svg).'">');

        $this->assertNotContains('7x3', $this->imageSizes($pdf), 'The local file was drawn.');
        $this->assertSame([], $this->imageSizes($pdf), 'An SVG is not drawn at all.');
    }

    /**
     * Dompdf's stylesheet loader decodes only a lower-case `data:` itself too,
     * so `@import url("DATA:…")` read a local file as CSS.
     */
    public function test_a_stylesheet_cannot_import_a_local_file_through_an_upper_case_data_uri(): void
    {
        $css = $this->file('body{background-color:#00ff00}', '.css');
        $import = '/'.str_repeat('../', 30).ltrim($css, '/');

        $pdf = $this->render('<html><head><style>@import url("DATA:text/css,'.$import.'");</style></head><body>x</body></html>');

        $this->assertFalse(str_contains($this->contentStreams($pdf), '0.000 1.000 0.000 rg'), 'The local stylesheet was applied.');
    }

    /**
     * php-svg-lib loads an SVG text's `font-family` as a font file path.
     */
    public function test_an_svg_cannot_load_a_local_font_file(): void
    {
        $dir = $this->directory();
        $bundled = dirname((string) (new \ReflectionClass(Dompdf::class))->getFileName(), 2).'/lib/fonts/DejaVuSansMono';
        copy($bundled.'.ttf', $dir.'/secretfont.ttf');
        copy($bundled.'.ufm', $dir.'/secretfont.ufm');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="50"><text x="5" y="30" font-family="'.$dir.'/secretfont">leak</text></svg>';

        $pdf = $this->render('<img src="data:image/svg+xml;base64,'.base64_encode($svg).'">');

        $this->assertFalse(str_contains($pdf, 'DejaVuSansMono'), 'The local font file was loaded.');
    }

    public function test_a_raster_image_the_document_embeds_still_renders(): void
    {
        $pdf = $this->render('<img src="data:image/png;base64,'.base64_encode($this->png(11, 13)).'"><p>ü</p>');

        $this->assertSame(['11x13'], $this->imageSizes($pdf));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function dataUris(): array
    {
        $png = self::pngBytes(2, 2);
        $gif = (string) base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true);

        return [
            'a PNG' => ['data:image/png;base64,'.base64_encode($png), true],
            'a GIF, percent-encoded' => ['data:image/gif,'.rawurlencode($gif), true],
            'an upper-case scheme' => ['DATA:image/png;base64,'.base64_encode($png), false],
            'a mixed-case scheme' => ['Data:image/png;base64,'.base64_encode($png), false],
            'an upper-case type' => ['data:IMAGE/PNG;base64,'.base64_encode($png), false],
            'an SVG' => ['data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"/>'), false],
            'a stylesheet' => ['data:text/css,body{}', false],
            'a font' => ['data:font/ttf;base64,AAEAAA==', false],
            'a PNG type around an SVG' => ['data:image/png;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"/>'), false],
            'a truncated GIF header' => ['data:image/gif,GIF8', false],
            'a parameter Dompdf does not parse' => ['data:image/png;x=y;base64,'.base64_encode($png), false],
            'a charset' => ['data:image/png;charset=utf-8;base64,'.base64_encode($png), false],
            'no data at all' => ['data:image/png;base64,', false],
        ];
    }

    #[DataProvider('dataUris')]
    public function test_only_a_raster_image_may_be_loaded_from_a_data_uri(string $uri, bool $allowed): void
    {
        $this->assertSame($allowed, HardenedDomPdfWriter::allowsDataUri($uri)[0]);
    }

    /**
     * The reviewer's whole chain: a run colour carrying an `<img>` of an SVG
     * that links to a local file through `DATA:`.
     */
    public function test_a_document_cannot_put_a_local_image_into_the_pdf(): void
    {
        $victim = $this->file($this->png(7, 3), '.png');
        $href = 'DATA:image/gif,GIF89a%01%00%01%00/'.str_repeat('../', 30).ltrim($victim, '/');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="100" height="100">'
            .'<image width="100" height="100" xlink:href="'.htmlspecialchars($href).'"/></svg>';

        $pdf = $this->convert($this->docxWithRunColour('000000"><img src="data:image/svg+xml;base64,'.base64_encode($svg).'"><span style="color:#000000'));

        $this->assertNotContains('7x3', $this->imageSizes($pdf));
    }

    // ── What reaches the HTML ────────────────────────────────────────────────

    /**
     * Each place PhpWord copies a document value into its HTML unescaped,
     * carrying an `<img>` of a raster image. The renderer would draw that
     * image, so only the cleaning stands between it and the PDF.
     *
     * @return array<string, array{string}>
     */
    public static function smuggledMarkup(): array
    {
        return [
            'a run colour' => ['run colour'],
            'a style colour' => ['style colour'],
            'a style name' => ['style name'],
            'a revision author' => ['revision author'],
            'the document title' => ['title'],
            'the text of an RTF' => ['rtf text'],
            'the text of an ODT' => ['odt text'],
        ];
    }

    #[DataProvider('smuggledMarkup')]
    public function test_markup_a_document_smuggles_into_the_html_is_not_rendered(string $where): void
    {
        [$bytes, $mime] = $this->documentSmuggling($where, 'data:image/png;base64,'.base64_encode($this->png(5, 9)));

        $this->assertSame([], $this->imageSizes($this->convert($bytes, $mime)), 'The smuggled image was drawn.');
    }

    /**
     * Text is still escaped exactly once: PhpWord's Word2007 reader keeps it
     * HTML-escaped, the RTF reader escapes `<` and `>` only, the ODText reader
     * not at all, and the conversion turns PhpWord's output escaping on.
     *
     * @return array<string, array{string}>
     */
    public static function formats(): array
    {
        return ['a .docx' => ['Word2007'], 'an .rtf' => ['RTF'], 'an .odt' => ['ODText']];
    }

    #[DataProvider('formats')]
    public function test_text_with_markup_characters_reads_as_written(string $format): void
    {
        $word = new PhpWord;
        $word->addSection()->addText('Terms: a < b & T&C "quoted" <b>not bold</b>');
        $mime = ['Word2007' => self::DOCX_MIME, 'RTF' => 'application/rtf', 'ODText' => 'application/vnd.oasis.opendocument.text'][$format];

        $text = $this->contentStreams($this->convert($this->save($word, $format), $mime));

        $this->assertTrue(str_contains($text, '(Terms: a < b & T&C "quoted" <b>not bold</b>)'), 'The text is drawn as written.');
        $this->assertFalse(str_contains($text, '&lt;') || str_contains($text, '&amp;'), 'The text is escaped twice.');
    }

    public function test_ordinary_colours_survive_and_others_are_dropped(): void
    {
        foreach (['auto', 'FF0000', '#00ff00', 'abc', 'yellow', 'darkBlue'] as $colour) {
            $this->assertTrue(DocumentMarkupSanitizer::isSafeColour($colour), $colour);
        }
        foreach (['000000"', '000000;x', 'red}', '0 0 0', 'url(x)', "FF0000\n"] as $colour) {
            $this->assertFalse(DocumentMarkupSanitizer::isSafeColour($colour), $colour);
        }

        $word = new PhpWord;
        $section = $word->addSection();
        $kept = $section->addText('kept', ['color' => 'FF0000', 'fgColor' => 'yellow']);
        $dropped = $section->addText('dropped', ['color' => '000000"><b>', 'fgColor' => 'x;y']);

        DocumentMarkupSanitizer::sanitize($word, 'ODText');

        $this->assertInstanceOf(Style\Font::class, $kept->getFontStyle());
        $this->assertSame('FF0000', $kept->getFontStyle()->getColor());
        $this->assertSame('yellow', $kept->getFontStyle()->getFgColor());
        $this->assertInstanceOf(Style\Font::class, $dropped->getFontStyle());
        $this->assertNull($dropped->getFontStyle()->getColor());
        $this->assertNull($dropped->getFontStyle()->getFgColor());
    }

    // ── PhpWord's process-wide default font ──────────────────────────────────

    /**
     * The Word2007 reader puts a document's default font colour (PhpWord 1.4
     * on) in PhpWord's process-wide Settings, and the HTML writer copies it
     * into its `<style>` element unescaped. It reached this document's HTML,
     * and every later conversion's in the same process. Older PhpWord reads
     * no default colour, and the document must convert cleanly there too.
     */
    public function test_a_default_font_colour_cannot_inject_markup_here_or_into_later_conversions(): void
    {
        $this->assertNoMarkupFromDocDefaults($this->docxWithDefaults(
            '#(<w:docDefaults><w:rPrDefault><w:rPr>.*?<w:rFonts [^>]*/>)(?:<w:color w:val="[^"]*"/>)?#s',
            '<w:color w:val="%s"/>',
            '000000;}</style></head><body><img src="%s"><p>INJECTED-MARKUP</p><style>x{color:#000',
        ));
    }

    /**
     * The same for the default font name, which the writer copies into its
     * `<style>` element unescaped before PhpWord 1.2.
     */
    public function test_a_default_font_name_cannot_inject_markup_here_or_into_later_conversions(): void
    {
        $this->assertNoMarkupFromDocDefaults($this->docxWithDefaults(
            '#(<w:docDefaults><w:rPrDefault><w:rPr>.*?)<w:rFonts [^>]*/>#s',
            '<w:rFonts w:ascii="%1$s" w:hAnsi="%1$s" w:eastAsia="%1$s" w:cs="%1$s"/>',
            'Arial;}</style></head><body><img src="%s"><p>INJECTED-MARKUP</p><style>x{font-family:Arial',
        ));
    }

    public function test_the_default_font_is_restored_when_a_conversion_fails(): void
    {
        $original = PhpWordFontDefaults::current();
        $this->setHostFont();
        $before = PhpWordFontDefaults::current();
        $failing = $this->withArchive($this->docxWithDefaults(
            '#(<w:docDefaults><w:rPrDefault><w:rPr>.*?)<w:rFonts [^>]*/>#s',
            '<w:rFonts w:ascii="%1$s" w:hAnsi="%1$s"/>',
            'Tenant Font',
        ), function (ZipArchive $zip): void {
            $rels = (string) $zip->getFromName('word/_rels/document.xml.rels');
            $zip->addFromString('word/_rels/document.xml.rels', str_replace('</Relationships>', '<Relationship Id="rIdGone" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/gone.png"/></Relationships>', $rels));
            $document = (string) $zip->getFromName('word/document.xml');
            $zip->addFromString('word/document.xml', str_replace('</w:body>', '<w:p><w:r><w:pict><v:shape><v:imagedata r:id="rIdGone"/></v:shape></w:pict></w:r></w:p></w:body>', $document));
        });

        try {
            WordDocumentToPdf::convert(base64_encode($failing), self::DOCX_MIME);
            $this->fail('A document whose image part is missing was converted.');
        } catch (GenAiFatalException) {
        } finally {
            $after = PhpWordFontDefaults::current();
            PhpWordFontDefaults::restore($original);
        }

        $this->assertSame($before, $after);
    }

    /**
     * A conversion starts from PhpWord's own default font, not from whatever
     * the process last set: another document's, or the host's.
     */
    public function test_a_conversion_does_not_inherit_the_process_default_font(): void
    {
        $original = PhpWordFontDefaults::current();
        $letter = $this->withArchive($this->save($this->letter()), function (ZipArchive $zip): void {
            $styles = (string) $zip->getFromName('word/styles.xml');
            $zip->addFromString('word/styles.xml', (string) preg_replace('#<w:docDefaults>.*?</w:docDefaults>#s', '', $styles));
        });
        $this->setHostFont();
        $host = PhpWordFontDefaults::current();

        try {
            $pdf = $this->convert($letter);

            $this->assertFalse(str_contains($pdf, 'Courier'), 'The process default font name was used.');
            $this->assertFalse(str_contains($this->contentStreams($pdf), '1.000 0.000 0.000 rg'), 'The process default colour was used.');
            $this->assertSame($host, PhpWordFontDefaults::current());
        } finally {
            PhpWordFontDefaults::restore($original);
        }
    }

    public function test_the_default_font_name_and_size_are_cleaned(): void
    {
        $before = PhpWordFontDefaults::current();

        try {
            PhpWordFontDefaults::restore([PhpWordFontDefaults::NAME => 'Ari"al</style><x>', PhpWordFontDefaults::SIZE => '1;}']);
            DocumentMarkupSanitizer::sanitize(new PhpWord, 'Word2007');
            $this->assertSame('Arial/stylex', PhpWordFontDefaults::current()[PhpWordFontDefaults::NAME]);
            $this->assertSame(Settings::DEFAULT_FONT_SIZE, PhpWordFontDefaults::current()[PhpWordFontDefaults::SIZE]);

            PhpWordFontDefaults::restore([PhpWordFontDefaults::NAME => '<>', PhpWordFontDefaults::SIZE => 11.5]);
            DocumentMarkupSanitizer::sanitize(new PhpWord, 'Word2007');
            $this->assertSame(Settings::DEFAULT_FONT_NAME, PhpWordFontDefaults::current()[PhpWordFontDefaults::NAME]);
            $this->assertSame(11.5, PhpWordFontDefaults::current()[PhpWordFontDefaults::SIZE]);

            PhpWordFontDefaults::restore([PhpWordFontDefaults::SIZE => 0]);
            DocumentMarkupSanitizer::sanitize(new PhpWord, 'Word2007');
            $this->assertSame(Settings::DEFAULT_FONT_SIZE, PhpWordFontDefaults::current()[PhpWordFontDefaults::SIZE]);
        } finally {
            PhpWordFontDefaults::restore($before);
        }
    }

    public function test_the_default_font_colour_is_cleaned(): void
    {
        $before = PhpWordFontDefaults::current();
        if (! array_key_exists(PhpWordFontDefaults::COLOR, $before)) {
            $this->markTestSkipped('This PhpWord has no default font colour.');
        }

        try {
            PhpWordFontDefaults::restore([PhpWordFontDefaults::COLOR => '000000;}']);
            DocumentMarkupSanitizer::sanitize(new PhpWord, 'Word2007');
            $this->assertSame('000000', PhpWordFontDefaults::current()[PhpWordFontDefaults::COLOR]);

            PhpWordFontDefaults::restore([PhpWordFontDefaults::COLOR => 'auto']);
            DocumentMarkupSanitizer::sanitize(new PhpWord, 'Word2007');
            $this->assertSame('000000', PhpWordFontDefaults::current()[PhpWordFontDefaults::COLOR], 'Only six hex digits are kept.');

            PhpWordFontDefaults::restore([PhpWordFontDefaults::COLOR => 'abcdef']);
            DocumentMarkupSanitizer::sanitize(new PhpWord, 'Word2007');
            $this->assertSame('abcdef', PhpWordFontDefaults::current()[PhpWordFontDefaults::COLOR]);
        } finally {
            PhpWordFontDefaults::restore($before);
        }
    }

    /**
     * PhpWord's style registry is process-wide too; a document's styles do
     * not outlive its conversion.
     */
    public function test_a_documents_styles_do_not_outlive_its_conversion(): void
    {
        $word = $this->letter();
        $word->addFontStyle('TenantStyle', ['color' => 'FF0000']);

        $file = $this->save($word);
        Style::resetStyles();
        $this->convert($file);
        $this->assertSame([], Style::getStyles());
    }

    public function test_host_styles_and_media_survive_a_conversion_and_an_early_refusal(): void
    {
        $file = $this->save($this->letter());
        $host = new PhpWord;
        $host->addFontStyle('HostStyle', ['color' => '123456']);
        $host->addSection()->addLink('https://example.test', 'Test');
        $styles = Style::getStyles();
        $media = Media::getElements('section');
        $this->assertNotEmpty($styles);
        $this->assertNotEmpty($media);

        $this->convert($file);
        $this->assertSame($styles, Style::getStyles());
        $this->assertSame($media, Media::getElements('section'));
        try {
            $this->convert($this->withArchive($file, static function (ZipArchive $zip): void {
                $zip->addFromString('word/_rels/document.xml.rels', '<invalid');
            }));
            $this->fail('The invalid relationship must be refused.');
        } catch (GenAiFatalException) {
            $this->assertSame($styles, Style::getStyles());
            $this->assertSame($media, Media::getElements('section'));
        }
    }

    public function test_the_hosts_escaping_setting_is_restored(): void
    {
        $previous = Settings::isOutputEscapingEnabled();
        $word = new PhpWord;
        $word->addSection()->addText('A letter.');

        try {
            Settings::setOutputEscapingEnabled(false);
            $this->convert($this->save($word));
            $this->assertFalse(Settings::isOutputEscapingEnabled());
        } finally {
            Settings::setOutputEscapingEnabled($previous);
        }
    }

    // ── What Dompdf keeps process-wide ───────────────────────────────────────

    /**
     * Dompdf's image cache maps each image to a temp file in the conversion's
     * directory, and its warnings quote the document. A render that fails
     * leaves neither behind, and the host's own warnings are put back.
     */
    public function test_a_failed_render_leaves_no_image_cache_and_no_warnings(): void
    {
        $dir = $this->directory();
        $cached = $this->file('stale image', '.png');
        $cache = new \ReflectionProperty(Cache::class, '_cache');
        $cache->setValue(null, ['data:image/png;base64,stale' => $cached]);
        $GLOBALS['_dompdf_warnings'] = ['the host\'s own warning'];

        try {
            $writer = new HardenedDomPdfWriter(new PhpWord, $dir, $dir, $dir);
            try {
                $writer->renderTo($dir.'/missing/output.pdf');
                $this->fail('A render to a directory that does not exist succeeded.');
            } catch (\Throwable) {
            }

            $this->assertSame([], $cache->getValue());
            $this->assertFileDoesNotExist($cached);
            $this->assertSame(['the host\'s own warning'], $GLOBALS['_dompdf_warnings']);

            $word = new PhpWord;
            $word->addSection()->addText('Tenant text in a warning.', ['name' => 'NoSuchFont']);
            (new HardenedDomPdfWriter($word, $dir, $dir, $dir))->renderTo($dir.'/output.pdf');
            $this->assertSame(['the host\'s own warning'], $GLOBALS['_dompdf_warnings']);
        } finally {
            unset($GLOBALS['_dompdf_warnings']);
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * A document that carries an `<img>` of $image where $where says.
     *
     * @return array{string, string}
     */
    private function documentSmuggling(string $where, string $image): array
    {
        $escaped = fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_XML1);
        $tag = '<img src="'.$image.'">';

        return match ($where) {
            'run colour' => [$this->docxWithRunColour('000000">'.$tag.'<span style="color:#000000'), self::DOCX_MIME],
            'style colour' => [$this->docxEditing(function (string $document, string $styles) use ($escaped, $tag): array {
                $this->assertStringContainsString('<w:color w:val="FF0000"/>', $styles);

                return [$document, str_replace('<w:color w:val="FF0000"/>', '<w:color w:val="'.$escaped('000000}</style>'.$tag.'<style>.x{color:#000000').'"/>', $styles)];
            }), self::DOCX_MIME],
            'style name' => [$this->docxEditing(function (string $document, string $styles) use ($escaped, $tag): array {
                // The name is a CSS selector in PhpWord's <style> element.
                $name = $escaped('x{}</style></head><body>'.$tag.'<style>.y');
                $style = '<w:style w:type="paragraph" w:styleId="Smuggled"><w:name w:val="'.$name.'"/><w:pPr><w:jc w:val="center"/></w:pPr></w:style>';

                return [$document, str_replace('</w:styles>', $style.'</w:styles>', $styles)];
            }), self::DOCX_MIME],
            // The author is also JSON in a single-quoted attribute first, where
            // a quoted URL would arrive with its quotes escaped.
            'revision author' => [$this->docxEditing(fn (string $document, string $styles): array => [
                str_replace('<w:body>', '<w:body><w:p><w:ins w:id="1" w:author="'.$escaped('a"><img src='.$image.'><i title="').'" w:date="2026-01-01T00:00:00Z"><w:r><w:t>x</w:t></w:r></w:ins></w:p>', $document),
                $styles,
            ]), self::DOCX_MIME],
            'title' => [$this->withArchive($this->docxWithRunColour('FF0000'), function (ZipArchive $zip) use ($escaped, $tag): void {
                $core = (string) $zip->getFromName('docProps/core.xml');
                $this->assertMatchesRegularExpression('#<dc:title\s*/>|<dc:title>[^<]*</dc:title>#', $core);
                $zip->addFromString('docProps/core.xml', (string) preg_replace('#<dc:title\s*/>|<dc:title>[^<]*</dc:title>#', '<dc:title>'.$escaped('</title></head><body>'.$tag).'</dc:title>', $core));
            }), self::DOCX_MIME],
            'rtf text' => ['{\rtf1\ansi\deff0{\fonttbl{\f0 Times;}}\f0 '.$tag.'\par}', 'application/rtf'],
            'odt text' => [$this->withArchive($this->save($this->letter(), 'ODText'), function (ZipArchive $zip) use ($escaped, $tag): void {
                $content = (string) $zip->getFromName('content.xml');
                $this->assertStringContainsString('A letter.', $content);
                $zip->addFromString('content.xml', str_replace('A letter.', $escaped($tag), $content));
            }), 'application/vnd.oasis.opendocument.text'],
            default => throw new \LogicException($where),
        };
    }

    /**
     * A letter whose `w:docDefaults` run properties have the element $pattern
     * finds replaced by $element, with $value (each `%s` in it the data URI
     * of an image) XML-escaped into it.
     */
    private function docxWithDefaults(string $pattern, string $element, string $value): string
    {
        $value = str_replace('%s', 'data:image/png;base64,'.base64_encode($this->png(5, 9)), $value);

        return $this->withArchive($this->save($this->letter()), function (ZipArchive $zip) use ($pattern, $element, $value): void {
            $styles = (string) $zip->getFromName('word/styles.xml');
            $replacement = '${1}'.addcslashes(sprintf($element, htmlspecialchars($value, ENT_QUOTES | ENT_XML1)), '\\$');
            $edited = (string) preg_replace($pattern, $replacement, $styles, 1, $replaced);
            $this->assertSame(1, $replaced);
            $zip->addFromString('word/styles.xml', $edited);
        });
    }

    /**
     * Converts $hostile, whose document defaults carry markup, and a clean
     * letter after it: neither PDF draws the markup, and the host's default
     * font is put back.
     */
    private function assertNoMarkupFromDocDefaults(string $hostile): void
    {
        $original = PhpWordFontDefaults::current();
        $this->setHostFont();
        $before = PhpWordFontDefaults::current();

        try {
            $pdf = $this->convert($hostile);

            $this->assertSame([], $this->imageSizes($pdf), 'The document defaults put an image into the PDF.');
            $this->assertFalse(str_contains($this->contentStreams($pdf), 'INJECTED-MARKUP'), 'The document defaults put text into the PDF.');
            $this->assertSame($before, PhpWordFontDefaults::current(), 'The process-wide default font is restored.');

            $later = $this->convert($this->save($this->letter()));
            $this->assertSame([], $this->imageSizes($later));
            $this->assertFalse(str_contains($this->contentStreams($later), 'INJECTED'));
        } finally {
            PhpWordFontDefaults::restore($original);
        }
    }

    /**
     * A host default font that differs from PhpWord's own in every setting
     * this PhpWord has.
     */
    private function setHostFont(): void
    {
        PhpWordFontDefaults::restore([
            PhpWordFontDefaults::NAME => 'Courier',
            PhpWordFontDefaults::SIZE => 31,
            PhpWordFontDefaults::COLOR => 'FF0000',
        ]);
    }

    private function docxWithRunColour(string $colour): string
    {
        $word = new PhpWord;
        $word->addSection()->addText('hello', ['color' => 'FF0000']);

        return $this->withArchive($this->save($word), function (ZipArchive $zip) use ($colour): void {
            $document = (string) $zip->getFromName('word/document.xml');
            $this->assertStringContainsString('<w:color w:val="FF0000"/>', $document);
            $zip->addFromString('word/document.xml', str_replace('<w:color w:val="FF0000"/>', '<w:color w:val="'.htmlspecialchars($colour, ENT_QUOTES | ENT_XML1).'"/>', $document));
        });
    }

    /**
     * A letter with a coloured style, edited through $edit(document, styles).
     *
     * @param  callable(string, string): array{string, string}  $edit
     */
    private function docxEditing(callable $edit): string
    {
        $word = $this->letter();
        $word->addFontStyle('Coloured', ['color' => 'FF0000']);
        $word->getSection(0)->addText('Coloured text.', 'Coloured');

        return $this->withArchive($this->save($word), function (ZipArchive $zip) use ($edit): void {
            [$document, $styles] = $edit((string) $zip->getFromName('word/document.xml'), (string) $zip->getFromName('word/styles.xml'));
            $zip->addFromString('word/document.xml', $document);
            $zip->addFromString('word/styles.xml', $styles);
        });
    }

    private function letter(): PhpWord
    {
        $word = new PhpWord;
        $word->addSection()->addText('A letter.');

        return $word;
    }

    private function convert(string $bytes, string $mime = self::DOCX_MIME): string
    {
        $pdf = (string) base64_decode(WordDocumentToPdf::convert(base64_encode($bytes), $mime), true);
        $this->assertStringStartsWith('%PDF-', $pdf);

        return $pdf;
    }

    /**
     * $html rendered by the renderer the writer builds.
     */
    private function render(string $html): string
    {
        $dir = $this->directory();
        foreach (['chroot', 'tmp', 'fonts'] as $sub) {
            mkdir($dir.'/'.$sub, 0700);
        }
        $writer = new HardenedDomPdfWriter(new PhpWord, $dir.'/chroot', $dir.'/tmp', $dir.'/fonts');
        $renderer = (new \ReflectionMethod($writer, 'createExternalWriterInstance'))->invoke($writer);
        $this->assertInstanceOf(Dompdf::class, $renderer);
        $renderer->loadHtml($html);
        $renderer->render();

        return (string) $renderer->output();
    }

    /**
     * The width x height of every image the PDF draws.
     *
     * @return list<string>
     */
    private function imageSizes(string $pdf): array
    {
        preg_match_all('#/Subtype\s*/Image\b[^>]*?/Width\s+(\d+)\s*/Height\s+(\d+)#s', $pdf, $matches, PREG_SET_ORDER);

        return array_values(array_map(fn (array $match): string => $match[1].'x'.$match[2], $matches));
    }

    /**
     * The PDF with every content stream decompressed after it.
     */
    private function contentStreams(string $pdf): string
    {
        preg_match_all('#stream\r?\n(.*?)\r?\nendstream#s', $pdf, $streams);
        foreach ($streams[1] as $stream) {
            $inflated = @gzuncompress($stream);
            if ($inflated !== false) {
                $pdf .= $inflated;
            }
        }

        return $pdf;
    }

    private function png(int $width, int $height): string
    {
        return self::pngBytes($width, $height);
    }

    private static function pngBytes(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * $word written as $format. PhpWord's writers escape text only with
     * output escaping on.
     */
    /**
     * $word as a $format file. An .odt's paragraphs are moved out of the
     * `text:section` PhpWord's writer puts them in, as an office suite's
     * usually are: the ODText reader before PhpWord 1.2 reads no section.
     */
    private function save(PhpWord $word, string $format = 'Word2007'): string
    {
        $path = $this->file('', '');
        $previous = Settings::isOutputEscapingEnabled();
        Settings::setOutputEscapingEnabled(true);
        try {
            IOFactory::createWriter($word, $format)->save($path);
        } finally {
            Settings::setOutputEscapingEnabled($previous);
        }
        $bytes = (string) file_get_contents($path);

        if ($format !== 'ODText') {
            return $bytes;
        }

        return $this->withArchive($bytes, function (ZipArchive $zip): void {
            $content = (string) $zip->getFromName('content.xml');
            $unwrapped = (string) preg_replace('#<text:section\b[^>]*>(.*?)</text:section>#s', '$1', $content, -1, $sections);
            $this->assertSame(1, $sections);
            $zip->addFromString('content.xml', $unwrapped);
        });
    }

    private function withArchive(string $bytes, callable $edit): string
    {
        $path = $this->file($bytes, '');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $edit($zip);
        $zip->close();

        return (string) file_get_contents($path);
    }

    private function file(string $bytes, string $suffix): string
    {
        $path = sys_get_temp_dir().'/genai-render-'.bin2hex(random_bytes(6)).$suffix;
        file_put_contents($path, $bytes);
        $this->cleanup[] = $path;

        return $path;
    }

    private function directory(): string
    {
        $dir = sys_get_temp_dir().'/genai-render-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $this->cleanup[] = $dir;

        return $dir;
    }
}
