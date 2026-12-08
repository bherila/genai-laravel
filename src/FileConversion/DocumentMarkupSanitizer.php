<?php

namespace Bherila\GenAiLaravel\FileConversion;

use PhpOffice\PhpWord\Element\AbstractElement;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Style;
use PhpOffice\PhpWord\Style\AbstractStyle;
use ReflectionClass;
use ReflectionProperty;

/**
 * Takes the markup out of what PhpWord copies into its HTML unescaped.
 *
 * PhpWord renders a document to HTML before Dompdf turns it into a PDF, and it
 * escapes only the document's text, and only when its process-wide output
 * escaping is on. Everything else goes in as the document wrote it: a run
 * colour lands in `style="color:#…"`, a style name in `class="…"` and in a CSS
 * selector, a bookmark name in `<a name="…">`, a revision's author in a
 * `title` attribute and the document title in `<title>`. A document can close
 * any of them and write a tag or a CSS rule of its own. Once a document is
 * loaded, this rewrites those values so they cannot:
 *
 * - every colour (a style property whose name has "color" or "fill") must be
 *   `auto`, a hex colour or a colour name, and is dropped otherwise;
 * - every other string a style holds, and every string an element holds other
 *   than its text, its source and its target, loses `"'<>{};\` and control
 *   characters, and so does each registered style's name and the title;
 * - the document's default font colour, which the Word2007 reader stores in
 *   PhpWord's process-wide Settings and the writer puts in its `<style>`
 *   element, must be six hex digits and is black otherwise, and the default
 *   font name is neutralised too;
 * - the text a reader left HTML-escaped is unescaped, because the conversion
 *   turns PhpWord's output escaping on and it would otherwise be escaped
 *   twice: the Word2007 reader escapes text with htmlspecialchars(), the RTF
 *   reader escapes only `<` and `>`, and the others leave it as written.
 *
 * @internal Used by WordDocumentToPdf.
 */
final class DocumentMarkupSanitizer
{
    /**
     * The characters that end a quoted attribute, a tag or a CSS rule, or
     * escape one.
     */
    private const UNSAFE = ['"', "'", '<', '>', '{', '}', ';', '\\'];

    private const COLOUR = '/^(?:auto|#?[0-9A-Fa-f]{6}|#?[0-9A-Fa-f]{3}|[A-Za-z]{1,40})$/D';

    /**
     * Element properties PhpWord's writer escapes, or never writes.
     */
    private const ELEMENT_CONTENT = ['text', 'source', 'target'];

    /**
     * @param  string  $readerName  The PhpWord reader that loaded the document.
     */
    public static function sanitize(PhpWord $phpWord, string $readerName): void
    {
        self::renameRegisteredStyles();

        $seen = [];
        self::visit($phpWord, $readerName, $seen);
        foreach (Style::getStyles() as $style) {
            self::visit($style, $readerName, $seen);
        }

        self::cleanDefaultFont();

        $docInfo = $phpWord->getDocInfo();
        $docInfo->setTitle(self::neutralise((string) $docInfo->getTitle()));
    }

    /**
     * PhpWord's process-wide default font, which the Word2007 reader takes
     * from the document. The writer copies the name into its `<style>`
     * element unescaped before PhpWord 1.2 (and HTML-escaped from 1.2, which
     * does not stop `}` there), and from 1.4 the colour too, unescaped.
     */
    private static function cleanDefaultFont(): void
    {
        $current = PhpWordFontDefaults::current();
        $defaults = PhpWordFontDefaults::phpWordDefaults();
        $clean = [];

        if (array_key_exists(PhpWordFontDefaults::COLOR, $current)) {
            $colour = $current[PhpWordFontDefaults::COLOR];
            $clean[PhpWordFontDefaults::COLOR] = is_string($colour) && preg_match('/^[0-9A-Fa-f]{6}$/D', $colour) === 1
                ? $colour
                : $defaults[PhpWordFontDefaults::COLOR];
        }

        $name = self::neutralise((string) ($current[PhpWordFontDefaults::NAME] ?? ''));
        $clean[PhpWordFontDefaults::NAME] = trim($name) !== '' ? $name : $defaults[PhpWordFontDefaults::NAME];

        $size = $current[PhpWordFontDefaults::SIZE] ?? null;
        if (! (is_int($size) || is_float($size)) || $size <= 0) {
            $clean[PhpWordFontDefaults::SIZE] = $defaults[PhpWordFontDefaults::SIZE];
        }

        PhpWordFontDefaults::restore($clean);
    }

    /**
     * The text as written, from what $readerName stored.
     */
    public static function unescapeText(string $text, string $readerName): string
    {
        return match ($readerName) {
            'Word2007' => htmlspecialchars_decode($text, ENT_QUOTES),
            'RTF' => str_replace(['&lt;', '&gt;'], ['<', '>'], $text),
            default => $text,
        };
    }

    public static function neutralise(string $value): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]/', '', str_replace(self::UNSAFE, '', $value));
    }

    public static function isSafeColour(string $value): bool
    {
        return preg_match(self::COLOUR, $value) === 1;
    }

    /**
     * PhpWord keys its process-wide style registry by name and writes the
     * name into a CSS selector, so a name is neutralised there too, the same
     * way as wherever an element refers to it.
     */
    private static function renameRegisteredStyles(): void
    {
        $registry = new ReflectionProperty(Style::class, 'styles');
        $styles = $registry->getValue();
        if (! is_array($styles)) {
            return;
        }

        $renamed = [];
        foreach ($styles as $name => $style) {
            $renamed[self::neutralise((string) $name)] = $style;
        }
        $registry->setValue(null, $renamed);
    }

    /**
     * @param  array<int, true>  $seen
     */
    private static function visit(object $object, string $readerName, array &$seen): void
    {
        if (isset($seen[spl_object_id($object)]) || ! str_starts_with($object::class, 'PhpOffice\\PhpWord\\')) {
            return;
        }
        $seen[spl_object_id($object)] = true;

        $isStyle = $object instanceof AbstractStyle || str_starts_with($object::class, 'PhpOffice\\PhpWord\\ComplexType\\');
        $isElement = $object instanceof AbstractElement;

        foreach (self::properties($object) as $property) {
            if (! $property->isInitialized($object)) {
                continue;
            }
            $value = $property->getValue($object);
            $name = $property->getName();

            if (is_object($value)) {
                self::visit($value, $readerName, $seen);

                continue;
            }

            if ($property->isReadOnly() || (! $isStyle && ! $isElement)) {
                if (is_array($value)) {
                    self::visitArray($value, $readerName, $seen);
                }

                continue;
            }

            if ($isElement && in_array($name, self::ELEMENT_CONTENT, true)) {
                if ($name === 'text' && is_string($value)) {
                    $property->setValue($object, self::unescapeText($value, $readerName));
                } elseif (is_array($value)) {
                    self::visitArray($value, $readerName, $seen);
                }

                continue;
            }

            $clean = self::clean($value, $name, $property, $readerName, $seen);
            if ($clean !== $value) {
                $property->setValue($object, $clean);
            }
        }
    }

    /**
     * @param  array<int, true>  $seen
     */
    private static function clean(mixed $value, string $name, ReflectionProperty $property, string $readerName, array &$seen): mixed
    {
        if (is_object($value)) {
            self::visit($value, $readerName, $seen);

            return $value;
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::clean($item, $name, $property, $readerName, $seen);
            }

            return $value;
        }

        if (! is_string($value)) {
            return $value;
        }

        if (preg_match('/colou?r|fill/i', $name) === 1) {
            if ($value === '' || self::isSafeColour($value)) {
                return $value;
            }

            $type = $property->getType();

            return $type === null || $type->allowsNull() ? null : '';
        }

        return self::neutralise($value);
    }

    /**
     * @param  array<mixed>  $values
     * @param  array<int, true>  $seen
     */
    private static function visitArray(array $values, string $readerName, array &$seen): void
    {
        foreach ($values as $value) {
            if (is_object($value)) {
                self::visit($value, $readerName, $seen);
            } elseif (is_array($value)) {
                self::visitArray($value, $readerName, $seen);
            }
        }
    }

    /**
     * Every instance property, the private ones each parent class declares
     * included.
     *
     * @return iterable<ReflectionProperty>
     */
    private static function properties(object $object): iterable
    {
        for ($class = new ReflectionClass($object); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if (! $property->isStatic() && $property->getDeclaringClass()->getName() === $class->getName()) {
                    yield $property;
                }
            }
        }
    }
}
