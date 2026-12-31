<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Selection;

use SplFileInfo;

/** Published inputs before generated-file filtering, paired with their selection evidence. */
final readonly class SelectedSources
{
    /** @param array<string, SplFileInfo> $files */
    private function __construct(
        public SelectionRoots $roots,
        public array $files,
        public bool $coversDeclaredRoots,
    ) {}

    /**
     * @param array<string, SplFileInfo> $files
     * @param array<string, string|false> $aliases
     */
    public static function capture(?SelectionRoots $roots, array $files, array $aliases): ?self
    {
        return $roots !== null && $roots->confirmedBy($aliases) ? new self($roots, $files, $roots->declared->coveredBy($files, $aliases)) : null;
    }
}
