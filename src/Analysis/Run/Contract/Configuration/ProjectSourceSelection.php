<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Configuration;

use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Core\Path\AbsolutePath;

/** Project comparison attached to exactly the roots it describes. */
final readonly class ProjectSourceSelection
{
    /** @param list<AbsolutePath> $paths */
    public function __construct(public array $paths, public ?bool $matchesProject = null) {}

    /** @param list<AbsolutePath> $paths */
    public function narrowTo(array $paths): self
    {
        return new self($paths, $this->sameRoots($paths) ? $this->matchesProject : false);
    }

    /** @param list<AbsolutePath> $paths */
    public function sameRoots(array $paths): bool
    {
        return array_diff($this->paths, $paths) === [] && array_diff($paths, $this->paths) === [];
    }

    /** False identifies an override; null means that evidence is missing. */
    public function proof(ProjectScopeState $state, ProjectScopeUniverse $universe, DiscoveredProjectFiles $files): ?bool
    {
        if ($this->matchesProject !== true) {
            return $this->matchesProject;
        }

        return $state === ProjectScopeState::Covered && $universe->namespaceMapUsable && $files->skippedEntries === []
            && self::includesNamedPhpTargets($universe, $files) ? true : null;
    }

    /** @return array<string, true> Named PHP links that a walk of their canonical targets ignores. */
    private static function namedPhpTargets(ProjectScopeUniverse $universe): array
    {
        $required = [];
        foreach ($universe->denominator as $row) {
            $physical = $row['path']->value();
            if (str_ends_with(rtrim($row['target'], '/'), '.php') && !str_ends_with($physical, '.php') && !$row['path']->isDirectory()) {
                $required[$physical] = true;
            }
        }
        return $required;
    }

    private static function includesNamedPhpTargets(ProjectScopeUniverse $universe, DiscoveredProjectFiles $files): bool
    {
        $required = self::namedPhpTargets($universe);
        if ($required === []) {
            return true;
        }
        $routes = $files->candidates->sources?->roots->addresses();
        if ($routes === null) {
            return false;
        }
        foreach ($files->eligibleFiles as $file) {
            $input = $file->getPathname();
            if ($routes->links[$input] ?? false) {
                unset($required[$routes->addresses[$input]]);
            }
        }

        return $required === [];
    }
}
