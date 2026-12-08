<?php

namespace Bherila\GenAiLaravel\FileConversion;

use Bherila\GenAiLaravel\Exceptions\GenAiFatalException;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A private directory in the system temp dir, for one conversion.
 *
 * @internal Used by WordDocumentToPdf and IsolatedConverter.
 */
final class TempDirectory
{
    /**
     * A fresh directory only this user can enter.
     *
     * @throws GenAiFatalException
     */
    public static function create(string $prefix, string $owner): string
    {
        $base = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $dir = $base.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(12));
            if (@mkdir($dir, 0700)) {
                return $dir;
            }
        }

        throw new GenAiFatalException($owner.': failed to allocate a temp directory.');
    }

    /**
     * A fresh subdirectory of one made by create().
     *
     * @throws GenAiFatalException
     */
    public static function createIn(string $dir, string $name, string $owner): string
    {
        $path = $dir.DIRECTORY_SEPARATOR.$name;
        if (! @mkdir($path, 0700)) {
            throw new GenAiFatalException($owner.': failed to allocate a temp directory.');
        }

        return $path;
    }

    /**
     * Remove a directory and everything in it. A link is removed as a link,
     * never followed.
     */
    public static function remove(string $dir): void
    {
        if (! is_dir($dir) || is_link($dir)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $entry */
        foreach ($entries as $entry) {
            if ($entry->isDir() && ! $entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($dir);
    }
}
