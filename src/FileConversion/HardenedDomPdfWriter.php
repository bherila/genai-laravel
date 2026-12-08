<?php

namespace Bherila\GenAiLaravel\FileConversion;

use Dompdf\Dompdf;
use Dompdf\Helpers;
use Dompdf\Image\Cache;
use Dompdf\Options;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Writer\PDF\DomPDF as PhpWordDomPdfWriter;

/**
 * PhpWord's Dompdf writer, with the renderer told what it may load and where
 * it may write rather than relying on Dompdf's defaults.
 *
 * PhpWord renders a document to HTML first and does not escape everything it
 * copies into it: a run colour such as `000000"><img src="http://…">` comes
 * out as a real `<img>` tag, and a style colour can close its CSS rule and
 * open an `@font-face`. The renderer is therefore the last line against a
 * document that names a URL, a local file or a font of its own. Here:
 *
 * - it may load only a `data:` URI that is a raster image (PNG, JPEG, GIF, BMP
 *   or WebP), which is how PhpWord embeds the images the document carries,
 *   and remote loading is off. Dompdf matches the scheme in any case but
 *   decodes only a lower-case `data:` itself: it hands `DATA:…` to
 *   file_get_contents() as a relative path, which `..` segments take
 *   anywhere, and php-svg-lib does the same with an SVG's own image links.
 *   So an SVG, a stylesheet and anything not written as lower-case `data:`
 *   are refused (allowsDataUri());
 * - its chroot is an empty directory of this conversion's own;
 * - `@font-face` installs nothing (DocumentFontsRefusedMetrics). Dompdf would
 *   install such a font in its font directory, by default the writable
 *   `lib/fonts` inside the dompdf package, and in a process-wide cache, so
 *   every later render would draw that family with the document's glyphs;
 * - its font directory and font cache are this conversion's own too, so
 *   nothing it writes there outlives the conversion. The fonts dompdf ships
 *   are still read from its own `lib/fonts`.
 *
 * Every PhpWord 1.x writer builds its Dompdf through
 * createExternalWriterInstance(), which is what this class replaces.
 *
 * @internal Used by WordDocumentToPdf.
 */
final class HardenedDomPdfWriter extends PhpWordDomPdfWriter
{
    public function __construct(
        PhpWord $phpWord,
        private readonly string $chroot,
        private readonly string $rendererTempDir,
        private readonly string $fontDir,
    ) {
        parent::__construct($phpWord);
    }

    /**
     * The options every render runs with.
     */
    public static function options(string $chroot, string $tempDir, string $fontDir, ?string $defaultFont = null): Options
    {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setAllowedProtocols(['data://' => ['rules' => [[self::class, 'allowsDataUri']]]]);
        $options->setChroot($chroot);
        $options->setTempDir($tempDir);
        $options->setFontDir($fontDir);
        $options->setFontCache($fontDir);
        if ($defaultFont !== null && $defaultFont !== '') {
            $options->setDefaultFont($defaultFont);
        }

        return $options;
    }

    /**
     * Whether the renderer may load a `data:` URI: only an image, written in
     * lower case, whose bytes are a raster image PHP can size. That is what
     * PhpWord writes for an image the document embeds.
     *
     * @return array{bool, string|null}
     */
    public static function allowsDataUri(string $uri): array
    {
        // Only the form PhpWord writes: Dompdf's parser warns on, and
        // misreads, a parameter it does not know (`data:image/png;x=y,…`).
        if (preg_match('#^data:image/(?:png|jpeg|gif|bmp|x-ms-bmp|webp)(?:;base64)?,#', $uri) !== 1) {
            return [false, 'only a raster image may be embedded'];
        }

        $parsed = Helpers::parse_data_uri($uri);
        $size = $parsed === false ? false : @getimagesizefromstring((string) $parsed['data']);
        if ($size === false || $size[0] <= 0 || $size[1] <= 0
            || ! in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_BMP, IMAGETYPE_WEBP], true)) {
            return [false, 'the embedded image is not a raster image'];
        }

        return [true, null];
    }

    /**
     * save(), with what Dompdf keeps process-wide put back afterwards, even
     * when the render fails: its image cache, which maps each image to a temp
     * file in this conversion's directory, and its warnings, which quote the
     * document. Warnings are not printed meanwhile.
     */
    public function renderTo(string $filename): void
    {
        $hadWarnings = array_key_exists('_dompdf_warnings', $GLOBALS);
        $warnings = $GLOBALS['_dompdf_warnings'] ?? null;
        $hadShowWarnings = array_key_exists('_dompdf_show_warnings', $GLOBALS);
        $showWarnings = $GLOBALS['_dompdf_show_warnings'] ?? null;
        $GLOBALS['_dompdf_show_warnings'] = false;

        try {
            $this->save($filename);
        } finally {
            Cache::clear();
            if ($hadWarnings) {
                $GLOBALS['_dompdf_warnings'] = $warnings;
            } else {
                unset($GLOBALS['_dompdf_warnings']);
            }
            if ($hadShowWarnings) {
                $GLOBALS['_dompdf_show_warnings'] = $showWarnings;
            } else {
                unset($GLOBALS['_dompdf_show_warnings']);
            }
        }
    }

    /**
     * PhpWord documents this method's return as its own writer class, a name
     * it never resolves to `Dompdf\Dompdf`; the parent returns a Dompdf too.
     */
    protected function createExternalWriterInstance(): Dompdf // @phpstan-ignore method.childReturnType
    {
        $renderer = new Dompdf(self::options($this->chroot, $this->rendererTempDir, $this->fontDir, $this->getFont()));
        // The stylesheet takes its own reference when Dompdf is built, and it
        // is the one that installs `@font-face` fonts, so both are replaced.
        $metrics = new DocumentFontsRefusedMetrics($renderer->getCanvas(), $renderer->getOptions());
        $renderer->setFontMetrics($metrics);
        $renderer->getCss()->setFontMetrics($metrics);

        return $renderer;
    }
}
