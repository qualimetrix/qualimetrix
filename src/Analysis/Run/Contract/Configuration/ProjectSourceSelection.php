<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Configuration;

use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Core\Path\AbsolutePath;

/** Project comparison attached to exactly the roots it describes. */
final readonly class ProjectSourceSelection
{
    /** @param list<AbsolutePath> $paths */
    public function __construct(public array $paths, public bool $changed = false, public bool $coversProject = false) {}

    /**
     * An added root can disprove a missing selector without preserving a measurement.
     * Only the same named roots guarantee the same treatment of links and traversal floors.
     *
     * @param list<AbsolutePath> $paths
     * @param list<AbsolutePath> $expected
     */
    public static function compared(array $paths, array $expected, AutoloadDevPolicy $effective, AutoloadDevPolicy $project): self
    {
        $covers = ($effective === $project || $effective === AutoloadDevPolicy::Include)
            && array_diff($expected, $paths) === [];
        $changed = !$covers || $effective !== $project || array_diff($paths, $expected) !== [];

        return new self($paths, $changed, $covers);
    }

    /** @param list<AbsolutePath> $paths */
    public function narrowTo(array $paths): self
    {
        if (!$this->sameRoots($paths)) {
            return new self($paths, changed: true);
        }

        return new self($paths, $this->changed, $this->coversProject);
    }

    /** @param list<AbsolutePath> $paths */
    private function sameRoots(array $paths): bool
    {
        return array_diff($this->paths, $paths) === [] && array_diff($paths, $this->paths) === [];
    }

    /** @return array{changed: bool, covered: bool} */
    public function proof(ProjectScopeState $state, ProjectScopeUniverse $universe, DiscoveredProjectFiles $files): array
    {
        return [
            'changed' => $this->changed,
            'covered' => $this->coversProject && $state === ProjectScopeState::Covered && $universe->namespaceMapUsable
                && $files->skippedEntries === [] && $files->candidates->sources?->coversDeclaredRoots === true,
        ];
    }
}
