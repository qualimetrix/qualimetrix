<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Configuration;

use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestFacts;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;

/** Bound the existing universe first, then either retention or a fresh path comparison. */
final readonly class UniverseAdmission
{
    public function __construct(private ObservationBudget $budget) {}

    public function fits(ProjectScopeUniverse $universe): bool
    {
        return $this->budget->row($universe->projectRoot->value())
            && $this->budget->fields([$universe->denominator, $universe->prunedTargets, $universe->pathResolutions])
            && $this->manifest($universe->manifestFacts);
    }

    private function manifest(ComposerManifestFacts $manifest): bool
    {
        if (!$this->budget->row($manifest->root->value(), $manifest->name, $manifest->vendorDirectory)) {
            return false;
        }
        foreach ($manifest->issues as $issue) {
            if (!$this->budget->row($issue->source, $issue->detail) || !$this->budget->fields($issue->location)) {
                return false;
            }
        }

        return $this->budget->fields([$manifest->production->mappings, $manifest->development->mappings]);
    }

    /** Both sections bound the merged map without rebuilding it. */
    public function derivedMap(ProjectScopeUniverse $universe): bool
    {
        $manifest = $universe->manifestFacts;

        return $this->budget->fields([$manifest->production->psr4Roots(), $manifest->development->psr4Roots()]);
    }

    public function reconstruction(ProjectScopeUniverse $universe, string $root): bool
    {
        $manifest = $universe->manifestFacts;
        foreach ([$manifest->production, $manifest->development] as $section) {
            if (!$this->targets($section->mappings, $root)) {
                return false;
            }
        }
        foreach ($manifest->issues as $issue) {
            // Filtered issues, reason objects and both comparison projections.
            if (!$this->budget->reserve(12, 128) || !$this->budget->fields([$issue->location, $issue->detail])) {
                return false;
            }
        }

        return $this->budget->reserve(12, 128) && $this->derivedMap($universe);
    }

    /** @param array<string, list<string>|array<string, list<string>>> $mappings */
    private function targets(array $mappings, string $root): bool
    {
        foreach ($mappings as $mapping) {
            foreach ($mapping as $entry) {
                foreach (\is_array($entry) ? $entry : [$entry] as $path) {
                    if (!$this->route($root, $path)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /** Written run paths are already normalized. Only canonicalization and the comparison lists remain. */
    public function resolution(string $path): bool
    {
        return $this->budget->reserve(12, 3 * \PHP_MAXPATHLEN)
            && $this->budget->row($path, $path, $path);
    }

    public function lexicalPath(string $root, string $target): bool
    {
        // Joined input, split and resolved segments, imploded and absolute spelling.
        $segments = substr_count($root, '/') + substr_count($target, '/') + 2;
        $length = \strlen($root) + 1 + \strlen($target);

        return $length <= intdiv(\PHP_INT_MAX, 5) && $this->budget->reserve(2 * $segments + 1, 5 * $length);
    }

    private function route(string $root, string $path): bool
    {
        // Section flattening, deduplication, partition, resolution, reasons,
        // sorting and both pathFacts lists. Charge even a duplicate target.
        if (!$this->budget->reserve(32, 3 * \PHP_MAXPATHLEN)) {
            return false;
        }
        foreach ([$root, $path] as $part) {
            $length = \strlen($part);
            if ($length > intdiv(\PHP_INT_MAX, 16) || !$this->budget->reserve(8 * (substr_count($part, '/') + 1), 16 * $length)) {
                return false;
            }
        }

        return true;
    }
}
