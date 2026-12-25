<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Scope;

use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeDoor;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\RemovedCodeNamespaces;
use Qualimetrix\Core\Path\RelativePath;

/**
 * Observable file-selection facts, and the namespaces of the code selection
 * removed from the run.
 */
final readonly class ScopeFacts
{
    /**
     * @param list<RelativePath> $missingByPaths Regular PHP entries outside selection
     * @param list<RelativePath> $unlistableOutside
     * @param list<RelativePath> $hiddenOutsideDirectories
     * @param RemovedCodeNamespaces|null $removedCode null when they were not surveyed, which counts as unknown
     */
    public function __construct(
        public array $missingByPaths,
        public array $unlistableOutside,
        public array $hiddenOutsideDirectories,
        public bool $namedFilesOnly,
        public int $generatedExcluded = 0,
        public BeyondRoot $beyondRoot = new BeyondRoot(),
        public ?RemovedCodeNamespaces $removedCode = null,
    ) {}

    public function pathsNarrowed(): bool
    {
        return $this->missingByPaths !== [];
    }

    /** Known PHP left out of the run, wherever it lies. */
    public function missingFiles(): int
    {
        return \count($this->missingByPaths) + $this->beyondRoot->missingFiles;
    }

    /**
     * Code known to be absent from the run. Code beyond the project root counts
     * here only: a selector names project paths, so it cannot match there.
     *
     * @return list<ProjectScopeDoor>
     */
    public function absentCodeDoors(): array
    {
        $doors = $this->missingFiles() > 0 ? [ProjectScopeDoor::Paths] : [];
        if ($this->generatedExcluded > 0) {
            $doors[] = ProjectScopeDoor::Generated;
        }

        return $doors;
    }

    public function denominatorUnknown(): bool
    {
        return $this->unlistableOutside !== [] || $this->hiddenOutsideDirectories !== [] || $this->beyondRoot->unlistable !== null;
    }
}
