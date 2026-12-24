<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling;

use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Core\Symbol\SymbolType;

/** Names what a class depends on most, for the recommendations of the coupling rules. */
final class TopDependencies
{
    private function __construct() {}

    /**
     * Returns a formatted string of top-5 efferent dependencies for a class, sorted by occurrence count.
     *
     * Only works for class-level SymbolPaths when the dependency graph is available.
     */
    public static function of(?SymbolPath $symbolPath, AnalysisContext $context): string
    {
        $dependencyGraph = $context->dependencyGraph;
        if ($symbolPath === null || $dependencyGraph === null) {
            return '';
        }

        if ($symbolPath->getType() !== SymbolType::Class_) {
            return '';
        }

        $dependencies = $dependencyGraph->getClassDependencies($symbolPath);
        if ($dependencies === []) {
            return '';
        }

        $counts = [];
        $targetNames = [];
        foreach ($dependencies as $dep) {
            $targetKey = $dep->targetLogical()->toCanonical();
            $counts[$targetKey] = ($counts[$targetKey] ?? 0) + 1;
            $targetNames[$targetKey] = $dep->targetLogical()->toString();
        }

        arsort($counts);

        $topKeys = \array_slice(array_keys($counts), 0, 5);
        $selected = array_map(static fn(string $targetKey): array => explode('\\', $targetNames[$targetKey]), $topKeys);
        $topNames = [];
        foreach ($selected as $index => $components) {
            $topNames[] = self::shortestUniqueSuffix($components, $index, $selected);
        }

        return 'Top dependencies: ' . implode(', ', $topNames);
    }

    /**
     * @param list<string> $components
     * @param list<list<string>> $selected
     */
    private static function shortestUniqueSuffix(array $components, int $index, array $selected): string
    {
        $componentCount = \count($components);
        for ($depth = 1; $depth <= $componentCount; $depth++) {
            $suffix = implode('\\', \array_slice($components, -$depth));
            if (self::suffixIsUnique($suffix, $depth, $index, $selected)) {
                return $suffix;
            }
        }
        return implode('\\', $components);
    }

    /** @param list<list<string>> $selected */
    private static function suffixIsUnique(string $suffix, int $depth, int $index, array $selected): bool
    {
        foreach ($selected as $otherIndex => $other) {
            if ($index !== $otherIndex && implode('\\', \array_slice($other, -$depth)) === $suffix) {
                return false;
            }
        }
        return true;
    }
}
