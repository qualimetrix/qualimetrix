<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\DependencyModel\Unit;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\CanonicalGraphInput;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\AttributeSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\TypeShape;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyIdentityCanonicalizer;
use Qualimetrix\Analysis\Evidence\DependencyModel\NamespaceCouplingBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\SpellingObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use WeakReference;

#[CoversClass(DependencyGraphBuilder::class)]
#[CoversClass(CanonicalGraphInput::class)]
#[CoversClass(DependencyIdentityCanonicalizer::class)]
#[CoversClass(NamespaceCouplingBuilder::class)]
#[CoversClass(GraphInputEvidence::class)]
#[CoversClass(SpellingObservation::class)]
final class DependencyGraphBuilderTest extends TestCase
{
    #[Test]
    public function itSharesCanonicalLogicalEndpointsAcrossMixedSpellingSites(): void
    {
        $name = str_repeat('A', 12_000) . '\\C';
        $first = self::dependency($name, 'target', DependencyType::New_);
        $second = self::dependency($name, 'TARGET', DependencyType::New_);
        $projection = CanonicalGraphInput::project([$first, $second], [], [], [strtolower($name) => $name, 'target' => 'Target']);
        [$a, $b] = $projection->dependencies;
        self::assertSame($a->sourceLogical(), $b->sourceLogical());
        self::assertSame($a->targetLogical(), $b->targetLogical());
        self::assertSame('Target', $a->targetLogical()->toString());
        self::assertSame($first->source, $a->source);
        self::assertSame($second->source, $b->source);
        self::assertSame($second->location, $b->location);
    }

    #[Test]
    public function itReleasesTheWholeSpellingJournalAndNeverResumesAfterOverflow(): void
    {
        $resolver = new class implements ExternalClassSpellingInterface {
            public function declaredSpelling(string $className): ?string
            {
                return $className === 'Miss' ? null : strtoupper($className);
            }
        };
        foreach ([[1, 100], [100, 9]] as [$entries, $bytes]) {
            $journal = new SpellingObservation($resolver, $entries, $bytes);
            self::assertNull($journal->declaredSpelling('Miss'));
            self::assertSame([['Miss', null]], $journal->lookups);
            self::assertSame('HIT', $journal->declaredSpelling('Hit'));
            self::assertNull($journal->lookups);
            self::assertSame('X', $journal->declaredSpelling('x'));
            self::assertNull($journal->lookups);
        }

        $builder = self::builder($resolver);
        $facts = [self::declaration('App')];
        $edges = [
            self::dependency('App', 'Miss', DependencyType::New_),
            self::dependency('App', 'Hit', DependencyType::New_),
            self::dependency('App', 'hit', DependencyType::New_),
            self::dependency('App', 'x', DependencyType::New_),
        ];
        $ordinary = $builder->build($edges, $facts);
        foreach ([[1, 100], [100, 9]] as [$entries, $bytes]) {
            $overflow = $builder->buildObserved($edges, $facts, $entries, $bytes);
            self::assertNull($overflow->input);
            self::assertEquals($ordinary->graph, $overflow->graph);
            self::assertEquals($ordinary->mixedSpellings, $overflow->mixedSpellings);
        }
        $exact = $builder->buildObserved($edges, $facts, 3, 12);
        self::assertSame([['Miss', null], ['Hit', 'HIT'], ['x', 'X']], $exact->input?->lookups);
    }

    #[Test]
    public function itCapturesTheExactInputBeforeFoldingFilteringAndIndexing(): void
    {
        $facts = [self::declaration('App\A'), self::declaration('app\a'), self::declaration('App\Unused'), self::declaration('I', ClassType::Interface_)];
        $source = $facts[1]->declaration;
        $site = new Location($source->file, 3);
        $edge = self::dependency('App\A', 'Vendor\B', DependencyType::New_);
        $events = [
            $edge,
            self::dependency('App\A', 'vendor\b', DependencyType::New_),
            $edge,
            self::dependency('App\A', 'app\a', DependencyType::New_),
            self::dependency('App\A', 'app\a', DependencyType::Extends),
            Dependency::ofAttribute($source, self::logical('AllowDynamicProperties'), $site, AttributeSite::ClassHeader, true),
            Dependency::ofType($source, self::logical('Vendor\B'), DependencyType::PropertyType, $site, TypeShape::Dnf),
            Dependency::ofClassLike($facts[3]->declaration, self::logical('Countable'), DependencyType::Extends, $site, false, true),
            self::dependency('App\A', 'Docs\Only', DependencyType::Docblock),
        ];
        $builder = self::builder();
        $ordinary = $builder->build($events, $facts);
        $observed = $builder->buildObserved($events, (static function () use ($facts) {
            foreach ($facts as $fact) {
                yield 0 => $fact;
            }
        })());
        self::assertNull($ordinary->input);
        self::assertNotNull($observed->input);
        self::assertSame($events, $observed->input->dependencies);
        self::assertSame($facts, $observed->input->declarations);
        self::assertSame('App\A', $observed->input->canonicalByFold['app\a']);
        self::assertSame('Vendor\B', $observed->input->canonicalByFold['vendor\b']);
        self::assertEquals($ordinary->mixedSpellings, $observed->mixedSpellings);
        self::assertEquals($ordinary->graph, $observed->graph);
        self::assertSame(self::couplingViews($ordinary->graph), self::couplingViews($observed->graph));
        self::assertEquals($ordinary->graph->getDeclarationDependencies(), $observed->graph->getDeclarationDependencies());
        self::assertEquals($ordinary->graph->getOrdinaryNamespaces(), $observed->graph->getOrdinaryNamespaces());
        self::assertEquals($ordinary->graph->getOrdinaryClasses(), $observed->graph->getOrdinaryClasses());
        foreach ($ordinary->graph->getOrdinaryClasses() as $class) {
            self::assertEquals($ordinary->graph->getCycleDependencies($class), $observed->graph->getCycleDependencies($class));
        }
    }

    #[Test]
    public function itIsolatesBuildsAndDetachesTheResolverEvenAfterAnException(): void
    {
        $resolver = new class implements ExternalClassSpellingInterface {
            public int $calls = 0;

            public function declaredSpelling(string $className): string
            {
                if (++$this->calls === 2) {
                    throw new LogicException('Interrupted placement');
                }

                return $className;
            }
        };
        $weak = WeakReference::create($resolver);
        $builder = self::builder($resolver);
        $first = self::dependency('A', 'B', DependencyType::New_);
        $second = self::dependency('A', 'C', DependencyType::New_);
        try {
            $builder->buildObserved([$first, $second], [self::declaration('A')]);
            self::fail('Required graph failure was swallowed.');
        } catch (LogicException $failure) {
            self::assertSame('Interrupted placement', $failure->getMessage());
            unset($failure);
        }
        $input = $builder->buildObserved([$second], [self::declaration('A')])->input;
        self::assertSame(3, $resolver->calls);
        unset($builder, $resolver);
        self::assertNull($weak->get());
        self::assertSame([['C', 'C']], $input?->lookups);
    }

    #[Test]
    public function itRetainsEachPhysicalSourceWhenDocumentedEdgesShareOneLogicalRow(): void
    {
        $sources = $facts = $docs = [];
        foreach ([['First.php', 0, 'App\A'], ['First.php', 1, 'app\a'], ['Second.php', 0, 'app\a']] as [$path, $rank, $name]) {
            $file = RelativePath::fromString($path);
            $source = DeclarationPath::of(SymbolPath::fromClassFqn($name), $file, DeclarationOrdinal::fromRank($rank));
            $sources[] = $source;
            $facts[] = ClassLikeDeclaration::of($source, ClassType::Class_, false, false);
            $docs[] = Dependency::ofKind($source, self::logical('Vendor\B'), DependencyType::Docblock, new Location($file, 2));
        }
        $graph = self::builder()->build($docs, $facts)->graph;
        $observed = self::builder()->buildObserved($docs, $facts);
        self::assertSame($facts, $observed->input?->declarations);
        self::assertSame($docs, $observed->input->dependencies);
        self::assertEquals($graph, $observed->graph);
        $row = $graph->getCycleDependencies(SymbolPath::fromClassFqn('App\A'));
        self::assertSame($sources, array_column($row, 'source'));
        self::assertSame($sources, array_column($graph->getClassLikeDeclarations(), 'declaration'));
        self::assertSame($row, $graph->getAllDependencies());
        self::assertSame(['class:App\A'], self::canonicalPaths($graph->getAllClasses()));
    }

    #[Test]
    public function itFreezesNativePlacementBeforeTryingDocumentationOnlyNames(): void
    {
        $native = [
            self::dependency('App\A', 'vendor\miss', DependencyType::New_),
            self::dependency('App\A', 'Vendor\Found', DependencyType::New_),
            self::dependency('App\A', 'vendor\found', DependencyType::TypeHint),
        ];
        $docs = [
            self::dependency('app\a', 'Vendor\Miss', DependencyType::Docblock),
            self::dependency('App\A', 'VENDOR\FOUND', DependencyType::Docblock),
            self::dependency('App\A', 'other\thing', DependencyType::Docblock),
            self::dependency('App\A', 'Other\Thing', DependencyType::Docblock),
            self::dependency('App\A', 'Other\Thing', DependencyType::Docblock),
        ];
        foreach ([true, false] as $first) {
            $placement = new class implements ExternalClassSpellingInterface {
                /** @var list<string> */
                public array $asked = [];

                public function declaredSpelling(string $className): ?string
                {
                    $this->asked[] = $className;

                    return match ($className) {
                        'Vendor\Miss', 'VENDOR\FOUND', 'Vendor\Found' => $className,
                        'other\thing' => 'Other\THING',
                        default => null,
                    };
                }
            };
            $events = $first ? [...$docs, ...$native] : [...$native, ...$docs];
            $facts = [self::declaration('App\A')];
            $nativePlacement = clone $placement;
            $control = self::builder($nativePlacement)->build(
                array_values(array_filter($events, static fn(Dependency $edge): bool => $edge->type !== DependencyType::Docblock)),
                $facts,
            );
            $build = self::builder($placement)->build($events, $facts);
            $observedResolver = clone $placement;
            $observedResolver->asked = [];
            $observed = self::builder($observedResolver)->buildObserved($events, $facts);
            self::assertSame($placement->asked, $observedResolver->asked);
            self::assertSame([
                ['vendor\miss', null],
                ['Vendor\Found', 'Vendor\Found'],
                ['Other\Thing', null],
                ['other\thing', 'Other\THING'],
            ], $observed->input?->lookups);
            self::assertEquals($build->graph, $observed->graph);
            self::assertSame(['vendor\miss', 'Vendor\Found'], $nativePlacement->asked);
            self::assertEquals($control->mixedSpellings, [$build->mixedSpellings[1]]);
            $expected = self::couplingViews($control->graph);
            $actual = self::couplingViews($build->graph);
            unset($expected['dependencies'], $actual['dependencies']);
            self::assertSame($expected, $actual);
            self::assertSame(['Other\THING', 'Vendor\Found'], array_column($build->mixedSpellings, 'canonical'));
            self::assertSame(['Vendor\Found', 'vendor\found'], $build->mixedSpellings[1]->spellings);
            $edges = \array_slice($build->graph->getAllDependencies(), $first ? 0 : 3, 5);
            self::assertSame(['vendor\miss', 'Vendor\Found', 'Other\THING', 'Other\THING', 'Other\THING'], array_map(static fn(Dependency $edge): string => $edge->targetLogical()->toString(), $edges));
            self::assertSame($docs[0]->source, $edges[0]->source);
            self::assertSame($docs[0]->location, $edges[0]->location);
            self::assertSame('App\A', $edges[0]->sourceLogical()->toString());
            self::assertEquals($build->graph, unserialize(serialize($build->graph)));
            self::assertSame(['vendor\miss', 'Vendor\Found', 'Other\Thing', 'other\thing'], $placement->asked);
        }
    }

    #[Test]
    public function itSeparatesOrdinaryOrderAndCycleSitesFromEveryNativeView(): void
    {
        $source = 'App\Leaf\A';
        $declarations = [self::declaration('Solo\Isolate'), self::declaration($source)];
        $doc = self::dependency($source, 'App\Leaf\Deep\Child\B', DependencyType::Docblock);
        $early = self::dependency($source, 'Vendor\Later', DependencyType::Docblock);
        $global = self::dependency($source, 'GlobalTarget', DependencyType::New_);
        $later = self::dependency($source, 'Vendor\Later', DependencyType::TypeHint);
        $parent = self::dependency($source, 'Exception', DependencyType::Extends);
        $other = self::dependency('App\Sibling\C', $source, DependencyType::New_);
        $native = self::builder()->build([$global, $later, $parent, $other], $declarations)->graph;
        $events = [$early, $global, $doc, $later, $parent, $doc, $other];
        $graph = self::builder()->build([
            ...$events,
            self::dependency($source, 'app\leaf\a', DependencyType::Docblock),
            self::dependency($source, 'Exception', DependencyType::Docblock),
        ], $declarations)->graph;

        $expected = self::couplingViews($native);
        $expected['dependencies'] = self::dependencyFields($events);
        self::assertSame($expected, self::couplingViews($graph));
        self::assertSame($declarations, $graph->getClassLikeDeclarations());
        self::assertSame([$parent], $graph->getDeclarationDependencies());
        self::assertSame($events, $graph->getAllDependencies());
        self::assertSame(['class:Solo\Isolate', 'class:App\Leaf\A', 'class:Vendor\Later', 'class:GlobalTarget', 'class:App\Leaf\Deep\Child\B', 'class:Exception', 'class:App\Sibling\C'], self::canonicalPaths($graph->getOrdinaryClasses()));
        self::assertSame(['ns:Solo', 'ns:App\Leaf', 'ns:Vendor', 'ns:', 'ns:App\Leaf\Deep\Child', 'ns:App\Sibling', 'ns:App', 'ns:App\Leaf\Deep'], self::canonicalPaths($graph->getOrdinaryNamespaces()));
        self::assertSame([$early, $global, $doc, $later, $doc], $graph->getCycleDependencies($doc->sourceLogical()));
        self::assertSame([$other], $graph->getCycleDependencies($other->sourceLogical()));
        self::assertSame([], $graph->getCycleDependencies(SymbolPath::fromClassFqn('Unknown')));
        self::assertSame([], $graph->getClassDependents($doc->targetLogical()));
        self::assertSame(0, $graph->getClassCa($doc->targetLogical()));
        self::assertSame(0, $graph->getNamespaceCa(SymbolPath::forNamespace('App\Leaf\Deep')));
        self::assertSame(2, $graph->getNamespaceCe(SymbolPath::forNamespace('App\Leaf')));
    }

    #[Test]
    public function itPreservesOnlyNamedClassSelfExtendsInTheDeclarationView(): void
    {
        foreach (['App\\A', 'app\\a'] as $target) {
            $edge = self::dependency('App\\A', $target, DependencyType::Extends);
            $graph = self::builder()->build([$edge, self::dependency('App\\A', $target, DependencyType::StaticCall)], [self::declaration('App\\A')])->graph;
            self::assertCount(1, $graph->getDeclarationDependencies());
            self::assertSame($edge->source, $graph->getDeclarationDependencies()[0]->source);
            self::assertSame($edge->location, $graph->getDeclarationDependencies()[0]->location);
            self::assertSame([], $graph->getAllDependencies());
            self::assertSame([], $graph->getClassDependencies(self::logical('App\\A')->symbolPath));
            self::assertSame(0, $graph->getClassCe(self::logical('App\\A')->symbolPath));
            self::assertSame(0, $graph->getClassCa(self::logical('App\\A')->symbolPath));
        }
    }

    #[Test]
    public function itDoesNotWidenSelfDeclarationFactsToInterfacesOrNestedAnonymousClasses(): void
    {
        $interface = self::dependency('App\\I', 'app\\i', DependencyType::Extends);
        $classEdge = self::dependency('App\\A', 'app\\a', DependencyType::Extends);
        $nested = Dependency::ofClassLike($classEdge->source, new LogicalClassPath($classEdge->targetLogical()), DependencyType::Extends, $classEdge->location, true, false);
        $facts = [self::declaration('App\\I', ClassType::Interface_), self::declaration('App\\A')];
        $graph = self::builder()->build([$interface, $nested], $facts)->graph;
        $observed = self::builder()->buildObserved([$interface, $nested], $facts);
        self::assertSame([$interface, $nested], $observed->input?->dependencies);
        self::assertEquals($graph, $observed->graph);
        self::assertSame([], $graph->getDeclarationDependencies());
        self::assertSame([], $graph->getAllDependencies());
    }

    #[Test]
    public function itKeepsTypedFactsForDegreeZeroDeclarations(): void
    {
        $declaration = self::declaration('App\\Standalone', ClassType::Trait_, false, true);
        $graph = self::builder()->build([], [$declaration])->graph;

        self::assertSame([$declaration], $graph->getClassLikeDeclarations());
        self::assertSame(['class:App\\Standalone'], self::canonicalPaths($graph->getAllClasses()));
    }

    #[Test]
    public function itKeepsDegreeZeroDeclarationsAndUndeclaredExternalTargets(): void
    {
        $standalone = self::logical('App\Feature\Standalone');
        $service = self::logical('App\Service\Worker');
        $outgoing = self::dependency('App\Service\Worker', 'Vendor\Contracts\Api', DependencyType::Implements);
        $incoming = self::dependency('Vendor\Producer', 'App\Service\Worker', DependencyType::TypeHint);
        $graph = self::builder()->build(
            [$outgoing, $incoming],
            [self::declaration('App\Feature\Standalone'), self::declaration('App\Service\Worker')],
        )->graph;

        self::assertSame(
            [
                'class:App\Feature\Standalone',
                'class:App\Service\Worker',
                'class:Vendor\Contracts\Api',
                'class:Vendor\Producer',
            ],
            self::canonicalPaths($graph->getAllClasses()),
        );
        self::assertSame(
            [
                'ns:App\Feature',
                'ns:App\Service',
                'ns:Vendor\Contracts',
                'ns:Vendor',
                'ns:App',
            ],
            self::canonicalPaths($graph->getAllNamespaces()),
        );
        self::assertSame(
            [
                ['class:App\Service\Worker', 'class:Vendor\Contracts\Api', DependencyType::Implements, 'src/Fixture.php:1'],
                ['class:Vendor\Producer', 'class:App\Service\Worker', DependencyType::TypeHint, 'src/Fixture.php:1'],
            ],
            self::dependencyFields($graph->getAllDependencies()),
        );
        self::assertSame([$outgoing], $graph->getClassDependencies($service->symbolPath));
        self::assertSame([$incoming], $graph->getClassDependents($service->symbolPath));
        self::assertSame([], $graph->getClassDependencies($standalone->symbolPath));
        self::assertSame([], $graph->getClassDependents($standalone->symbolPath));
        self::assertSame(0, $graph->getClassCe($standalone->symbolPath));
        self::assertSame(0, $graph->getClassCa($standalone->symbolPath));
        self::assertSame(1, $graph->getClassCe($service->symbolPath));
        self::assertSame(1, $graph->getClassCa($service->symbolPath));
        self::assertSame(1, $graph->getNamespaceCe(SymbolPath::forNamespace('App')));
        self::assertSame(1, $graph->getNamespaceCa(SymbolPath::forNamespace('App')));
    }

    #[Test]
    public function itCanonicalizesPhpClassIdentityWithoutChangingExactDeclarations(): void
    {
        $lowerDeclaration = self::declaration('app\\service', ClassType::Trait_, true, true);
        $upperDeclaration = self::declaration('App\\Service');
        $lowerEdge = self::dependency('app\\service', 'vendor\\foo', DependencyType::TypeHint);
        $upperEdge = self::dependency('App\\Service', 'Vendor\\FOO', DependencyType::New_);
        $caseOnlySelfEdge = self::dependency('app\\service', 'APP\\SERVICE', DependencyType::StaticCall);

        $build = self::builder()->build(
            [$lowerEdge, $upperEdge, $caseOnlySelfEdge],
            [$lowerDeclaration, $upperDeclaration],
        );
        $graph = $build->graph;

        self::assertSame(
            [
                ['class:App\\Service', 'class:Vendor\\FOO', DependencyType::TypeHint, 'src/Fixture.php:1'],
                ['class:App\\Service', 'class:Vendor\\FOO', DependencyType::New_, 'src/Fixture.php:1'],
            ],
            self::dependencyFields($graph->getAllDependencies()),
        );
        self::assertSame('app\\service', $graph->getAllDependencies()[0]->source->logical->toString());

        $facts = $graph->getClassLikeDeclarations();
        self::assertCount(2, $facts);
        self::assertSame(['app\\service', 'App\\Service'], array_map(
            static fn(ClassLikeDeclaration $fact): string => $fact->declaration->logical->toString(),
            $facts,
        ));
        self::assertSame(['App\\Service', 'App\\Service'], array_map(
            static fn(ClassLikeDeclaration $fact): string => $fact->logical->symbolPath->toString(),
            $facts,
        ));
        self::assertSame(ClassType::Trait_, $facts[0]->type);
        self::assertTrue($facts[0]->declaresToString);
        self::assertTrue($facts[0]->aliasesTraitMethodAsToString);
        self::assertSame(['class', 'external'], array_column($build->mixedSpellings, 'kind'));
        self::assertSame(['App\\Service', 'app\\service'], $build->mixedSpellings[0]->spellings);
        self::assertSame(['Vendor\\FOO', 'vendor\\foo'], $build->mixedSpellings[1]->spellings);
    }

    #[Test]
    public function itUsesTheInstalledDeclarationSpellingForAnExternalIdentity(): void
    {
        $spelling = new class implements ExternalClassSpellingInterface {
            public function declaredSpelling(string $className): ?string
            {
                return strcasecmp($className, 'Vendor\\Foo') === 0 ? 'vendor\\Foo' : null;
            }
        };

        $build = self::builder($spelling)->build(
            [
                self::dependency('App\\First', 'Vendor\\FOO', DependencyType::TypeHint),
                self::dependency('App\\Second', 'vendor\\foo', DependencyType::New_),
            ],
            [self::declaration('App\\First'), self::declaration('App\\Second')],
        );

        self::assertSame(
            ['class:vendor\\Foo', 'class:vendor\\Foo'],
            array_map(
                static fn(Dependency $dependency): string => $dependency->targetLogical()->toCanonical(),
                $build->graph->getAllDependencies(),
            ),
        );
        self::assertSame('external', $build->mixedSpellings[0]->kind);
        self::assertSame('vendor\\Foo', $build->mixedSpellings[0]->canonical);
    }

    #[Test]
    public function itDropsSelfReferencesAfterCanonicalization(): void
    {
        $build = self::builder()->build(
            [
                self::dependency('App\\SelfRef', 'app\\selfref', DependencyType::TypeHint),
                self::dependency('App\\SelfRef', 'App\\SelfRef', DependencyType::StaticCall),
            ],
            [self::declaration('App\\SelfRef')],
        );

        self::assertSame([], $build->graph->getAllDependencies());
        self::assertSame(0, $build->graph->getClassCe(SymbolPath::fromClassFqn('App\\SelfRef')));
        self::assertSame(0, $build->graph->getClassCa(SymbolPath::fromClassFqn('App\\SelfRef')));
    }

    /**
     * An `extends` edge to a PHP class stays in the edge list, where DIT and
     * NOC read inheritance from, but counts toward no coupling: the same class
     * written as `implements` or as a type hint already counts nothing, and
     * how a class names PHP's type is not a measure of its coupling.
     */
    #[Test]
    public function itFiltersBuiltinCouplingButRetainsBuiltinInheritanceForInheritanceReadersOnly(): void
    {
        $filtered = self::dependency('App\Service', 'Exception', DependencyType::New_);
        $inheritance = self::dependency('App\Failure', 'Exception', DependencyType::Extends);
        $graph = self::builder()->build([
            $filtered,
            $inheritance,
        ], [self::declaration('App\Service'), self::declaration('App\Failure')])->graph;

        self::assertSame([$inheritance], $graph->getAllDependencies());
        self::assertSame(
            [['class:App\Failure', 'class:Exception', DependencyType::Extends, 'src/Fixture.php:1']],
            self::dependencyFields($graph->getAllDependencies()),
        );
        self::assertSame(
            ['class:App\Service', 'class:App\Failure', 'class:Exception'],
            self::canonicalPaths($graph->getAllClasses()),
        );
        self::assertSame([], $graph->getClassDependencies(SymbolPath::fromClassFqn('App\Failure')));
        self::assertSame([], $graph->getClassDependents(SymbolPath::fromClassFqn('Exception')));
        self::assertSame(0, $graph->getClassCe(SymbolPath::fromClassFqn('App\Service')));
        self::assertSame(0, $graph->getClassCe(SymbolPath::fromClassFqn('App\Failure')));
        self::assertSame(0, $graph->getClassCa(SymbolPath::fromClassFqn('Exception')));
        self::assertSame(0, $graph->getNamespaceCe(SymbolPath::forNamespace('App')));
        self::assertSame(0, $graph->getNamespaceOwnCe(SymbolPath::forNamespace('App')));
    }

    /**
     * The neighbour the exclusion must not reach: `extends` on a project or
     * vendor class is coupling like any other edge.
     */
    #[Test]
    public function itCountsAnExtendsEdgeToANonPhpClassAsCoupling(): void
    {
        $project = self::dependency('App\Domain\Child', 'App\Model\Base', DependencyType::Extends);
        $vendor = self::dependency('App\Domain\Child', 'Vendor\Base', DependencyType::Extends);
        $graph = self::builder()->build([$project, $vendor], [self::declaration('App\Domain\Child')])->graph;

        self::assertSame([$project, $vendor], $graph->getClassDependencies(SymbolPath::fromClassFqn('App\Domain\Child')));
        self::assertSame(2, $graph->getClassCe(SymbolPath::fromClassFqn('App\Domain\Child')));
        self::assertSame(1, $graph->getClassCa(SymbolPath::fromClassFqn('Vendor\Base')));
        self::assertSame(2, $graph->getNamespaceCe(SymbolPath::forNamespace('App\Domain')));
        self::assertSame(1, $graph->getNamespaceCe(SymbolPath::forNamespace('App')));
    }

    #[Test]
    public function itKeepsADeclarationEdgeToAPhpTypeForDeclarationReadersOnly(): void
    {
        $implementsPhp = self::dependency('App\Domain\Snapshot', 'JsonSerializable', DependencyType::Implements);
        $attributePhp = self::dependency('App\Domain\Tagged', 'AllowDynamicProperties', DependencyType::Attribute);
        $extendsPhp = self::dependency('App\Domain\Failure', 'Exception', DependencyType::Extends);
        $implementsUser = self::dependency('App\Domain\Snapshot', 'App\Contract\Marker', DependencyType::Implements);
        $typeHint = self::dependency('App\Domain\Snapshot', 'App\Infra\Db', DependencyType::TypeHint);
        $newPhp = self::dependency('App\Domain\Tagged', 'ArrayObject', DependencyType::New_);
        $universe = [
            self::declaration('App\Domain\Snapshot'),
            self::declaration('App\Domain\Tagged'),
            self::declaration('App\Domain\Failure'),
            self::declaration('App\Infra\Db'),
        ];

        $graph = self::builder()->build(
            [$implementsPhp, $typeHint, $attributePhp, $newPhp, $extendsPhp, $implementsUser],
            $universe,
        )->graph;

        self::assertSame([$implementsPhp, $attributePhp, $extendsPhp, $implementsUser], $graph->getDeclarationDependencies());
        self::assertSame([$typeHint, $extendsPhp, $implementsUser], $graph->getAllDependencies());
    }

    /**
     * What coupling reads must be exactly what it read before the declaration
     * view existed: the same graph built without the two PHP-typed
     * declaration edges answers every coupling query the same way.
     */
    #[Test]
    public function itLeavesEveryCouplingViewAsItWasWithoutThePhpTypedDeclarationEdges(): void
    {
        $implementsPhp = self::dependency('App\Domain\Snapshot', 'JsonSerializable', DependencyType::Implements);
        $attributePhp = self::dependency('App\Domain\Tagged', 'AllowDynamicProperties', DependencyType::Attribute);
        $rest = [
            self::dependency('App\Domain\Snapshot', 'App\Infra\Db', DependencyType::TypeHint),
            self::dependency('App\Domain\Tagged', 'App\Infra\Db', DependencyType::New_),
            self::dependency('App\Domain\Failure', 'Exception', DependencyType::Extends),
            self::dependency('App\Infra\Db', 'App\Domain\Tagged', DependencyType::StaticCall),
        ];
        $universe = [
            self::declaration('App\Domain\Snapshot'),
            self::declaration('App\Domain\Tagged'),
            self::declaration('App\Domain\Failure'),
            self::declaration('App\Infra\Db'),
        ];

        $with = self::builder()->build([$implementsPhp, ...$rest, $attributePhp], $universe)->graph;
        $without = self::builder()->build($rest, $universe)->graph;

        self::assertSame(self::couplingViews($without), self::couplingViews($with));
        self::assertSame(1, $with->getClassCe(SymbolPath::fromClassFqn('App\Domain\Snapshot')));
        self::assertSame(1, $with->getClassCe(SymbolPath::fromClassFqn('App\Domain\Tagged')));
        self::assertSame(0, $with->getClassCa(SymbolPath::fromClassFqn('JsonSerializable')));
        self::assertSame(1, $with->getClassCa(SymbolPath::fromClassFqn('App\Domain\Tagged')));
    }

    #[Test]
    public function itDeduplicatesClassAndNamespaceCouplingEndpoints(): void
    {
        $dependency = self::dependency('App\Service', 'Vendor\Contract', DependencyType::TypeHint);
        $graph = self::builder()->build([$dependency, $dependency], [])->graph;

        self::assertSame([$dependency, $dependency], $graph->getAllDependencies());
        self::assertSame([$dependency, $dependency], $graph->getClassDependencies(SymbolPath::fromClassFqn('App\Service')));
        self::assertSame([$dependency, $dependency], $graph->getClassDependents(SymbolPath::fromClassFqn('Vendor\Contract')));
        self::assertSame(
            ['class:App\Service', 'class:Vendor\Contract'],
            self::canonicalPaths($graph->getAllClasses()),
        );
        self::assertSame(
            ['ns:App', 'ns:Vendor'],
            self::canonicalPaths($graph->getAllNamespaces()),
        );
        self::assertSame(1, $graph->getClassCe(SymbolPath::fromClassFqn('App\Service')));
        self::assertSame(1, $graph->getClassCa(SymbolPath::fromClassFqn('Vendor\Contract')));
        self::assertSame(1, $graph->getNamespaceCe(SymbolPath::forNamespace('App')));
        self::assertSame(1, $graph->getNamespaceCa(SymbolPath::forNamespace('Vendor')));
    }

    #[Test]
    public function itCountsSharedGlobalEndpointsOnceAcrossParentAndChildDeclarations(): void
    {
        $edges = [
            self::dependency('App\Root', 'GlobalTarget', DependencyType::New_),
            self::dependency('GlobalSource', 'App\Root', DependencyType::New_),
            self::dependency('App\Child\A', 'GlobalTarget', DependencyType::New_),
            self::dependency('GlobalSource', 'App\Child\A', DependencyType::New_),
            self::dependency('App\Child\A', 'App\Root', DependencyType::New_),
            self::dependency('App\Child\A', 'External\X', DependencyType::New_),
            self::dependency('App\Child\B', 'External\X', DependencyType::New_),
            self::dependency('App\Child\B', 'External\Y', DependencyType::New_),
        ];
        $graph = self::builder()->build($edges, [])->graph;
        $parent = SymbolPath::forNamespace('App');
        $leaf = SymbolPath::forNamespace('App\Child');
        self::assertSame(1, $graph->getNamespaceOwnCe($parent));
        self::assertSame(2, $graph->getNamespaceOwnCa($parent));
        self::assertSame(3, $graph->getNamespaceCe($parent));
        self::assertSame(1, $graph->getNamespaceCa($parent));
        self::assertSame(4, $graph->getNamespaceCe($leaf));
        self::assertSame(1, $graph->getNamespaceCa($leaf));
    }

    #[Test]
    public function itTreatsSiblingEdgesAsInternalToTheirParentAndExternalEdgesAsBoundaryCrossings(): void
    {
        $sibling = self::dependency('App\One\Source', 'App\Two\Target', DependencyType::New_);
        $outgoing = self::dependency('App\One\Source', 'Vendor\Outside', DependencyType::StaticCall);
        $incoming = self::dependency('Vendor\Incoming', 'App\Two\Target', DependencyType::TypeHint);
        $graph = self::builder()->build([$sibling, $outgoing, $incoming], [])->graph;

        self::assertSame([$sibling, $outgoing], $graph->getClassDependencies(SymbolPath::fromClassFqn('App\One\Source')));
        self::assertSame([$sibling, $incoming], $graph->getClassDependents(SymbolPath::fromClassFqn('App\Two\Target')));
        self::assertSame(
            [
                'class:App\One\Source',
                'class:App\Two\Target',
                'class:Vendor\Outside',
                'class:Vendor\Incoming',
            ],
            self::canonicalPaths($graph->getAllClasses()),
        );
        self::assertSame(
            ['ns:App\One', 'ns:App\Two', 'ns:Vendor', 'ns:App'],
            self::canonicalPaths($graph->getAllNamespaces()),
        );
        self::assertSame(2, $graph->getClassCe(SymbolPath::fromClassFqn('App\One\Source')));
        self::assertSame(2, $graph->getClassCa(SymbolPath::fromClassFqn('App\Two\Target')));
        self::assertSame(1, $graph->getNamespaceCe(SymbolPath::forNamespace('App')));
        self::assertSame(1, $graph->getNamespaceCa(SymbolPath::forNamespace('App')));
        self::assertSame(1, $graph->getNamespaceCa(SymbolPath::forNamespace('Vendor')));
        self::assertSame(2, $graph->getNamespaceCe(SymbolPath::forNamespace('App\One')));
        self::assertSame(2, $graph->getNamespaceCa(SymbolPath::forNamespace('App\Two')));
    }

    /**
     * Every coupling-facing answer of the graph, over every class and
     * namespace it knows plus the PHP types it must not know.
     *
     * @return array<string, mixed>
     */
    private static function couplingViews(DependencyGraphInterface $graph): array
    {
        $views = [
            'dependencies' => self::dependencyFields($graph->getAllDependencies()),
            'classes' => self::canonicalPaths($graph->getAllClasses()),
            'namespaces' => self::canonicalPaths($graph->getAllNamespaces()),
        ];

        $classes = [...$graph->getAllClasses(), SymbolPath::fromClassFqn('JsonSerializable'), SymbolPath::fromClassFqn('AllowDynamicProperties')];
        foreach ($classes as $class) {
            $views[$class->toCanonical()] = [
                self::dependencyFields($graph->getClassDependencies($class)),
                self::dependencyFields($graph->getClassDependents($class)),
                $graph->getClassCe($class),
                $graph->getClassCa($class),
            ];
        }

        foreach ($graph->getAllNamespaces() as $namespace) {
            $views[$namespace->toCanonical()] = [
                $graph->getNamespaceCe($namespace),
                $graph->getNamespaceCa($namespace),
                $graph->getNamespaceOwnCe($namespace),
                $graph->getNamespaceOwnCa($namespace),
            ];
        }

        return $views;
    }

    private static function logical(string $class): LogicalClassPath
    {
        return new LogicalClassPath(SymbolPath::fromClassFqn($class));
    }

    private static function builder(?ExternalClassSpellingInterface $spelling = null): DependencyGraphBuilder
    {
        return new DependencyGraphBuilder($spelling ?? new UnplacedExternalClassSpelling());
    }

    private static function declaration(
        string $class,
        ClassType $type = ClassType::Class_,
        bool $declaresToString = false,
        bool $aliasesTraitMethodAsToString = false,
    ): ClassLikeDeclaration {
        $file = RelativePath::fromString('src/Fixture.php');

        return ClassLikeDeclaration::of(
            DeclarationPath::of(SymbolPath::fromClassFqn($class), $file, DeclarationOrdinal::fromRank(0)),
            $type,
            $declaresToString,
            $aliasesTraitMethodAsToString,
        );
    }

    private static function dependency(string $source, string $target, DependencyType $type): Dependency
    {
        $file = RelativePath::fromString('src/Fixture.php');

        return Dependency::ofKind(
            DeclarationPath::of(SymbolPath::fromClassFqn($source), $file, DeclarationOrdinal::fromRank(0)),
            self::logical($target),
            $type,
            new Location($file, 1),
        );
    }

    /**
     * @param array<SymbolPath> $classes
     *
     * @return list<string>
     */
    private static function canonicalPaths(array $classes): array
    {
        return array_values(array_map(static fn(SymbolPath $path): string => $path->toCanonical(), $classes));
    }

    /**
     * @param array<Dependency> $dependencies
     *
     * @return list<array{string, string, DependencyType, string}>
     */
    private static function dependencyFields(array $dependencies): array
    {
        return array_values(array_map(
            static fn(Dependency $dependency): array => [
                $dependency->sourceLogical()->toCanonical(),
                $dependency->targetLogical()->toCanonical(),
                $dependency->type,
                $dependency->location->toString(),
            ],
            $dependencies,
        ));
    }
}
