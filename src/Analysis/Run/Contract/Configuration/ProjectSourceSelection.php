<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Configuration;

use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Core\Path\AbsolutePath;

/** Project comparison attached to exactly the roots it describes. */
final readonly class ProjectSourceSelection
{
    /**
     * @param list<AbsolutePath> $paths
     * @param list<string> $requiredFiles Canonical inferred file targets that must win during discovery.
     */
    public function __construct(public array $paths, public bool $changed = false, public bool $coversProject = false, private array $requiredFiles = []) {}

    /**
     * An added root can disprove a missing selector without preserving a measurement.
     * Only the same named roots guarantee the same treatment of links and traversal floors.
     *
     * @param list<AbsolutePath> $paths
     * @param list<AbsolutePath> $expected
     */
    public static function compared(array $paths, array $expected, AutoloadDevPolicy $effective, AutoloadDevPolicy $project, PathsAuthorship $authorship): self
    {
        if ($effective !== $project && $effective === AutoloadDevPolicy::Exclude) {
            return new self($paths, changed: true);
        }
        $missing = array_diff($expected, $paths);
        if ($missing !== []) {
            return self::requireFiles($paths, $missing, $authorship);
        }
        $changed = $effective !== $project || array_diff($paths, $expected) !== [];

        return new self($paths, $changed, coversProject: true);
    }

    /**
     * @param list<AbsolutePath> $paths
     * @param array<int, AbsolutePath> $missing
     */
    private static function requireFiles(array $paths, array $missing, PathsAuthorship $authorship): self
    {
        if ($authorship !== PathsAuthorship::Inferred) {
            return new self($paths, changed: true);
        }
        $required = [];
        foreach ($missing as $path) {
            $target = realpath($path->value());
            if ($target === false || !str_ends_with($path->value(), '.php')) {
                return new self($paths, changed: true);
            }
            $required[] = $target;
        }

        return new self($paths, changed: true, coversProject: true, requiredFiles: $required);
    }

    /** @param list<AbsolutePath> $paths */
    public function narrowTo(array $paths): self
    {
        if (!$this->sameRoots($paths)) {
            return new self($paths, changed: true);
        }

        return new self($paths, $this->changed, $this->coversProject, $this->requiredFiles);
    }

    /** @param list<AbsolutePath> $paths */
    private function sameRoots(array $paths): bool
    {
        return array_diff($this->paths, $paths) === [] && array_diff($paths, $this->paths) === [];
    }

    /** @return array{changed: bool, covered: bool} */
    public function proof(ProjectScopeState $state, ProjectScopeUniverse $universe, DiscoveredProjectFiles $files): array
    {
        $sources = $files->candidates->sources;

        return [
            'changed' => $this->changed,
            'covered' => $this->coversProject && $state === ProjectScopeState::Covered && $universe->namespaceMapUsable
                && $files->skippedEntries === [] && $sources !== null && $sources->coversDeclaredRoots
                && $sources->roots->declared->requiresAll($this->requiredFiles),
        ];
    }
}
