<?php

declare(strict_types=1);

namespace Qualimetrix\Manual;

use FilesystemIterator;
use Qualimetrix\Core\Path\RelativePath;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * The English texts of the manual as files. Works inside a PHAR, where
 * `realpath()` and `glob()` do not.
 */
final readonly class ManualLibrary
{
    private const string INDEX = 'llms.txt';

    private string $directory;

    public function __construct(string $directory)
    {
        $this->directory = rtrim($directory, '/\\');
    }

    /**
     * Every page except the index, sorted by path.
     *
     * @return list<RelativePath>
     */
    public function pages(): array
    {
        if (!is_dir($this->directory)) {
            throw new RuntimeException(\sprintf('The manual directory "%s" does not exist.', $this->directory));
        }

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS));
        $paths = [];
        foreach ($files as $file) {
            \assert($file instanceof SplFileInfo);
            $path = str_replace('\\', '/', substr($file->getPathname(), \strlen($this->directory) + 1));
            if (str_ends_with($path, '.md') && !str_ends_with($path, '.ru.md')) {
                $paths[] = $path;
            }
        }
        sort($paths, \SORT_STRING);

        return array_map(RelativePath::fromString(...), $paths);
    }

    public function source(RelativePath $page): string
    {
        return $this->read($page->value());
    }

    /** The map of the whole documentation, published on the website as written. */
    public function index(): string
    {
        return $this->read(self::INDEX);
    }

    private function read(string $path): string
    {
        $content = @file_get_contents($this->directory . '/' . $path);
        if ($content === false) {
            throw new RuntimeException(\sprintf('Cannot read "%s" in the manual directory "%s".', $path, $this->directory));
        }

        return $content;
    }
}
