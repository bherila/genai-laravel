<?php

namespace Bherila\GenAiLaravel\FileConversion;

use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Writer\PDF\DomPDF as PhpWordDomPdfWriter;

/**
 * PhpWord's Dompdf writer, with the renderer told what it may load rather than
 * relying on Dompdf's defaults.
 *
 * PhpWord renders a document to HTML first and does not escape everything it
 * copies into it: a run colour such as `000000"><img src="http://…">` comes
 * out as a real `<img>` tag. The renderer is therefore the last line against a
 * document that names a URL or a local file. Here it may load only `data:`
 * URIs, which is how PhpWord embeds the images the document carries, remote
 * loading is off, and its chroot is an empty directory of this conversion's
 * own.
 *
 * @internal Used by WordDocumentToPdf.
 */
final class HardenedDomPdfWriter extends PhpWordDomPdfWriter
{
    public function __construct(PhpWord $phpWord, private readonly string $chroot, private readonly string $rendererTempDir)
    {
        parent::__construct($phpWord);
    }

    /**
     * The options every render runs with.
     */
    public static function options(string $chroot, string $tempDir, ?string $defaultFont = null): Options
    {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setAllowedProtocols(['data://' => []]);
        $options->setChroot($chroot);
        $options->setTempDir($tempDir);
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
        return new Dompdf(self::options($this->chroot, $this->rendererTempDir, $this->getFont()));
    }
}
