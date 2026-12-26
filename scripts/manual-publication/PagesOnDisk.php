<?php

declare(strict_types=1);

namespace Qualimetrix\ManualPublication;

use FilesystemIterator;
use Qualimetrix\Core\Path\RelativePath;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** The English pages that exist, whether or not the index names them. */
final class PagesOnDisk
{
    /** @return list<RelativePath> sorted by path */
    public static function in(string $directory): array
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        $paths = [];
        foreach ($files as $file) {
            \assert($file instanceof SplFileInfo);
            $path = substr($file->getPathname(), \strlen($directory) + 1);
            if (str_ends_with($path, '.md') && !str_ends_with($path, '.ru.md')) {
                $paths[] = $path;
            }
        }
        sort($paths, \SORT_STRING);

        return array_map(RelativePath::fromString(...), $paths);
    }
}
