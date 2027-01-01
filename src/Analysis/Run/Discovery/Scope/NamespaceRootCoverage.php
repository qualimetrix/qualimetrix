<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Scope;

use InvalidArgumentException;
use Qualimetrix\Analysis\Run\Configuration\ProjectScopePaths;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse;
use Qualimetrix\Core\Path\AbsolutePath;
use ValueError;

/** Unselected PSR-4 locations affect compatible heads independently of project measurement. */
final class NamespaceRootCoverage
{
    /** @return iterable<string> Declared targets and unselected dev locations, without probing the tree. */
    public static function targetNames(ProjectScopeUniverse $universe): iterable
    {
        foreach ($universe->denominator as $row) {
            yield $row['path']->value();
        }
        foreach ($universe->manifestFacts->development->psr4Roots() as $locations) {
            foreach ($locations as $target) {
                try {
                    yield ComposerTarget::written($universe->projectRoot, $target)->value();
                } catch (InvalidArgumentException) {
                    continue;
                }
            }
        }
    }

    /**
     * @param array<string, true> $visited
     *
     * @return list<string>
     */
    public static function unavailablePrefixes(ProjectScopeUniverse $universe, array $visited): array
    {
        $known = [];
        foreach ($universe->denominator as $row) {
            $known[$row['target']] = isset($visited['run:' . $row['path']->value()]);
        }
        $unavailable = [];
        foreach ($universe->manifestFacts->psr4Roots() as $prefix => $locations) {
            foreach ($locations as $target) {
                $known[$target] ??= self::known($universe->manifestFacts->root, $target, $visited);
                if (!$known[$target]) {
                    $unavailable[] = (string) $prefix;
                    break;
                }
            }
        }

        return $unavailable;
    }

    /** @param array<string, true> $visited */
    private static function known(AbsolutePath $root, string $target, array $visited): bool
    {
        try {
            [$path, $physical] = ComposerTarget::resolve($root, $target);
        } catch (InvalidArgumentException|ValueError) {
            // A disabled dev mapping cannot refuse the run or establish absence.
            return false;
        }

        return $physical === false ? ProjectScopePaths::confirmedMissing($path) : isset($visited['run:' . $physical]);
    }
}
