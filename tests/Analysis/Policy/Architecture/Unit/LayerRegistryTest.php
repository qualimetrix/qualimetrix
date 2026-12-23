<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use ReflectionProperty;

#[CoversClass(LayerRegistry::class)]
#[CoversClass(LayerMatch::class)]
final class LayerRegistryTest extends TestCase
{
    #[Test]
    public function itReturnsTheLayerNameForASingleMatchingLayer(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('controller', new MembershipSpec(['App\\Controller'])),
        ]);

        self::assertSame(
            'controller',
            $registry->resolveLayer(SymbolPath::forClass('App\\Controller', 'UserController')),
        );
    }

    #[Test]
    public function itReturnsNullWhenTheSingleLayerDoesNotMatch(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('controller', new MembershipSpec(['App\\Controller'])),
        ]);

        self::assertNull(
            $registry->resolveLayer(SymbolPath::forClass('App\\Service', 'UserService')),
        );
    }

    #[Test]
    public function itReturnsNullForAnEmptyRegistry(): void
    {
        $registry = new LayerRegistry([]);

        self::assertNull(
            $registry->resolveLayer(SymbolPath::forClass('App\\Service', 'UserService')),
        );
    }

    #[Test]
    public function itResolvesToTheFirstDeclaredLayerWhenTheNarrowerLayerComesFirst(): void
    {
        // The narrower layer is declared first → it wins for classes inside its scope.
        $registry = new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(['App\\Service\\**'])),
            new LayerDefinition('any', new MembershipSpec(['App\\**'])),
        ]);

        self::assertSame(
            'service',
            $registry->resolveLayer(SymbolPath::forClass('App\\Service', 'UserService')),
        );
    }

    #[Test]
    public function itResolvesToTheFirstDeclaredLayerWhenTheBroaderLayerComesFirst(): void
    {
        // Reversed order: the broad layer wins, shadowing the narrower one.
        $registry = new LayerRegistry([
            new LayerDefinition('any', new MembershipSpec(['App\\**'])),
            new LayerDefinition('service', new MembershipSpec(['App\\Service\\**'])),
        ]);

        self::assertSame(
            'any',
            $registry->resolveLayer(SymbolPath::forClass('App\\Service', 'UserService')),
        );
    }

    #[Test]
    public function itLetsAFinalCatchAllLayerCaptureTheResidual(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(['App\\Service\\**'])),
            new LayerDefinition('catchall', new MembershipSpec(['**'])),
        ]);

        // App\Service goes to service.
        self::assertSame('service', $registry->resolveLayer(SymbolPath::forClass('App\\Service', 'Foo')));
        // Everything else goes to catchall.
        self::assertSame('catchall', $registry->resolveLayer(SymbolPath::forClass('Other\\Bar', 'Baz')));
    }

    #[Test]
    public function itCachesTheResultAcrossRepeatedInvocations(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(['App\\Service'])),
            new LayerDefinition('controller', new MembershipSpec(['App\\Controller'])),
        ]);

        $symbol = SymbolPath::forClass('App\\Service', 'UserService');

        $first = $registry->resolveLayer($symbol);
        $second = $registry->resolveLayer($symbol);
        $third = $registry->resolveLayer($symbol);

        self::assertSame('service', $first);
        self::assertSame($first, $second);
        self::assertSame($first, $third);
    }

    #[Test]
    public function itPopulatesTheSharedMatchCache(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(['App\\Service'])),
        ]);

        $reflection = new ReflectionProperty(LayerRegistry::class, 'matchCache');
        self::assertSame([], $reflection->getValue($registry), 'Cache starts empty.');

        $symbol = SymbolPath::forClass('App\\Service', 'UserService');
        $registry->resolveLayer($symbol);

        $cache = $reflection->getValue($registry);
        self::assertIsArray($cache);
        self::assertArrayHasKey($symbol->toCanonical(), $cache);

        // One cache entry carries EVERY output of the single walk: the match
        // list, the layers an `exclude:` clause removed the class from, the
        // layers the run could not answer that bear on its assignment, the
        // matching layers whose `exclude:` could not answer, the layers that
        // could still own it, the matches the run established, and where its
        // chain stopped.
        $entry = $cache[$symbol->toCanonical()];
        self::assertSame(['matches', 'excluded', 'undecided', 'unansweredExcludes', 'contenders', 'established', 'chainStopsAt'], array_keys($entry));
        self::assertSame($entry['matches'], $entry['established']);
        self::assertCount(1, $entry['matches']);
        self::assertSame('service', $entry['matches'][0]->layerName);
        self::assertSame([], $entry['excluded']);
        self::assertSame([], $entry['undecided']);
        self::assertSame([], $entry['chainStopsAt']);

        $registry->resolveLayer(SymbolPath::forClass('Other\\Place', 'Foo'));
        $cache = $reflection->getValue($registry);
        self::assertCount(2, $cache, 'Negative result (empty match list) is cached separately.');
    }

    /**
     * The preservation half of the `exclude:` evidence: telling an excluded
     * class from a non-matching one must not change what membership answers.
     * `snapshot:views:assignment`, shadow evidence and every layer assignment
     * read {@see LayerRegistry::resolveAll()}, and an excluded class has
     * always been — and stays — a class the layer does not hold.
     */
    #[Test]
    public function itStillResolvesAnExcludedClassToNoLayerAtAll(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(
                ['App\Service\**'],
                exclude: new ExcludeSpec(['App\Service\Legacy\**']),
            )),
        ]);

        $excluded = SymbolPath::forClass('App\Service\Legacy', 'OldService');
        $kept = SymbolPath::forClass('App\Service', 'UserService');

        self::assertSame([], $registry->resolveAll($excluded));
        self::assertNull($registry->resolveLayer($excluded));
        self::assertSame(['service'], array_map(
            static fn(LayerMatch $match): string => $match->layerName,
            $registry->resolveAll($kept),
        ));
    }

    /**
     * The added half: which layers the clause removed the class from is
     * answerable, and answered only for the class the clause actually
     * removed. A class no positive criterion caught was never offered to the
     * clause, so its list is empty for a different reason — the distinction
     * `architecture.unmatched-exclude` rests on.
     */
    #[Test]
    public function itNamesTheLayersAnExcludeClauseRemovedAClassFrom(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(
                ['App\Service\**'],
                exclude: new ExcludeSpec(['App\Service\Legacy\**']),
            )),
        ]);

        self::assertSame(
            ['service'],
            $registry->excludedLayers(SymbolPath::forClass('App\Service\Legacy', 'OldService')),
        );
        self::assertSame([], $registry->excludedLayers(SymbolPath::forClass('App\Service', 'UserService')));
        self::assertSame([], $registry->excludedLayers(SymbolPath::forClass('Other\Place', 'Foo')));
    }

    /**
     * Both answers come out of one cached walk, so asking for one must not
     * leave the other unpopulated — two parallel caches would drift apart at
     * exactly this call order.
     */
    #[Test]
    public function itAnswersBothExitsOfTheWalkFromOneCacheEntry(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(
                ['App\Service\**'],
                exclude: new ExcludeSpec(['App\Service\Legacy\**']),
            )),
        ]);

        $excluded = SymbolPath::forClass('App\Service\Legacy', 'OldService');

        // resolveAll first, excludedLayers off the cache.
        self::assertSame([], $registry->resolveAll($excluded));
        self::assertSame(['service'], $registry->excludedLayers($excluded));

        $registry->clearCache();

        // And the other way round.
        self::assertSame(['service'], $registry->excludedLayers($excluded));
        self::assertSame([], $registry->resolveAll($excluded));
    }

    #[Test]
    public function itReturnsTheSameNegativeResultFromTheCache(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(['App\\Service'])),
        ]);

        $symbol = SymbolPath::forClass('Other\\Place', 'Foo');

        // Both lookups for out-of-layer class should consistently return null.
        self::assertNull($registry->resolveLayer($symbol));
        self::assertNull($registry->resolveLayer($symbol));
    }

    #[Test]
    public function itReturnsNullForAnEmptyNamespaceAndEmptyType(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('global', new MembershipSpec(['Foo'])),
        ]);

        // A SymbolPath with both namespace and type empty (a namespace-only path with empty namespace).
        $symbol = SymbolPath::forNamespace('');

        self::assertNull($registry->resolveLayer($symbol));
    }

    #[Test]
    public function itMatchesByBareTypeWhenTheNamespaceIsEmpty(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('global', new MembershipSpec(['GlobalClass'])),
        ]);

        $symbol = SymbolPath::forClass('', 'GlobalClass');

        self::assertSame('global', $registry->resolveLayer($symbol));
    }

    #[Test]
    public function itHandlesUnicodeNamespacesAndTypesGracefully(): void
    {
        // PHP permits non-ASCII characters in namespace and class identifiers
        // (see https://www.php.net/manual/en/language.namespaces.basics.php —
        // identifiers follow the standard PHP rules). Layer matching must
        // therefore route a class whose FQN contains multibyte characters to
        // the layer whose pattern declares the same characters. The pattern
        // matcher relies on byte-level operations in CapturePattern, so
        // byte-equal multibyte sequences
        // must continue to match without surprises.
        $registry = new LayerRegistry([
            new LayerDefinition('domain', new MembershipSpec(['Приложение\\Домен'])),
            new LayerDefinition('legacy-ascii', new MembershipSpec(['App\\Legacy'])),
        ]);

        // Direct hit on the Unicode prefix.
        self::assertSame(
            'domain',
            $registry->resolveLayer(SymbolPath::forClass('Приложение\\Домен', 'Заказ')),
            'Class whose FQN starts with the Unicode layer prefix must route to that layer.',
        );

        // Glob double-star against a multibyte prefix.
        $globRegistry = new LayerRegistry([
            new LayerDefinition('domain', new MembershipSpec(['Приложение\\Домен\\**'])),
        ]);
        self::assertSame(
            'domain',
            $globRegistry->resolveLayer(SymbolPath::forClass('Приложение\\Домен\\Заказы', 'Корзина')),
            'Glob pattern with non-ASCII characters must match descendants.',
        );

        // Unicode FQN that does not match must fall through to null.
        self::assertNull(
            $registry->resolveLayer(SymbolPath::forClass('Другое\\Пространство', 'Класс')),
            'Non-matching Unicode FQN must return null, not throw.',
        );

        // ASCII layer remains unaffected by the Unicode entry.
        self::assertSame(
            'legacy-ascii',
            $registry->resolveLayer(SymbolPath::forClass('App\\Legacy', 'OldThing')),
            'Pure-ASCII paths continue to match alongside Unicode entries.',
        );
    }

    #[Test]
    public function itResolvesANamespaceOnlyPath(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(['App\\Service'])),
        ]);

        // Namespace-level SymbolPath (no type). FQN = the namespace itself.
        $symbol = SymbolPath::forNamespace('App\\Service');

        self::assertSame('service', $registry->resolveLayer($symbol));
    }

    #[Test]
    public function itRoutesANamespaceAndItsClassToTheSameLayer(): void
    {
        // Pins the by-design contract: a prefix-mode pattern matches both the
        // namespace symbol AND classes under it. Today only class-level lookups
        // reach the registry, but future layer-aware metrics over namespace
        // symbols inherit this consistent behavior.
        $registry = new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(['App\\Service'])),
        ]);

        self::assertSame(
            'service',
            $registry->resolveLayer(SymbolPath::forNamespace('App\\Service')),
            'Pure-namespace SymbolPath must route to the layer whose pattern is the namespace prefix.',
        );
        self::assertSame(
            'service',
            $registry->resolveLayer(SymbolPath::forClass('App\\Service', 'UserService')),
            'Class under the same namespace must route to the same layer.',
        );
    }

    #[Test]
    public function itReturnsEveryMatchingLayerInDeclarationOrder(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('any', new MembershipSpec(['App\\**'])),
            new LayerDefinition('service', new MembershipSpec(['App\\Service\\**'])),
            new LayerDefinition('special', new MembershipSpec(['App\\Service\\Special\\**'])),
        ]);

        $matches = $registry->resolveAll(SymbolPath::forClass('App\\Service\\Special', 'Foo'));

        self::assertCount(3, $matches);
        self::assertSame('any', $matches[0]->layerName);
        self::assertSame('App\\**', $matches[0]->matchedCriteria[0]->value);
        self::assertSame('service', $matches[1]->layerName);
        self::assertSame('App\\Service\\**', $matches[1]->matchedCriteria[0]->value);
        self::assertSame('special', $matches[2]->layerName);
        self::assertSame('App\\Service\\Special\\**', $matches[2]->matchedCriteria[0]->value);
    }

    #[Test]
    public function itReturnsAnEmptyListWhenNoLayerMatches(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(['App\\Service'])),
        ]);

        self::assertSame([], $registry->resolveAll(SymbolPath::forClass('Other\\Place', 'Foo')));
    }

    #[Test]
    public function itCachesTheResolveAllResult(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('any', new MembershipSpec(['App\\**'])),
            new LayerDefinition('service', new MembershipSpec(['App\\Service\\**'])),
        ]);

        $symbol = SymbolPath::forClass('App\\Service', 'Foo');

        $first = $registry->resolveAll($symbol);
        $second = $registry->resolveAll($symbol);

        self::assertSame($first, $second, 'resolveAll() result must be cached and returned identically on repeat lookups.');
    }

    #[Test]
    public function itSharesTheSameCacheBetweenResolveAllAndResolveLayer(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('any', new MembershipSpec(['App\\**'])),
            new LayerDefinition('service', new MembershipSpec(['App\\Service\\**'])),
        ]);

        $reflection = new ReflectionProperty(LayerRegistry::class, 'matchCache');
        self::assertSame([], $reflection->getValue($registry));

        $symbol = SymbolPath::forClass('App\\Service', 'Foo');

        // Populate the cache via resolveAll, then verify resolveLayer is satisfied
        // from the same cache without re-walking the pattern list.
        $registry->resolveAll($symbol);

        $cache = $reflection->getValue($registry);
        self::assertIsArray($cache);
        self::assertCount(1, $cache, 'resolveAll populates a single cache entry.');
        self::assertArrayHasKey($symbol->toCanonical(), $cache);

        $assigned = $registry->resolveLayer($symbol);
        self::assertSame('any', $assigned, 'resolveLayer reads the first entry off the shared cache.');

        $cache = $reflection->getValue($registry);
        self::assertCount(1, $cache, 'resolveLayer must not populate a separate cache entry — both methods share one cache.');

        // The reverse direction also shares the cache.
        $other = SymbolPath::forClass('App\\Other', 'Bar');
        $registry->resolveLayer($other);
        self::assertCount(2, $reflection->getValue($registry));

        $registry->resolveAll($other);
        self::assertCount(2, $reflection->getValue($registry), 'resolveAll after resolveLayer must hit the existing cache entry.');
    }

    #[Test]
    public function itDropsTheResolveAllCacheOnBindGraphSoStaleMatchesCannotLeakBetweenRuns(): void
    {
        // Companion test to `itDropsTheCacheOnBindGraphSoStaleAssignmentsCannotLeakBetweenRuns`,
        // which exercises the same invalidation invariant through resolveLayer().
        // Since resolveAll() and resolveLayer() share the same `$matchCache`
        // (see `itSharesTheSameCacheBetweenResolveAllAndResolveLayer`), bindGraph() must
        // drop entries that resolveAll() observed too — otherwise a class
        // could surface in the previous run's match list after the graph
        // changed underneath it.
        $registry = new LayerRegistry([
            new LayerDefinition(
                'aggregates',
                new MembershipSpec(extends: ['App\\Domain\\Base']),
            ),
            new LayerDefinition(
                'patterned',
                new MembershipSpec(patterns: ['App\\Domain\\**']),
            ),
        ]);

        $klass = SymbolPath::forClass('App\\Domain', 'User');
        $base = SymbolPath::forClass('App\\Domain', 'Base');
        $other = SymbolPath::forClass('App\\Domain', 'Other');

        // Run 1: User extends Base AND matches the pattern layer → both layers fire.
        $registry->bindGraph(self::graphWith([[$klass, $base, DependencyType::Extends]]));
        $firstMatches = $registry->resolveAll($klass);
        self::assertCount(2, $firstMatches, 'Both extends and pattern layers must fire under the bound graph.');
        $firstNames = array_map(static fn(LayerMatch $m): string => $m->layerName, $firstMatches);
        self::assertSame(['aggregates', 'patterned'], $firstNames);

        // Run 2: User now extends Other (no longer Base). resolveAll() must
        // observe the rebind and drop the `aggregates` membership; only the
        // pattern-driven layer should remain.
        $registry->bindGraph(self::graphWith([[$klass, $other, DependencyType::Extends]]));
        $secondMatches = $registry->resolveAll($klass);
        $secondNames = array_map(static fn(LayerMatch $m): string => $m->layerName, $secondMatches);
        self::assertSame(['patterned'], $secondNames, 'bindGraph() must invalidate resolveAll cache so the rebind takes effect.');
    }

    #[Test]
    public function itDropsTheCacheOnBindGraphSoStaleAssignmentsCannotLeakBetweenRuns(): void
    {
        // Layer matches by `extends: App\Domain\Base`. Class is in App\Domain.
        $registry = new LayerRegistry([
            new LayerDefinition(
                'aggregates',
                new MembershipSpec(extends: ['App\\Domain\\Base']),
            ),
        ]);

        $klass = SymbolPath::forClass('App\\Domain', 'User');
        $base = SymbolPath::forClass('App\\Domain', 'Base');
        $other = SymbolPath::forClass('App\\Domain', 'Other');

        // Run 1: User extends Base → layer = aggregates.
        $registry->bindGraph(self::graphWith([[$klass, $base, DependencyType::Extends]]));
        self::assertSame('aggregates', $registry->resolveLayer($klass));

        // Run 2: User now extends Other (no longer Base). The class must NOT
        // be classified as aggregates — bindGraph must have dropped the cache.
        $registry->bindGraph(self::graphWith([[$klass, $other, DependencyType::Extends]]));
        self::assertNull(
            $registry->resolveLayer($klass),
            'bindGraph() must drop the matchCache so the next resolve sees the new graph.',
        );
    }

    #[Test]
    public function itRefusesAGraphBackedCriterionAfterTheGraphIsUnbound(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition(
                'aggregates',
                new MembershipSpec(extends: ['App\\Domain\\Base']),
            ),
        ]);

        $klass = SymbolPath::forClass('App\\Domain', 'User');
        $base = SymbolPath::forClass('App\\Domain', 'Base');

        $registry->bindGraph(self::graphWith([[$klass, $base, DependencyType::Extends]]));
        self::assertSame('aggregates', $registry->resolveLayer($klass));

        // Unbinding used to turn the same question into the answer "this class
        // extends nothing", which is indistinguishable from a real non-match
        // and is how the criterion stayed broken through template expansion.
        $registry->bindGraph(null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('without a dependency graph');

        $registry->resolveLayer($klass);
    }

    #[Test]
    public function itStillAnswersAPatternLayerWithNoGraphBound(): void
    {
        // The other half of the refusal: patterns and suffix are derived from
        // the FQN, so unbinding must not turn them into errors too.
        $registry = new LayerRegistry([
            new LayerDefinition(
                'svc',
                new MembershipSpec(patterns: ['App\\Service\\**'], suffix: ['Service']),
            ),
        ]);

        $registry->bindGraph(null);

        self::assertSame('svc', $registry->resolveLayer(SymbolPath::forClass('App\\Service', 'UserService')));
        self::assertNull($registry->resolveLayer(SymbolPath::forClass('App\\Domain', 'User')));
    }

    #[Test]
    public function itDropsCachedMatchesOnClearCacheWithoutTouchingTheFactoryBinding(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition(
                'svc',
                new MembershipSpec(patterns: ['App\\Service\\**']),
            ),
        ]);

        $symbol = SymbolPath::forClass('App\\Service', 'Foo');

        $reflection = new ReflectionProperty(LayerRegistry::class, 'matchCache');
        self::assertSame([], $reflection->getValue($registry));

        $registry->resolveLayer($symbol);
        self::assertCount(1, $reflection->getValue($registry), 'resolveLayer populates the cache.');

        $registry->clearCache();
        self::assertSame([], $reflection->getValue($registry), 'clearCache must drop every cache entry.');
    }

    #[Test]
    public function itReturnsTheInjectedContextFactoryInstance(): void
    {
        $factory = new ClassContextFactory();
        $registry = new LayerRegistry([
            new LayerDefinition('svc', new MembershipSpec(patterns: ['App\\Service'])),
        ], $factory);

        self::assertSame($factory, $registry->contextFactory());
    }

    #[Test]
    public function itThrowsOnConstructionWithDuplicateLayerNames(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Duplicate layer name "service"/');

        new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(['App\\Service'])),
            new LayerDefinition('service', new MembershipSpec(['App\\OtherService'])),
        ]);
    }

    #[Test]
    public function itReportsEmptyForAnEmptyLayerList(): void
    {
        self::assertTrue((new LayerRegistry([]))->isEmpty());
    }

    #[Test]
    public function itReportsNotEmptyWhenLayersArePresent(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('service', new MembershipSpec(['App\\Service'])),
        ]);

        self::assertFalse($registry->isEmpty());
    }

    #[Test]
    public function itPreservesDeclarationOrderInLayerNames(): void
    {
        $registry = new LayerRegistry([
            new LayerDefinition('zebra', new MembershipSpec(['App\\Zebra'])),
            new LayerDefinition('alpha', new MembershipSpec(['App\\Alpha'])),
            new LayerDefinition('beta', new MembershipSpec(['App\\Beta'])),
        ]);

        // NOT alphabetically sorted — declaration order is preserved.
        self::assertSame(['zebra', 'alpha', 'beta'], $registry->layerNames());
    }

    #[Test]
    public function itReturnsEmptyLayerNamesForAnEmptyRegistry(): void
    {
        self::assertSame([], (new LayerRegistry([]))->layerNames());
    }

    #[Test]
    public function itReturnsTheConfiguredDefinitionsListInOrder(): void
    {
        $definitions = [
            new LayerDefinition('service', new MembershipSpec(['App\\Service'])),
            new LayerDefinition('controller', new MembershipSpec(['App\\Controller'])),
        ];

        $registry = new LayerRegistry($definitions);

        self::assertSame($definitions, $registry->definitions());
    }

    /**
     * @param list<array{0: SymbolPath, 1: SymbolPath, 2: DependencyType}> $edges
     */
    private static function graphWith(array $edges): DependencyGraphInterface
    {
        $deps = [];
        foreach ($edges as [$source, $target, $type]) {
            $deps[] = Dependency::ofKind(
                DeclarationPath::of($source, RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath($target),
                $type,
                Location::none(),
            );
        }

        return new readonly class ($deps) implements DependencyGraphInterface {
            /**
             * @param list<Dependency> $deps
             */
            public function __construct(private array $deps) {}

            public function getOrdinaryClasses(): array
            {
                return $this->getAllClasses();
            }

            public function getOrdinaryNamespaces(): array
            {
                return $this->getAllNamespaces();
            }

            public function getCycleDependencies(SymbolPath $class): array
            {
                return $this->getClassDependencies($class);
            }

            public function getClassDependencies(SymbolPath $class): array
            {
                return [];
            }

            public function getClassDependents(SymbolPath $class): array
            {
                return [];
            }

            public function getClassCe(SymbolPath $class): int
            {
                return 0;
            }

            public function getClassCa(SymbolPath $class): int
            {
                return 0;
            }

            public function getNamespaceCe(SymbolPath $namespace): int
            {
                return 0;
            }

            public function getNamespaceCa(SymbolPath $namespace): int
            {
                return 0;
            }

            public function getNamespaceOwnCe(SymbolPath $namespace): int
            {
                return 0;
            }

            public function getNamespaceOwnCa(SymbolPath $namespace): int
            {
                return 0;
            }

            public function getAllClasses(): array
            {
                return [];
            }

            public function getAllNamespaces(): array
            {
                return [];
            }

            public function getAllDependencies(): array
            {
                return $this->deps;
            }

            public function getDeclarationDependencies(): array
            {
                return $this->deps;
            }

            public function getClassLikeDeclarations(): array
            {
                return [];
            }
        };
    }
}
