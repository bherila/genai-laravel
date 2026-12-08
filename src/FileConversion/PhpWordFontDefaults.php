<?php

namespace Bherila\GenAiLaravel\FileConversion;

use PhpOffice\PhpWord\Settings;
use ReflectionClass;

/**
 * PhpWord's process-wide default font: the name, size and, from PhpWord 1.4,
 * colour that the Word2007 reader takes from a document's `w:docDefaults` and
 * the HTML writer copies into its `<style>` element.
 *
 * Each is read and written as the static property it is, because the
 * accessors are not the same across PhpWord 1.x: the colour and its accessors
 * do not exist before 1.4 (nor does the writer emit a default colour there),
 * and the setters refuse or convert some values a host may have set.
 *
 * @internal Used by WordDocumentToPdf and DocumentMarkupSanitizer.
 */
final class PhpWordFontDefaults
{
    public const NAME = 'defaultFontName';

    public const SIZE = 'defaultFontSize';

    public const COLOR = 'defaultFontColor';

    /**
     * PhpWord's own value for each setting this version has.
     *
     * @return array<string, mixed>
     */
    public static function phpWordDefaults(): array
    {
        return array_intersect_key([
            self::NAME => Settings::DEFAULT_FONT_NAME,
            self::SIZE => Settings::DEFAULT_FONT_SIZE,
            self::COLOR => Settings::DEFAULT_FONT_COLOR,
        ], self::current());
    }

    /**
     * The value of each setting this version has.
     *
     * @return array<string, mixed>
     */
    public static function current(): array
    {
        $settings = new ReflectionClass(Settings::class);
        $values = [];
        foreach ([self::NAME, self::SIZE, self::COLOR] as $name) {
            if ($settings->hasProperty($name)) {
                $values[$name] = $settings->getProperty($name)->getValue();
            }
        }

        return $values;
    }

    /**
     * Put back values current() returned.
     *
     * @param  array<string, mixed>  $values
     */
    public static function restore(array $values): void
    {
        $settings = new ReflectionClass(Settings::class);
        foreach ($values as $name => $value) {
            if ($settings->hasProperty($name)) {
                $settings->getProperty($name)->setValue(null, $value);
            }
        }
    }
}
