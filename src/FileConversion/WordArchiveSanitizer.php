<?php

namespace Bherila\GenAiLaravel\FileConversion;

use Bherila\GenAiLaravel\Exceptions\GenAiFatalException;
use DOMDocument;
use ZipArchive;

/**
 * Removes every external relationship from a `.docx` before PhpWord reads it.
 *
 * PhpWord's Word2007 reader loads images while it reads the file. For a VML
 * image (`w:pict`) whose relationship is `TargetMode="External"` it hands the
 * target straight to the image loader, so an `http(s)://` target makes the
 * server fetch that URL (a blind SSRF) and a `file://` or bare path target
 * puts a local file into the rendered PDF. A part inside the archive is never
 * external, so stripping the external relationships loses nothing the
 * document really contains: embedded images still render. A hyperlink is
 * external too; its text stays and only the link goes, as PhpWord renders a
 * run whose relationship is missing as plain text.
 *
 * Only `.docx` has external relationships to strip. PhpWord's ODText and RTF
 * readers load no images, and its MsDoc reader loads only pictures stored
 * inside the `.doc` itself.
 *
 * Every archive PhpWord opens, `.odt` included, also goes through
 * assertSafeArchive(), which checks the entries as libzip, the library PhpWord
 * reads them with, sees them. PhpWord extracts an embedded image to
 * `<temp dir>/<entry name>`, then reads and deletes that path, so an entry
 * named `word/../../x` reads a file outside the temp dir into the PDF and then
 * deletes it. The package's own ZipBounds preflight parses the raw central
 * directory and can disagree with libzip, which honours the Info-ZIP Unicode
 * Path extra field (0x7075) and finds its end-of-directory record differently.
 *
 * Fails closed: an archive, or a relationships part, that cannot be read is
 * refused with a GenAiFatalException rather than handed to PhpWord unchecked.
 */
final class WordArchiveSanitizer
{
    /**
     * Ceiling on one relationships part. A real one lists a document's parts
     * and links in a few kilobytes; a larger one is refused rather than inflated.
     */
    public const MAX_RELATIONSHIPS_PART_BYTES = 1_048_576;

    /**
     * The `.docx` bytes with every external relationship removed, or the same
     * bytes when there was none.
     *
     * The archive's bounds are checked first, so nothing here inflates a part
     * of a file that is about to be refused anyway.
     *
     * @throws GenAiFatalException
     */
    public static function withoutExternalRelationships(string $bytes, ?ConversionLimits $limits = null): string
    {
        $limits ??= ConversionLimits::fromConfig();
        $bounds = ZipBounds::read($bytes);
        if ($bounds === null) {
            throw new GenAiFatalException('WordArchiveSanitizer: the archive\'s central directory could not be read, so it cannot be checked.');
        }
        $limits->assertArchiveWithinBounds($bounds, 'document');

        $path = tempnam(sys_get_temp_dir(), 'genai_safe_docx_');
        if ($path === false) {
            throw new GenAiFatalException('WordArchiveSanitizer: failed to allocate a temp file.');
        }

        try {
            if (file_put_contents($path, $bytes) === false) {
                throw new GenAiFatalException('WordArchiveSanitizer: failed to write the temp file.');
            }

            if (! self::sanitizeFile($path, $limits)) {
                return $bytes;
            }

            $safe = file_get_contents($path);
            if ($safe === false) {
                throw new GenAiFatalException('WordArchiveSanitizer: failed to read the rewritten document.');
            }

            return $safe;
        } finally {
            @unlink($path);
        }
    }

    /**
     * Strip every external relationship from the `.docx` at $path, in place.
     * Returns whether the file was changed.
     *
     * The archive's entries are checked first (assertSafeArchive()). It is
     * read back afterwards and refused if any relationships part still names an
     * external target, so the guarantee does not rest on how the ZIP library
     * maps an entry name back to an entry.
     *
     * @throws GenAiFatalException
     */
    public static function sanitizeFile(string $path, ?ConversionLimits $limits = null): bool
    {
        self::assertSafeArchive($path, $limits);

        $changed = self::rewrite($path, strip: true);

        if ($changed && self::rewrite($path, strip: false)) {
            throw new GenAiFatalException('WordArchiveSanitizer: the document still names an external target after it was cleaned.');
        }

        return $changed;
    }

    /**
     * Refuse an archive whose entries, as libzip reads them, could make PhpWord
     * touch a file outside its temp dir, or whose size libzip reports above
     * the limits.
     *
     * The names are libzip's, the ones PhpWord locates and extracts, not the
     * raw names ZipBounds reads. Two entries with one name are refused too: a
     * lookup by name finds only one of them. The sizes are checked against
     * $limits again from libzip's view, in case ZipBounds read a different
     * central directory than libzip uses.
     *
     * @throws GenAiFatalException
     */
    public static function assertSafeArchive(string $path, ?ConversionLimits $limits = null): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new GenAiFatalException('WordArchiveSanitizer requires ext-zip to check a document archive before it is read.');
        }

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new GenAiFatalException('WordArchiveSanitizer: the document is not a readable Word archive.');
        }

        try {
            $seen = [];
            $compressed = 0;
            $uncompressed = 0;
            $largest = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false) {
                    throw new GenAiFatalException("WordArchiveSanitizer: archive entry {$index} could not be read.");
                }

                $name = $stat['name'];
                if (self::isUnsafeEntryName($name)) {
                    throw new GenAiFatalException(sprintf(
                        'WordArchiveSanitizer: the archive names an entry outside its own root (%s), which no Office document does.',
                        json_encode($name, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES),
                    ));
                }
                if (isset($seen[$name])) {
                    throw new GenAiFatalException("WordArchiveSanitizer: the archive records {$name} more than once.");
                }
                $seen[$name] = true;

                $compressed += $stat['comp_size'];
                $uncompressed += $stat['size'];
                $largest = max($largest, $stat['size']);
            }

            ($limits ?? ConversionLimits::fromConfig())->assertArchiveWithinBounds(
                new ZipBounds($zip->numFiles, $compressed, $uncompressed, $largest, [], []),
                'document',
            );
        } finally {
            $zip->close();
        }
    }

    /**
     * Whether an entry name, written under a directory, would land outside it.
     *
     * A `..` segment climbs out, a leading `/` or a drive letter is absolute,
     * a backslash is a separator on Windows and a NUL ends the name early for
     * the filesystem. None of them appears in an Office document.
     */
    public static function isUnsafeEntryName(string $name): bool
    {
        return $name === ''
            || str_contains($name, "\0")
            || str_contains($name, '\\')
            || str_starts_with($name, '/')
            || preg_match('#^[A-Za-z]:#', $name) === 1
            || in_array('..', explode('/', $name), true);
    }

    /**
     * Walk every relationships part of the archive. With $strip, external
     * relationships are removed and the part is written back; without it,
     * nothing is written. Returns whether any part had an external relationship.
     *
     * @throws GenAiFatalException
     */
    private static function rewrite(string $path, bool $strip): bool
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new GenAiFatalException('WordArchiveSanitizer: the document is not a readable Word archive.');
        }

        $found = false;
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false) {
                    throw new GenAiFatalException("WordArchiveSanitizer: archive entry {$index} could not be read.");
                }

                if (! self::isRelationshipsPart($stat['name'])) {
                    continue;
                }

                $stripped = self::stripExternalRelationships(self::readRelationshipsPart($zip, $index, $stat), $stat['name']);
                if ($stripped === null) {
                    continue;
                }

                $found = true;
                if ($strip && ! $zip->addFromString($stat['name'], $stripped)) {
                    throw new GenAiFatalException("WordArchiveSanitizer: relationships part {$stat['name']} could not be rewritten.");
                }
            }
        } catch (\Throwable $e) {
            // A refused archive is not half-rewritten on the way out.
            $zip->unchangeAll();
            $zip->close();

            throw $e;
        }

        if (! $zip->close() && $strip && $found) {
            throw new GenAiFatalException('WordArchiveSanitizer: the cleaned document could not be saved.');
        }

        return $found;
    }

    /**
     * Whether PhpWord could read this entry as a relationships part.
     *
     * PhpWord's Word2007 reader does not go by the `.rels` suffix: it reads
     * `_rels/.rels`, then EVERY non-directory entry under `word/_rels/`, keyed
     * by the name with `.xml.rels` removed, a later entry replacing an earlier
     * one with the same key. A suffix-less `word/_rels/document` is therefore
     * read as the main document's relationships. And when a name is missing,
     * its ZIP wrapper retries without the first character (`rels/.rels`).
     * This is a superset of all of that: anything ending in `.rels` or anywhere
     * under a `_rels/` folder, in any case. A directory entry holds no bytes.
     */
    private static function isRelationshipsPart(string $name): bool
    {
        if (str_ends_with($name, '/')) {
            return false;
        }

        $name = strtolower($name);

        return str_ends_with($name, '.rels') || str_contains($name, '_rels/');
    }

    /**
     * @param  array{name: string, size: int}  $stat
     *
     * @throws GenAiFatalException
     */
    private static function readRelationshipsPart(ZipArchive $zip, int $index, array $stat): string
    {
        if ($stat['size'] > self::MAX_RELATIONSHIPS_PART_BYTES) {
            throw new GenAiFatalException("WordArchiveSanitizer: relationships part {$stat['name']} is too large to check.");
        }

        // One byte past the ceiling, so a size the central directory
        // understates is caught too.
        $xml = $zip->getFromIndex($index, self::MAX_RELATIONSHIPS_PART_BYTES + 1);
        if ($xml === false || strlen($xml) > self::MAX_RELATIONSHIPS_PART_BYTES) {
            throw new GenAiFatalException("WordArchiveSanitizer: relationships part {$stat['name']} could not be read.");
        }

        return $xml;
    }

    /**
     * The part without its external relationships, or null when it has none.
     *
     * PhpWord reads every element of a relationships part, whatever its name,
     * and asks each for `TargetMode`, so every element is checked here, not
     * only `<Relationship>`. The match ignores case and surrounding space,
     * which is wider than PhpWord's exact `External`.
     *
     * @throws GenAiFatalException
     */
    private static function stripExternalRelationships(string $xml, string $name): ?string
    {
        if (trim($xml) === '') {
            return null;
        }

        $dom = new DOMDocument;
        if (! @$dom->loadXML($xml, LIBXML_NONET)) {
            throw new GenAiFatalException("WordArchiveSanitizer: relationships part {$name} is not well-formed XML.");
        }

        // No Office document declares a DTD in a relationships part, and an
        // entity could spell a target mode this check would read differently.
        if ($dom->doctype !== null) {
            throw new GenAiFatalException("WordArchiveSanitizer: relationships part {$name} declares a document type.");
        }

        $external = [];
        foreach ($dom->getElementsByTagName('*') as $element) {
            if (strcasecmp(trim($element->getAttribute('TargetMode')), 'External') === 0) {
                $external[] = $element;
            }
        }

        if ($external === []) {
            return null;
        }

        foreach ($external as $element) {
            $element->remove();
        }

        $stripped = $dom->saveXML();
        if ($stripped === false) {
            throw new GenAiFatalException("WordArchiveSanitizer: relationships part {$name} could not be rewritten.");
        }

        return $stripped;
    }
}
