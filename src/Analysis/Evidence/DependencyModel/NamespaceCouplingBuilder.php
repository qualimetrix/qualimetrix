<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Builds the own and subtree coupling views of the graph's namespace universe.
 *
 * @phpstan-type Scope array{efferent: array<string, array<string, true>>, afferent: array<string, array<string, true>>}
 */
final class NamespaceCouplingBuilder
{
    /**
     * @param array<string, SymbolPath> $leafNamespaces
     *
     * @return list<SymbolPath>
     */
    public function namespaces(array $leafNamespaces): array
    {
        return array_values($this->expandNamespaceUniverse($leafNamespaces)[0]);
    }

    /**
     * @param list<Dependency> $dependencies
     * @param array<string, SymbolPath> $leafNamespaces
     *
     * @return array{list<SymbolPath>, NamespaceCouplings}
     */
    public function build(array $dependencies, array $leafNamespaces): array
    {
        [$namespaceMap, $parentNamespaces] = $this->expandNamespaceUniverse($leafNamespaces);
        $own = $this->ownCouplings($dependencies, $namespaceMap);
        $rollup = $parentNamespaces === []
            ? $own
            : $this->withParentCouplings($dependencies, $parentNamespaces, $own);

        return [
            array_values($namespaceMap),
            NamespaceCouplings::fromScopes(
                $rollup['efferent'],
                $rollup['afferent'],
                $own['efferent'],
                $own['afferent'],
            ),
        ];
    }

    /**
     * @param array<string, SymbolPath> $leafNamespaces
     *
     * @return array{array<string, SymbolPath>, array<string, SymbolPath>}
     */
    private function expandNamespaceUniverse(array $leafNamespaces): array
    {
        $namespaceMap = [];
        foreach ($leafNamespaces as $namespace) {
            $namespaceMap[$namespace->toCanonical()] = $namespace;
        }

        $parents = [];
        foreach (array_keys($leafNamespaces) as $namespace) {
            while (($separator = strrpos($namespace, '\\')) !== false) {
                $namespace = substr($namespace, 0, $separator);
                $parents[$namespace] ??= SymbolPath::forNamespace($namespace);
            }
        }
        foreach ($parents as $parent) {
            $namespaceMap[$parent->toCanonical()] = $parent;
        }

        return [$namespaceMap, $parents];
    }

    /**
     * @param list<Dependency> $dependencies
     * @param array<string, SymbolPath> $namespaceMap
     *
     * @return Scope
     */
    private function ownCouplings(array $dependencies, array $namespaceMap): array
    {
        $ce = $ca = array_fill_keys(array_keys($namespaceMap), []);

        $canonicalCache = [];
        foreach ($dependencies as $dependency) {
            $source = $dependency->sourceLogical();
            $target = $dependency->targetLogical();
            if ($source->namespace === $target->namespace) {
                continue;
            }
            if ($source->namespace !== null) {
                $key = $canonicalCache[$source->namespace] ??= SymbolPath::forNamespace($source->namespace)->toCanonical();
                $ce[$key][$target->toCanonical()] = true;
            }
            if ($target->namespace !== null) {
                $key = $canonicalCache[$target->namespace] ??= SymbolPath::forNamespace($target->namespace)->toCanonical();
                $ca[$key][$source->toCanonical()] = true;
            }
        }

        return ['efferent' => $ce, 'afferent' => $ca];
    }

    /**
     * @param list<Dependency> $dependencies
     * @param array<string, SymbolPath> $parentNamespaces
     * @param Scope $own
     *
     * @return Scope
     */
    private function withParentCouplings(array $dependencies, array $parentNamespaces, array $own): array
    {
        $ce = $own['efferent'];
        $ca = $own['afferent'];
        $canonical = [];
        foreach ($parentNamespaces as $name => $path) {
            $canonical[$name] = $path->toCanonical();
            $ce[$canonical[$name]] = [];
            $ca[$canonical[$name]] = [];
        }

        foreach ($dependencies as $dependency) {
            $source = $dependency->sourceLogical();
            $target = $dependency->targetLogical();
            if ($source->namespace === null || $target->namespace === null || $source->namespace === $target->namespace) {
                continue;
            }
            $sourceScopes = self::parentScopesOf($source->namespace, $canonical);
            $targetScopes = self::parentScopesOf($target->namespace, $canonical);
            foreach (array_diff_key($sourceScopes, $targetScopes) as $key) {
                $ce[$key][$target->toCanonical()] = true;
            }
            foreach (array_diff_key($targetScopes, $sourceScopes) as $key) {
                $ca[$key][$source->toCanonical()] = true;
            }
        }

        return ['efferent' => $ce, 'afferent' => $ca];
    }

    /**
     * @param array<string, string> $canonicalByName
     *
     * @return array<string, string>
     */
    private static function parentScopesOf(string $namespace, array $canonicalByName): array
    {
        $scopes = [];
        while (true) {
            if (isset($canonicalByName[$namespace])) {
                $scopes[$namespace] = $canonicalByName[$namespace];
            }
            $separator = strrpos($namespace, '\\');
            if ($separator === false) {
                return $scopes;
            }
            $namespace = substr($namespace, 0, $separator);
        }
    }
}
