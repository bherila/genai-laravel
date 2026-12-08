<?php

namespace Bherila\GenAiLaravel\FileConversion;

use Dompdf\FontMetrics;

/**
 * Dompdf's font metrics with `@font-face` turned off.
 *
 * A document can smuggle an `@font-face` rule into the HTML PhpWord renders
 * (a style colour closes its CSS rule and opens a new one), with the font in a
 * `data:` URI, the one scheme the renderer must allow for embedded images.
 * Dompdf would install that font in its font directory, list it in
 * `installed-fonts.json`, and remember the family in a process-wide cache: the
 * next render in the same process, for anyone, draws that family with the
 * document's glyphs, or fails once the font's directory is gone. A document
 * sent to a model has no use for a font of its own, so none is installed; the
 * text falls back to the fonts dompdf ships.
 *
 * @internal Used by HardenedDomPdfWriter.
 */
final class DocumentFontsRefusedMetrics extends FontMetrics
{
    /**
     * @param  array<string, mixed>  $style
     * @param  string  $remoteFile
     * @param  resource|null  $context
     */
    public function registerFont($style, $remoteFile, $context = null): bool
    {
        return false;
    }
}
