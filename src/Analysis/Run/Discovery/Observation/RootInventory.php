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
     */
    public function __construct(public array $directories, public array $files, public array $gaps) {}

    public function gapAt(string $path): ?string
    {
        while ($path !== '.') {
            if (isset($this->gaps[$path])) {
                return $this->gaps[$path];
            }
            $path = \dirname($path);
        }

        return $this->gaps['.'] ?? null;
    }
}
