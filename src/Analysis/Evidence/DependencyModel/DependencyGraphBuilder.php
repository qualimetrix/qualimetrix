<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuild;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\SpellingBindingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ObservedGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Projection\DependencyFacts;
use Qualimetrix\Analysis\Evidence\DependencyModel\Projection\OrdinaryGraph;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;
use Qualimetrix\Core\Symbol\SymbolPath;
use Traversable;

/**
 * Builds a DependencyGraph from a collection of dependencies.
 *
 * Constructs all indexes and precomputes namespace-level Ce/Ca metrics
 * for efficient coupling queries.
 *
 * Dependencies targeting PHP built-in classes are excluded from the coupling
 * views because coupling to stable standard library types does not contribute
 * to architectural risk measured by CBO. An `extends` edge to one stays in the
 * edge list, because DitGlobalCollector and NocCollector read inheritance from
 * it, but no coupling query counts it: not the per-class lists, not Ce/Ca, not
 * either namespace scope.
 *
 * The declaration view keeps every declaration edge, built-in target or not:
 * what a class declares is a fact about the class, and a layer criterion
 * naming `\JsonSerializable` has nothing else to read it from.
 *
 * @qmx-threshold coupling.instability 0.894737 -- Live and replay projections share the same edge filters and canonical graph vocabulary.
 */
final class DependencyGraphBuilder implements ObservedGraphBuilderInterface, SpellingBindingInterface
{
    public function __construct(private readonly ExternalClassSpellingInterface $externalClassSpelling) {}

    public function usesSpelling(ExternalClassSpellingInterface $source): bool
    {
        return $this->externalClassSpelling === $source;
    }

    /**
     * Builds a dependency graph from a collection of dependencies.
     *
     * @param list<Dependency> $dependencies
     * @param iterable<ClassLikeDeclaration> $classLikeDeclarations
     */
    public function build(array $dependencies, iterable $classLikeDeclarations): DependencyGraphBuild
    {
        return $this->assemble($dependencies, $classLikeDeclarations, null);
    }

    public function buildObserved(
        array $dependencies,
        iterable $classLikeDeclarations,
        int $maxEntries = \PHP_INT_MAX,
        int $maxBytes = \PHP_INT_MAX,
    ): DependencyGraphBuild {
        return $this->assemble($dependencies, $classLikeDeclarations, new SpellingObservation($this->externalClassSpelling, $maxEntries, $maxBytes));
    }

    /**
     * @param list<Dependency> $dependencies
     * @param iterable<ClassLikeDeclaration> $classLikeDeclarations
     */
    private function assemble(array $dependencies, iterable $classLikeDeclarations, ?SpellingObservation $observation): DependencyGraphBuild
    {
        $classLikeDeclarations = $classLikeDeclarations instanceof Traversable
            ? iterator_to_array($classLikeDeclarations, false)
            : array_values($classLikeDeclarations);
        $canonical = (new DependencyIdentityCanonicalizer($observation ?? $this->externalClassSpelling))->canonicalize(
            $dependencies,
            $classLikeDeclarations,
        );
        $input = $observation?->lookups === null ? null : new GraphInputEvidence(
            $dependencies,
            $classLikeDeclarations,
            $canonical->canonicalByFold,
            $observation->lookups,
        );
        $dependencies = $canonical->dependencies;
        $classLikeDeclarations = $canonical->declarations;
        $mixed = $canonical->mixedSpellings;
        unset($canonical);
        $declarationDependencies = DependencyGraph::declarationsAmong($dependencies);
        $dependencies = self::retainGraphDependencies($dependencies);
        $native = self::nativeEdges($dependencies);
        $eligible = self::cycleEdges($dependencies);
        $couplingDependencies = self::nativeEdges($eligible);
        [$bySource, $byTarget] = $this->indexCouplingEdges($couplingDependencies);
        [$classes, $leaves] = self::inventory($native, $classLikeDeclarations);
        $namespaceBuilder = new NamespaceCouplingBuilder();
        [$namespaces, $namespaceCouplings] = $namespaceBuilder->build($couplingDependencies, $leaves);
        [$ordinaryClasses, $ordinaryNamespaces] = \count($native) === \count($dependencies)
            ? [$classes, $namespaces]
            : $this->ordinaryInventory($dependencies, $classLikeDeclarations, $namespaceBuilder);

        $graph = new DependencyGraph(
            new OrdinaryGraph($dependencies, $ordinaryClasses, $ordinaryNamespaces, OrdinaryGraph::cycleIndex($eligible, $bySource)),
            $bySource,
            $byTarget,
            $classes,
            $namespaces,
            $namespaceCouplings,
            self::distinctOtherEnds($bySource, static fn(Dependency $dep): SymbolPath => $dep->targetLogical()),
            self::distinctOtherEnds($byTarget, static fn(Dependency $dep): SymbolPath => $dep->sourceLogical()),
            $declarationDependencies,
            $classLikeDeclarations,
        );

        return new DependencyGraphBuild($graph, $mixed, $input);
    }

    public static function facts(CanonicalGraphInput $input): DependencyFacts
    {
        $declarations = new DeclarationEvidence(DeclarationEvidence::declarationsAmong($input->dependencies), $input->declarations);
        $dependencies = self::retainGraphDependencies($input->dependencies);
        [$classes] = self::inventory($dependencies, $input->declarations);

        return new DependencyFacts($declarations, $dependencies, $classes);
    }

    /**
     * @param array<Dependency> $dependencies
     *
     * @return list<Dependency>
     */
    private static function retainGraphDependencies(array $dependencies): array
    {
        return array_values(array_filter(
            $dependencies,
            static fn(Dependency $dependency): bool => $dependency->sourceLogical()->toCanonical() !== $dependency->targetLogical()->toCanonical()
                && ($dependency->type === DependencyType::Extends || !self::isPhpBuiltinClass($dependency->targetLogical())),
        ));
    }

    /**
     * @param list<Dependency> $dependencies
     *
     * @return list<Dependency>
     */
    private static function nativeEdges(array $dependencies): array
    {
        return array_values(array_filter($dependencies, static fn(Dependency $edge): bool => $edge->type !== DependencyType::Docblock));
    }

    /**
     * @param array<Dependency> $dependencies
     *
     * @return list<Dependency>
     */
    public static function cycleEdges(array $dependencies): array
    {
        return array_values(array_filter(
            $dependencies,
            static fn(Dependency $dependency): bool => !self::isPhpBuiltinClass($dependency->targetLogical()),
        ));
    }

    /**
     * @param list<Dependency> $dependencies
     * @param list<ClassLikeDeclaration> $declarations
     *
     * @return array{list<SymbolPath>, list<SymbolPath>}
     */
    private function ordinaryInventory(array $dependencies, array $declarations, NamespaceCouplingBuilder $builder): array
    {
        [$classes, $leaves] = self::inventory($dependencies, $declarations);

        return [$classes, $builder->namespaces($leaves)];
    }

    /**
     * @param list<Dependency> $dependencies
     * @param list<ClassLikeDeclaration> $classLikeDeclarations
     *
     * @return array{list<SymbolPath>, array<string, SymbolPath>}
     */
    private static function inventory(array $dependencies, array $classLikeDeclarations): array
    {
        /** @var array<string, SymbolPath> $classMap */
        $classMap = [];
        /** @var array<string, SymbolPath> $namespaceMap */
        $namespaceMap = [];

        foreach ($classLikeDeclarations as $declaration) {
            $classPath = $declaration->logical->symbolPath;
            $classMap[$classPath->toCanonical()] = $classPath;
            $namespace = $classPath->namespace;
            if ($namespace !== null && !isset($namespaceMap[$namespace])) {
                $namespaceMap[$namespace] = SymbolPath::forNamespace($namespace);
            }
        }

        foreach ($dependencies as $dep) {
            $source = $dep->sourceLogical();
            $target = $dep->targetLogical();
            $sourceKey = $source->toCanonical();
            $targetKey = $target->toCanonical();

            // Collect unique classes
            $classMap[$sourceKey] = $source;
            $classMap[$targetKey] = $target;

            // Collect unique namespaces (deduplicate via array key)
            $sourceNs = $source->namespace;
            $targetNs = $target->namespace;

            if ($sourceNs !== null && !isset($namespaceMap[$sourceNs])) {
                $namespaceMap[$sourceNs] = SymbolPath::forNamespace($sourceNs);
            }
            if ($targetNs !== null && !isset($namespaceMap[$targetNs])) {
                $namespaceMap[$targetNs] = SymbolPath::forNamespace($targetNs);
            }
        }

        return [array_values($classMap), $namespaceMap];
    }

    /**
     * @param list<Dependency> $couplingDependencies
     *
     * @return array{array<string, list<Dependency>>, array<string, list<Dependency>>}
     */
    private function indexCouplingEdges(array $couplingDependencies): array
    {
        $bySource = [];
        $byTarget = [];

        foreach ($couplingDependencies as $dep) {
            $bySource[$dep->sourceLogical()->toCanonical()][] = $dep;
            $byTarget[$dep->targetLogical()->toCanonical()][] = $dep;
        }

        return [$bySource, $byTarget];
    }

    /**
     * Precomputes a class coupling count: for each key of an edge index, the
     * number of unique classes at the other end of its edges. Indexed by
     * source with the target as the other end this is Ce; indexed by target
     * with the source as the other end, Ca.
     *
     * @param array<string, array<Dependency>> $index Dependencies indexed by one end's canonical key
     * @param callable(Dependency): SymbolPath $otherEnd
     *
     * @return array<string, int>
     */
    private static function distinctOtherEnds(array $index, callable $otherEnd): array
    {
        $result = [];

        foreach ($index as $key => $deps) {
            $ends = [];
            foreach ($deps as $dep) {
                $ends[$otherEnd($dep)->toCanonical()] = true;
            }
            $result[$key] = \count($ends);
        }

        return $result;
    }

    /**
     * Checks whether a SymbolPath points to a PHP built-in class or interface.
     */
    private static function isPhpBuiltinClass(SymbolPath $target): bool
    {
        $className = $target->type;

        if ($className === null || $className === '') {
            return false;
        }

        $namespace = $target->namespace;

        // Build FQN for lookup: 'Exception' or 'Random\Randomizer'
        $fqn = ($namespace !== null && $namespace !== '')
            ? $namespace . '\\' . $className
            : $className;

        return PhpBuiltinClassRegistry::isBuiltin($fqn);
    }
}
