<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Analysis\Run\Source\SourceStat;
use Qualimetrix\Core\FileTarget\FileIdentity;

/**
 * Exact project-relative paths; a gap makes absence below it undecidable.
 *
 * @phpstan-import-type Sample from SourceStat
 */
final readonly class RootInventory
{
    /**
     * @param array<string, FileIdentity> $directories
     * @param array<string, Sample> $files
     * @param array<string, string> $gaps
     * @param array<string, RootRoute>|null $routes The admitted selection, including absent directories.
     * @param array<string, Sample> $fileAncestors Regular files blocking a directory route outside every requested subtree.
     */
    public function __construct(
        public array $directories,
        public array $files,
        public array $gaps,
        private ?array $routes = null,
        public array $fileAncestors = [],
    ) {}

    public function covers(string $name): bool
    {
        if (isset($this->files[$name]) || isset($this->directories[$name]) || isset($this->gaps[$name])) {
            return true;
        }

        return $this->routes !== null && RootRoute::covers($this->routes, $name);
    }

    public function gapAt(string $path): ?string
    {
        return self::coveringGap($this->gaps, $path);
    }

    /** @param array<string, string> $gaps */
    public static function coveringGap(array $gaps, string $path): ?string
    {
        if ($gaps === []) {
            return null;
        }
        while ($path !== '.') {
            if (isset($gaps[$path])) {
                return $gaps[$path];
            }
            $path = \dirname($path);
        }

        return $gaps['.'] ?? null;
    }
}
