<?php

namespace Bherila\GenAiLaravel\FileConversion;

use Dompdf\Dompdf;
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
 * - it may load only `data:` URIs, which is how PhpWord embeds the images the
 *   document carries, and remote loading is off;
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
        $options->setAllowedProtocols(['data://' => []]);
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
