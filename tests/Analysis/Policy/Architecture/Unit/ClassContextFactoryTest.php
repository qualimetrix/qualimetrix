<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use Closure;
use InvalidArgumentException;
use LogicException;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\AttributeSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Ancestry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ContextCoverage;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\DeclarationRelationIndex;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\DeclarationRelations;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ImplicitStringability;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names\AnalysedDeclarations;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names\NameSpellingIndex;
use Qualimetrix\Analysis\Policy\Architecture\Layer\KnownTypes;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentBinding;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\LayerExplanation;
use Qualimetrix\Analysis\Policy\Architecture\Observation\EdgeEvidenceWalk;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

#[CoversClass(ClassContextFactory::class)]
#[CoversClass(ContextCoverage::class)]
#[CoversClass(ClassContext::class)]
#[CoversClass(DeclarationRelationIndex::class)]
#[CoversClass(DeclarationRelations::class)]
#[CoversClass(Ancestry::class)]
#[CoversClass(ImplicitStringability::class)]
#[CoversClass(KnownTypes::class)]
#[CoversClass(NameSpellingIndex::class)]
#[CoversClass(ViewBinding::class)]
final class ClassContextFactoryTest extends TestCase
{
    private const bool INTERFACE_EXTENDS = true;

    #[Test]
    public function itKeepsKnownTypesBoundToTheOriginalGraphAndInstallAfterRebinding(): void
    {
        $factory = new ClassContextFactory();
        $owner = SymbolPath::fromClassFqn('App\Owner');
        $target = SymbolPath::fromClassFqn('Lib\Target');
        $graph = self::graphWith([[$owner, $target, DependencyType::New_]]);
        $factory->bindGraph($graph, [$owner], static fn(string $name): bool => $name === 'Vendor\Installed');
        $original = KnownTypes::fromContext($factory);
        $factory->bindGraph(self::graphWith([]), []);
        $current = KnownTypes::fromContext($factory);

        $names = ['App\Owner', 'Lib\Target', 'Vendor\Installed'];
        self::assertSame(array_fill_keys($names, true), $original->among($names));
        self::assertSame('Lib\Target', $original->suggestedSpelling('lib\target'));
        self::assertSame([], $current->among($names));
        self::assertFalse($current->installConsulted());
        self::assertNull($current->suggestedSpelling('lib\target'));
    }

    #[Test]
    public function itDeclinesAnUnobservedMetricClassDuringPrivateBinding(): void
    {
        $factory = new ClassContextFactory(new AssignmentWork(1000, 100000));
        $factory->bindGraph(self::graphWith([]), []);
        $this->expectException(AssignmentLimit::class);
        $factory->completeObserved([SymbolPath::fromClassFqn('App\Missing')]);
    }

    #[Test]
    public function itDeclinesIncompleteContextCoverageOnlyDuringPrivateBinding(): void
    {
        $index = new NameSpellingIndex(self::graphWith([]), [SymbolPath::fromClassFqn('App\A')]);
        $coverage = new ContextCoverage($index, []);
        try {
            $coverage->requireComplete();
            self::fail('An incomplete binding without a budget must report a logic error.');
        } catch (LogicException $error) {
            self::assertSame('Assignment contexts do not cover exactly the observed names.', $error->getMessage());
        }
        $this->expectException(AssignmentLimit::class);
        $limited = new NameSpellingIndex(self::graphWith([]), [SymbolPath::fromClassFqn('App\A')], new AssignmentWork(1000, 100000));
        (new ContextCoverage($limited, []))->requireComplete();
    }

    #[Test]
    public function itComparesIsolatesByKeyWhenTheMetricSpellingWinnerMovesToTheEnd(): void
    {
        $lower = SymbolPath::fromClassFqn('App\alpha');
        $a = SymbolPath::fromClassFqn('App\Alpha');
        $b = SymbolPath::fromClassFqn('App\Beta');
        $metrics = new InMemoryMetricRepository();
        $declarations = [];
        foreach ([$lower, $b, $a] as $symbol) {
            $declarations[] = self::declaration($symbol, ClassType::Class_);
            $metrics->add($symbol, new MetricBag(), null, null);
        }
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build([], $declarations)->graph;
        $reference = new ClassContextFactory();
        $reference->bindGraph($graph, [$a, $b]);
        $reference->completeObserved([]);
        $accepted = new ClassContextFactory();
        $accepted->bindGraph($graph, [$a, $b]);
        $names = [];
        foreach ($metrics->allLogicalClasses() as $info) {
            $names[] = $accepted->build($info->symbolPath)->fqn;
        }
        self::assertSame(['App\Beta', 'App\Alpha'], $names);
        self::assertTrue($reference->coversResolved($accepted));
        $accepted->build($lower);
        self::assertFalse($reference->coversResolved($accepted));
        $this->expectException(LogicException::class);
        $accepted->completeObserved([]);
    }

    #[Test]
    public function itRequiresExactGraphAndNameCoverageEvenForColdBindings(): void
    {
        $reference = new ClassContextFactory();
        $accepted = new ClassContextFactory();
        self::assertFalse($reference->coversResolved($accepted));
        $graph = self::graphWith([]);
        $a = SymbolPath::fromClassFqn('App\A');
        $reference->bindGraph($graph, [$a]);
        $accepted->bindGraph($graph, [$a]);
        self::assertFalse($reference->coversResolved($accepted));
        $reference->completeObserved([]);
        self::assertTrue($reference->coversResolved($accepted));
        self::assertNull($accepted->cachedObserved('App\A'));
        $accepted->bindGraph(self::graphWith([]), [$a]);
        self::assertFalse($reference->coversResolved($accepted));
        $accepted->bindGraph($graph, []);
        self::assertFalse($reference->coversResolved($accepted));
        $reference->bindGraph(null);
        $this->expectException(LogicException::class);
        $reference->completeObserved([]);
    }

    #[Test]
    public function itRejectsSubstitutedKeysUnbackedFactsAndReorderedAnswers(): void
    {
        $a = SymbolPath::fromClassFqn('App\A');
        $index = new NameSpellingIndex(self::graphWith([]), [$a]);
        $key = $a->toCanonical();
        $context = new ClassContext('App\A', 'A', interfaces: ['I', 'J']);
        $reference = new ContextCoverage($index, [$key => $context]);
        self::assertTrue($reference->covers(new ContextCoverage($index, [$key => clone $context])));
        self::assertFalse((new ContextCoverage($index, ['wrong' => $context]))->isComplete());
        self::assertFalse((new ContextCoverage($index, [$key => new ClassContext('App\A', 'A', graphBacked: false)]))->isComplete());
        self::assertFalse($reference->covers(new ContextCoverage($index, [$key => new ClassContext('App\A', 'A', interfaces: ['J', 'I'])])));
    }

    #[Test]
    public function itReplaysWithAClosedInstallAndRefusesAnOmittedParent(): void
    {
        $a = SymbolPath::fromClassFqn('App\A');
        $base = SymbolPath::fromClassFqn('Lib\Base');
        $graph = self::graphWith([[$a, $base, DependencyType::Extends]], [self::declaration($a, ClassType::Class_)]);
        $facts = [
            'Lib\Base' => self::externalFacts('Lib\Base', ClassType::Class_, 'Lib\ParentType'),
            'Lib\ParentType' => self::externalFacts('Lib\ParentType', ClassType::Class_),
        ];
        $source = new class ($facts) implements ExternalSupertypeSourceInterface {
            public int $calls = 0;

            /** @param array<string, ExternalSupertypes> $facts */
            public function __construct(public array $facts) {}

            public function isConfigured(): bool
            {
                ++$this->calls;

                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                ++$this->calls;

                return $this->facts[$fqcn] ?? throw new LogicException('Missing answer: ' . $fqcn);
            }
        };
        $binding = new ViewBinding((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'api', 'extends' => ['Lib\ParentType']]],
        ]))->views);
        [$live] = $binding->bind($graph, [$a], self::externalSource($facts));
        $live->contextFor($a);
        [$reference] = $binding->bindForAssignments($graph, [$a], $source, null, []);
        $calls = $source->calls;
        self::assertTrue($reference->contextFactory->coversResolved($live->contextFactory));
        self::assertSame($calls, $source->calls);
        unset($source->facts['Lib\ParentType']);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Missing answer: Lib\ParentType');
        $binding->bindForAssignments($graph, [$a], $source, null, []);
    }

    #[Test]
    public function itIndexesOrdinaryEndpointsWithoutRescanningDependencyOccurrences(): void
    {
        $source = SymbolPath::fromClassFqn('App\Alpha');
        $doc = SymbolPath::fromClassFqn('Docs\Only');
        $builtin = SymbolPath::fromClassFqn('countable');
        $header = self::graphWith([[$source, $builtin, DependencyType::Implements]])->getAllDependencies();
        $graph = $this->createMock(DependencyGraphInterface::class);
        $graph->expects(self::never())->method('getAllDependencies');
        $graph->expects(self::once())->method('getOrdinaryClasses')->willReturn([$source, $doc]);
        $graph->expects(self::once())->method('getDeclarationDependencies')->willReturn(array_values($header));
        $graph->expects(self::once())->method('getClassLikeDeclarations')->willReturn([]);
        $index = new NameSpellingIndex($graph, [$source]);
        self::assertSame(['App\Alpha', 'Docs\Only', 'countable'], $index->observedNames());
    }

    #[Test]
    public function itCompletesAllObservedNamesAfterExpansionWithoutWarmingTheAcceptedBinding(): void
    {
        $a = SymbolPath::fromClassFqn('App\Alpha');
        $b = SymbolPath::fromClassFqn('App\Beta');
        $doc = SymbolPath::fromClassFqn('Docs\Only');
        $builtin = SymbolPath::fromClassFqn('countable');
        $decl = [
            self::declaration(SymbolPath::fromClassFqn('App\alpha'), ClassType::Class_),
            self::declaration($b, ClassType::Class_),
            self::declaration($a, ClassType::Class_),
        ];
        $deps = self::graphWith([[$a, $doc, DependencyType::Docblock], [$a, $builtin, DependencyType::Implements]])->getAllDependencies();
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build(array_values($deps), $decl)->graph;
        $configured = (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file(['views' => [
            'modules' => ['layers' => [['name' => 'module-{module}', 'patterns' => ['Missing\{module}\**']]]],
            'roles' => ['layers' => [['name' => 'other', 'suffix' => ['Only']]]],
        ]]))->views;
        $binding = new ViewBinding($configured);
        [$live] = $binding->bind($graph, [$a, $b], null);
        $accepted = $live->contextFactory;
        self::assertNotNull($accepted->cachedObserved('App\Alpha'));
        self::assertNull($accepted->cachedObserved('Docs\Only'));
        [$classes, $views, $provisional] = $binding->bindForAssignments($graph, (static function () use ($a, $b) {
            yield $a;
            yield $b;
        })(), null, null, []);
        $reference = $classes->contextFactory;
        self::assertSame([$a, $b], $classes->classes());
        self::assertSame([], $provisional);
        self::assertSame(['module-{module}'], $views->get('modules')->emptyTemplateNames());
        foreach ($views->all() as $view) {
            self::assertSame($reference, $view->registry()->contextFactory);
        }
        self::assertSame(['App\Alpha', 'App\Beta', 'Docs\Only', 'countable'], (new NameSpellingIndex($graph, [$a, $b]))->observedNames());
        self::assertSame('Countable', $reference->cachedObserved('countable')?->fqn);
        self::assertSame('Docs\Only', $reference->cachedObserved('Docs\Only')?->fqn);
        self::assertTrue($reference->coversResolved($accepted));
        self::assertFalse($accepted->coversResolved($reference));
        self::assertNull($accepted->cachedObserved('Docs\Only'));
        self::assertNull($accepted->cachedObserved('countable'));
        $unconfigured = $this->createMock(ExternalSupertypeSourceInterface::class);
        $unconfigured->method('isConfigured')->willReturn(false);
        $unconfigured->expects(self::never())->method('supertypesOf');
        [$withoutInstall] = $binding->bindForAssignments($graph, [$a, $b], $unconfigured, null, []);
        self::assertTrue($reference->coversResolved($withoutInstall->contextFactory));
        [$none] = (new ViewBinding(new ViewSet([])))->bindForAssignments($graph, [$a, $b], null, null, []);
        self::assertNull($none->contextFactory->cachedObserved('Docs\Only'));
    }

    #[Test]
    public function itFollowsTheLiveEndpointOrderEvenWhenAnExternalParentIsUsedFirst(): void
    {
        $a = SymbolPath::fromClassFqn('App\A');
        $b = SymbolPath::fromClassFqn('App\B');
        $p = SymbolPath::fromClassFqn('Lib\P');
        $decl = [self::declaration($a, ClassType::Class_, true), self::declaration($b, ClassType::Class_, true)];
        $source = self::externalSource([
            'Lib\P' => new ExternalSupertypes(true, 'Lib\P', ClassType::Class_, null, [], ['Lib\T'], false, true, null),
            'Lib\T' => self::externalFacts('Lib\T', ClassType::Trait_),
        ]);
        $binding = new ViewBinding((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'stringable', 'extends' => ['\Stringable']]],
        ]))->views);
        $edges = [[$a, $p, DependencyType::Extends], [$b, $p, DependencyType::TypeHint]];
        foreach ([$edges, array_reverse($edges)] as $order => $pair) {
            foreach ([1, 2, 4] as $copies) {
                $deps = self::graphWith([...array_fill(0, $copies, $pair[0]), $pair[1]])->getAllDependencies();
                $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build(array_values($deps), $decl)->graph;
                $paths = (new NameSpellingIndex($graph, [$a, $b]))->assignmentPaths($graph, [], AnalysedDeclarations::of([$a, $b]));
                self::assertEquals($order === 0 ? [$a, $p, $b] : [$b, $p, $a], iterator_to_array($paths, false));
                [$live, $views] = $binding->bind($graph, [$a, $b], $source);
                (new EdgeEvidenceWalk($views, new AnalysisContext(new InMemoryMetricRepository(), $graph), []))->collect();
                [$reference] = $binding->bindForAssignments($graph, [$a, $b], $source, null, []);
                self::assertSame($order === 0 ? [] : ['stringable'], $views->get('default')->registry()->undecidedLayers($a));
                self::assertTrue($reference->contextFactory->coversResolved($live->contextFactory));
                [$early] = $binding->bind($graph, [$a, $b], $source);
                $early->contextFor($p);
                $early->contextFor($a);
                self::assertSame($order === 1, $reference->contextFactory->coversResolved($early->contextFactory));
            }
        }

        // Even a template with no witnesses resolves A before the first edge reaches P.
        $templated = new ViewBinding((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'stringable', 'extends' => ['\Stringable']],
                ['name' => 'module-{module}', 'patterns' => ['Missing\{module}\**']],
            ],
        ]))->views);
        $reversed = self::graphWith(array_reverse($edges))->getAllDependencies();
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build(array_values($reversed), $decl)->graph;
        [, $lazyViews] = $binding->bind($graph, [$a, $b], $source);
        self::assertSame([], $lazyViews->get('default')->registry()->undecidedLayers($a));
        $policy = new ArchitecturePolicy(install: $source);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'stringable', 'extends' => ['\Stringable']]],
        ])));
        $bulk = AssignmentBinding::forReference($policy->configuredViews())->reference($graph, [$a, $b], $source, null, []);
        $first = iterator_to_array($bulk->assignments(), false)[0];
        self::assertSame('App\A', $first->observedName);
        self::assertSame(['stringable'], $first->undecided);

        [$live, $views] = $templated->bind($graph, [$a, $b], $source);
        (new EdgeEvidenceWalk($views, new AnalysisContext(new InMemoryMetricRepository(), $graph), []))->collect();
        self::assertSame([], $views->get('default')->registry()->undecidedLayers($a));
        [$reference] = $templated->bindForAssignments($graph, [$a, $b], $source, null, []);
        self::assertTrue($reference->contextFactory->coversResolved($live->contextFactory));
    }

    #[Test]
    public function itCompletesMetricClassesAfterEndpointsBeforeTheRemainingNames(): void
    {
        $a = SymbolPath::fromClassFqn('App\A');
        $b = SymbolPath::fromClassFqn('App\B');
        $c = SymbolPath::fromClassFqn('App\C');
        $d = SymbolPath::fromClassFqn('App\D');
        $external = SymbolPath::fromClassFqn('Lib\External');
        $classes = [$a, $b, $c, $d];
        $graph = self::graphWith([[$c, $external, DependencyType::Docblock]]);
        $index = new NameSpellingIndex($graph, $classes);
        $analysed = AnalysedDeclarations::of($classes);
        $metrics = (static function () use ($b, $c, $a) {
            yield $b;
            yield $c;
            yield $a;
        })();
        self::assertEquals([$c, $external, $b, $a, $d], iterator_to_array($index->assignmentPaths($graph, $metrics, $analysed), false));
        self::assertSame(['App\A', 'App\B', 'App\C', 'App\D', 'Lib\External'], $index->observedNames());
        $factory = new ClassContextFactory();
        $factory->bindGraph($graph, $classes);
        $factory->completeObserved((static function () use ($factory, $b, $a) {
            self::assertNotNull($factory->cachedObserved('Lib\External'));
            self::assertNull($factory->cachedObserved('App\B'));
            yield $b;
            self::assertNotNull($factory->cachedObserved('App\B'));
            self::assertNull($factory->cachedObserved('App\A'));
            yield $a;
        })());
        self::assertNotNull($factory->cachedObserved('App\D'));
        $unknown = new ClassContextFactory();
        $unknown->bindGraph($graph);
        try {
            $unknown->completeObserved([$external]);
            self::fail('An unknown declaration set cannot attest to metric class membership.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('metric class', $error->getMessage());
        }
        foreach ([$external, SymbolPath::fromClassFqn('App\Missing'), SymbolPath::fromClassFqn('App\c'), SymbolPath::forMethod('App', 'C', 'run'), SymbolPath::forClass('', 'App\C')] as $invalid) {
            try {
                iterator_to_array($index->assignmentPaths($graph, [$b, $invalid], $analysed));
                self::fail('Invalid class paths must fail even for visited endpoints.');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('metric class', $error->getMessage());
            }
        }
    }

    #[Test]
    public function itDetectsAnswersChangedByEarlyDiagnosticReads(): void
    {
        $a = SymbolPath::fromClassFqn('App\A');
        $d = SymbolPath::fromClassFqn('Docs\Only');
        $deps = self::graphWith([[$a, $d, DependencyType::Docblock]])->getAllDependencies();
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build(array_values($deps), [self::declaration($a, ClassType::Class_)])->graph;
        $policy = (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file(['layers' => [
            ['name' => 'api', 'implements' => ['Lib\I']],
            ['name' => 'other', 'extends' => ['Lib\X']],
        ]]));
        foreach ([ClassType::Interface_, ClassType::Class_] as $type) {
            $source = self::externalSource([
                'Docs\Only' => self::externalFacts('Docs\Only', ClassType::Class_, null, ['Lib\X'], [], true),
                'Lib\X' => self::externalFacts('Lib\X', $type, null, ['Lib\I']),
                'Lib\I' => self::externalFacts('Lib\I', ClassType::Interface_),
            ]);
            [$reference] = (new ViewBinding($policy->views))->bindForAssignments($graph, [$a], $source, null, []);
            foreach (['none', 'met', 'spelling', 'warning', 'late'] as $probe) {
                $live = new ArchitecturePolicy(install: $source);
                $live->replace($policy);
                $live->prepare($graph, [$a]);
                $views = $live->getPreparedConfiguration();
                self::assertNotNull($views);
                $registry = $views->get('default')->registry();
                $accepted = $registry->contextFactory;
                match ($probe) {
                    'met' => KnownTypes::fromContext($accepted)->met('Lib\X'),
                    'spelling' => KnownTypes::fromContext($accepted)->suggestedSpelling('Lib\X'),
                    'warning' => $live->notJudgedWarning(new ProjectScopeJudgement()),
                    default => null,
                };
                (new EdgeEvidenceWalk($views, new AnalysisContext(new InMemoryMetricRepository(), $graph), []))->collect();
                if ($probe === 'late') {
                    $live->notJudgedWarning(new ProjectScopeJudgement());
                }
                $early = $probe !== 'none' && $probe !== 'late';
                self::assertSame($type === ClassType::Interface_ || $early ? 'api' : null, $registry->resolveLayer($d));
                self::assertSame($type === ClassType::Interface_ || !$early, $reference->contextFactory->coversResolved($accepted));
                if ($probe === 'warning') {
                    $scheduled = AssignmentBinding::forReference($live->configuredViews())->reference($graph, [$a], $source, new ProjectScopeJudgement(), [$a]);
                    self::assertTrue($scheduled->coversResolved($accepted));
                }
            }
        }
    }

    #[Test]
    public function itSuggestsDocumentedPrefixesWithoutChangingClassSpellingOrAncestry(): void
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse(<<<'PHP'
            <?php
            namespace App;
            /** @extends \Vendor\Upper\Base<int> */
            class A {
                /** @return \Docs\Only */
                public function item(\vendor\upper\base $base) {}
            }
            PHP);
        self::assertNotNull($ast);
        NameResolution::resolve($ast);
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $visitor = new DependencyVisitor(DocumentedTypeSyntaxFactory::create());
        $visitor->beginFile(RelativePath::fromString('test.php'), $registrar->index());
        (new NodeTraverser($registrar, $visitor))->traverse($ast);
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build($visitor->dependencies(), $visitor->classLikeDeclarations())->graph;
        $source = SymbolPath::fromClassFqn('App\A');
        $factory = new ClassContextFactory();
        $factory->bindGraph($graph, [$source]);
        self::assertSame([DependencyType::Docblock, DependencyType::Docblock, DependencyType::TypeHint], array_column($graph->getAllDependencies(), 'type'));
        self::assertSame([], $factory->build($source)->parentClasses);
        self::assertSame('vendor\upper\base', (new NameSpellingIndex($graph, [$source]))->spellingOf('Vendor\Upper\Base'));
        self::assertTrue(KnownTypes::fromContext($factory)->met('Docs\Only'));
        self::assertSame('Docs\**', KnownTypes::fromContext($factory)->suggestedPattern('docs\**'));
        self::assertSame('class(Docs\Only)', KnownTypes::fromContext($factory)->suggestedPattern('class(docs\Only)'));
        self::assertNull(KnownTypes::fromContext($factory)->suggestedPattern('class(docs)'));
        self::assertCount(1, $graph->getClassLikeDeclarations());
    }

    #[Test]
    public function itReadsDirectSelfInheritanceAsABoundedDeclarationFactWithoutCoupling(): void
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php namespace App; class A extends a implements \\JsonSerializable {}');
        self::assertNotNull($ast);
        NameResolution::resolve($ast);
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $visitor = new DependencyVisitor(DocumentedTypeSyntaxFactory::create());
        $visitor->beginFile(RelativePath::fromString('test.php'), $registrar->index());
        (new NodeTraverser($registrar, $visitor))->traverse($ast);
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build($visitor->dependencies(), $visitor->classLikeDeclarations())->graph;
        $klass = SymbolPath::fromClassFqn('App\\A');
        $factory = new ClassContextFactory();
        $factory->bindGraph($graph, [$klass]);
        $context = $factory->build($klass);
        self::assertCount(2, $graph->getDeclarationDependencies());
        self::assertSame(['App\\A'], $context->parentClasses);
        self::assertContains('JsonSerializable', $context->interfaces);
        self::assertTrue($context->graphBacked);
        self::assertSame([], $graph->getAllDependencies());
        self::assertSame(0, $graph->getClassCe($klass));
        self::assertSame(0, $graph->getClassCa($klass));
    }

    #[Test]
    public function itBuildsAMinimalContextWithoutABoundGraph(): void
    {
        $factory = new ClassContextFactory();

        $context = $factory->build(SymbolPath::forClass('App\\Service', 'UserService'));

        self::assertSame('App\\Service\\UserService', $context->fqn);
        self::assertSame('UserService', $context->shortName);
        self::assertSame([], $context->attributeFqns);
        self::assertSame([], $context->interfaces);
        self::assertSame([], $context->parentClasses);
        self::assertFalse(
            $context->graphBacked,
            'Three empty lists with no graph behind them are the absence of an answer, not one.',
        );
    }

    #[Test]
    public function itBuildsAMinimalContextForANamespacePathEvenWithABoundGraph(): void
    {
        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([]));

        $context = $factory->build(SymbolPath::forNamespace('App\\Service'));

        self::assertSame('App\\Service', $context->fqn);
        self::assertSame('Service', $context->shortName);
        self::assertSame([], $context->attributeFqns);
        self::assertSame([], $context->interfaces);
        self::assertSame([], $context->parentClasses);
        self::assertTrue(
            $context->graphBacked,
            'A namespace has no attributes, interfaces or parents — with a graph bound that is an answer, '
            . 'and a graph-backed criterion asked about it must get a non-match rather than a refusal.',
        );
    }

    #[Test]
    public function itKeepsAClassAndTheNamespaceOfItsOwnNameApart(): void
    {
        // Both resolve to the same FQN. Whichever was asked for first used to
        // answer for the other, and observation now warms the cache before any
        // runtime lookup, so it would always be the class that lost.
        $command = SymbolPath::forClass('App\\Console', 'Command');
        $base = SymbolPath::forClass('App\\Console', 'Base');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([[$command, $base, DependencyType::Extends]]));

        $namespaceContext = $factory->build(SymbolPath::forNamespace('App\\Console\\Command'));
        self::assertSame([], $namespaceContext->parentClasses);

        $classContext = $factory->build($command);
        self::assertSame(['App\\Console\\Base'], $classContext->parentClasses);
    }

    #[Test]
    public function itCollectsDirectAttributesInterfacesAndParentFromTheGraph(): void
    {
        $userService = SymbolPath::forClass('App\\Service', 'UserService');
        $abstractService = SymbolPath::forClass('App\\Service', 'AbstractService');
        $entityAttr = SymbolPath::forClass('App\\Attr', 'Entity');
        $serviceInterface = SymbolPath::forClass('App\\Contracts', 'Service');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([
            [$userService, $abstractService, DependencyType::Extends],
            [$userService, $serviceInterface, DependencyType::Implements],
            [$userService, $entityAttr, DependencyType::Attribute],
        ]));

        $context = $factory->build($userService);

        self::assertSame(['App\\Attr\\Entity'], $context->attributeFqns);
        self::assertSame(['App\\Contracts\\Service'], $context->interfaces);
        self::assertSame(['App\\Service\\AbstractService'], $context->parentClasses);
    }

    #[Test]
    public function itWalksTheTransitiveParentChain(): void
    {
        $derived = SymbolPath::forClass('App\\Domain', 'User');
        $base = SymbolPath::forClass('App\\Domain', 'AbstractUser');
        $root = SymbolPath::forClass('App\\Domain', 'AggregateRoot');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([
            [$derived, $base, DependencyType::Extends],
            [$base, $root, DependencyType::Extends],
        ]));

        $context = $factory->build($derived);

        self::assertSame(
            ['App\\Domain\\AbstractUser', 'App\\Domain\\AggregateRoot'],
            $context->parentClasses,
        );
    }

    #[Test]
    public function itIncludesInterfacesInheritedFromAParentClass(): void
    {
        $derived = SymbolPath::forClass('App\\Domain', 'User');
        $base = SymbolPath::forClass('App\\Domain', 'AbstractUser');
        $iface = SymbolPath::forClass('App\\Contracts', 'AggregateRoot');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([
            [$derived, $base, DependencyType::Extends],
            [$base, $iface, DependencyType::Implements],
        ]));

        $context = $factory->build($derived);

        self::assertSame(['App\\Contracts\\AggregateRoot'], $context->interfaces);
    }

    #[Test]
    public function itWalksTransitiveInterfaceExtension(): void
    {
        // Test scenario from plan: class implements Sub; Sub extends Base.
        $klass = SymbolPath::forClass('App\\Repo', 'UserRepository');
        $sub = SymbolPath::forClass('App\\Repo', 'UserRepositoryInterface');
        $base = SymbolPath::forClass('Doctrine\\Persistence', 'ObjectRepository');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([
            [$klass, $sub, DependencyType::Implements],
            [$sub, $base, DependencyType::Extends],
        ]));

        $context = $factory->build($klass);

        self::assertContains('App\\Repo\\UserRepositoryInterface', $context->interfaces);
        self::assertContains('Doctrine\\Persistence\\ObjectRepository', $context->interfaces);
    }

    #[Test]
    public function itCountsTheInterfacesAnInterfaceExtendsAmongItsInterfaces(): void
    {
        // `getInterfaceNames()` semantics, which PHP's own interfaces already
        // get from the builtin table: `\OuterIterator` answers "yes" to
        // `implements: ['\Iterator']`, so an analysed interface extending
        // `\IteratorAggregate` must too, and not only for what is above it.
        $bag = SymbolPath::forClass('App\\Library', 'Bag');
        $child = SymbolPath::forClass('App\\Library', 'SortedBag');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([
            [$bag, SymbolPath::fromClassFqn('IteratorAggregate'), DependencyType::Extends, self::INTERFACE_EXTENDS],
            [$child, $bag, DependencyType::Extends, self::INTERFACE_EXTENDS],
        ]), [$bag, $child]);

        self::assertSame(['IteratorAggregate', 'Traversable'], $factory->build($bag)->interfaces);
        self::assertSame(['App\\Library\\Bag', 'IteratorAggregate', 'Traversable'], $factory->build($child)->interfaces);
    }

    #[Test]
    public function itCountsEveryInterfaceUpAChainTheProjectWrites(): void
    {
        $leaf = SymbolPath::forClass('App\\Library', 'Leaf');
        $mid = SymbolPath::forClass('App\\Library', 'Mid');
        $root = SymbolPath::forClass('App\\Library', 'Root');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([
            [$leaf, $mid, DependencyType::Extends, self::INTERFACE_EXTENDS],
            [$mid, $root, DependencyType::Extends, self::INTERFACE_EXTENDS],
        ]), [$leaf, $mid, $root]);

        $context = $factory->build($leaf);

        self::assertSame(['App\\Library\\Mid', 'App\\Library\\Root'], $context->interfaces);
        self::assertSame(['App\\Library\\Mid', 'App\\Library\\Root'], $context->parentClasses);
        self::assertTrue($context->interfacesKnown());
        // An interface extending nothing has nothing to add.
        self::assertSame([], $factory->build($root)->interfaces);
    }

    #[Test]
    public function itKeepsTheParentsOfAClassOutOfItsInterfaces(): void
    {
        // The neighbour the interface seeding must not swallow: a parent class
        // is not an interface its subclass implements, so `implements:
        // [SomeClass]` stays off the subclasses — a PHP parent class included.
        $sub = SymbolPath::forClass('App\\Domain', 'Sub');
        $base = SymbolPath::forClass('App\\Domain', 'Base');
        $root = SymbolPath::forClass('App\\Domain', 'Root');
        $failure = SymbolPath::forClass('App\\Domain', 'Failure');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([
            [$sub, $base, DependencyType::Extends],
            [$base, $root, DependencyType::Extends],
            [$failure, SymbolPath::fromClassFqn('RuntimeException'), DependencyType::Extends],
        ]), [$sub, $base, $root, $failure]);

        self::assertSame([], $factory->build($sub)->interfaces);
        self::assertSame(['App\\Domain\\Base', 'App\\Domain\\Root'], $factory->build($sub)->parentClasses);
        self::assertNotContains('RuntimeException', $factory->build($failure)->interfaces);
        self::assertNotContains('Exception', $factory->build($failure)->interfaces);
        self::assertContains('Throwable', $factory->build($failure)->interfaces);
    }

    #[Test]
    public function itCountsAnUnreadInterfaceAnInterfaceExtendsAndSaysWhereItStopped(): void
    {
        // The edge was recorded from the analysed side, so the direct vendor
        // parent is known; what it extends in turn is not.
        $port = SymbolPath::forClass('App\\Library', 'Port');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([
            [$port, SymbolPath::forClass('Vendor\\Contract', 'Thing'), DependencyType::Extends, self::INTERFACE_EXTENDS],
        ]), [$port]);

        $context = $factory->build($port);

        self::assertSame(['Vendor\\Contract\\Thing'], $context->interfaces);
        self::assertSame(
            ['parentChain' => ['Vendor\\Contract\\Thing'], 'interfaces' => ['Vendor\\Contract\\Thing']],
            $context->ancestryCuts,
        );
        self::assertFalse($context->interfacesKnown());
    }

    #[Test]
    public function itDeduplicatesRepeatedAttributeAndRelationEdges(): void
    {
        // Same target referenced through multiple edges (e.g. two #[Attr]
        // occurrences at different lines) collapses into a single entry.
        $klass = SymbolPath::forClass('App\\Domain', 'User');
        $attr = SymbolPath::forClass('App\\Attr', 'Audit');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([
            [$klass, $attr, DependencyType::Attribute],
            [$klass, $attr, DependencyType::Attribute],
        ]));

        self::assertSame(['App\\Attr\\Audit'], $factory->build($klass)->attributeFqns);
    }

    #[Test]
    public function itKeepsClassAndDeclaredMemberAttributesInSeparateContexts(): void
    {
        $klass = SymbolPath::forClass('App\\Domain', 'User');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([
            [$klass, SymbolPath::forClass('App\\Attr', 'Entity'), DependencyType::Attribute, false, AttributeSite::ClassHeader],
            [$klass, SymbolPath::forClass('App\\Attr', 'Route'), DependencyType::Attribute, false, AttributeSite::Method],
            [$klass, SymbolPath::forClass('App\\Attr', 'NestedRoute'), DependencyType::Attribute, false, AttributeSite::Method, true],
            [$klass, SymbolPath::forClass('App\\Attr', 'ClosureRoute'), DependencyType::Attribute, false, AttributeSite::NestedCallable],
        ]));

        $context = $factory->build($klass);

        self::assertSame(['App\\Attr\\Entity'], $context->attributeFqns);
        self::assertSame(['App\\Attr\\Route'], $context->memberAttributeFqns);
    }

    #[Test]
    public function itExcludesAnonymousMemberAttributesExtractedFromSource(): void
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse(<<<'PHP'
<?php
namespace App;
class Host {
    public function factory(): object {
        return new class {
            #[NestedMark]
            public function marked(): void {}
        };
    }
    #[OwnMark]
    public function own(): void {}
}
PHP);
        self::assertNotNull($ast);
        NameResolution::resolve($ast);
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $visitor = new DependencyVisitor(DocumentedTypeSyntaxFactory::create());
        $visitor->beginFile(RelativePath::fromString('test.php'), $registrar->index());
        (new NodeTraverser($registrar, $visitor))->traverse($ast);
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build(
            $visitor->dependencies(),
            $visitor->classLikeDeclarations(),
        )->graph;
        $host = SymbolPath::fromClassFqn('App\\Host');
        $factory = new ClassContextFactory();
        $factory->bindGraph($graph, [$host]);

        self::assertSame(['App\\OwnMark'], $factory->build($host)->memberAttributeFqns);
        self::assertSame([], $factory->build($host)->attributeFqns);
        self::assertCount(2, $graph->getClassDependencies($host));
        self::assertCount(2, $graph->getDeclarationDependencies());
    }

    #[Test]
    public function itResetsCachedContextsWhenTheGraphIsRebound(): void
    {
        $klass = SymbolPath::forClass('App\\Domain', 'User');
        $parentA = SymbolPath::forClass('App\\Domain', 'BaseA');
        $parentB = SymbolPath::forClass('App\\Domain', 'BaseB');

        $factory = new ClassContextFactory();

        $factory->bindGraph(self::graphWith([[$klass, $parentA, DependencyType::Extends]]));
        self::assertSame(['App\\Domain\\BaseA'], $factory->build($klass)->parentClasses);

        $factory->bindGraph(self::graphWith([[$klass, $parentB, DependencyType::Extends]]));
        self::assertSame(['App\\Domain\\BaseB'], $factory->build($klass)->parentClasses);
    }

    #[Test]
    public function itSwitchesBackToAMinimalContextWhenTheGraphIsUnbound(): void
    {
        $klass = SymbolPath::forClass('App\\Domain', 'User');
        $parent = SymbolPath::forClass('App\\Domain', 'Base');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([[$klass, $parent, DependencyType::Extends]]));
        self::assertNotSame([], $factory->build($klass)->parentClasses);

        $factory->bindGraph(null);
        self::assertSame([], $factory->build($klass)->parentClasses);
    }

    #[Test]
    public function itMemoizesTheBuiltContextAcrossRepeatedCalls(): void
    {
        $klass = SymbolPath::forClass('App\\Domain', 'User');
        $parent = SymbolPath::forClass('App\\Domain', 'Base');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([[$klass, $parent, DependencyType::Extends]]));

        $first = $factory->build($klass);
        $second = $factory->build($klass);

        self::assertSame($first, $second, 'Repeated build() calls for the same FQN must hand back the same instance.');
    }

    #[Test]
    public function itIgnoresDependencyTypesOtherThanExtendsImplementsAndAttribute(): void
    {
        // Only Extends/Implements/Attribute should feed ClassContext. Other
        // dependency kinds (TypeHint, New_, etc.) must be ignored.
        $klass = SymbolPath::forClass('App', 'A');
        $other = SymbolPath::forClass('App', 'B');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([
            [$klass, $other, DependencyType::TypeHint],
            [$klass, $other, DependencyType::New_],
            [$klass, $other, DependencyType::StaticCall],
        ]));

        $context = $factory->build($klass);
        self::assertSame([], $context->attributeFqns);
        self::assertSame([], $context->interfaces);
        self::assertSame([], $context->parentClasses);
    }

    #[Test]
    public function itReadsOnlyCachedContextsWithTheExactObservedName(): void
    {
        $factory = new ClassContextFactory();
        $class = SymbolPath::fromClassFqn('App\Example');
        try {
            $factory->cachedObserved('App\Example');
            self::fail('An unbound factory has no observed universe.');
        } catch (LogicException $error) {
            self::assertSame(LogicException::class, $error::class);
        }
        $graph = self::graphWith([]);
        $factory->bindGraph($graph, [$class]);
        self::assertNull($factory->cachedObserved('App\Example'));
        $context = $factory->build($class);
        self::assertSame($context, $factory->cachedObserved('App\Example'));
        $factory->build(SymbolPath::fromClassFqn('App\Other'));
        foreach (['', 'app\Example', '\App\Example', 'App\Other'] as $name) {
            try {
                $factory->cachedObserved($name);
                self::fail('Only an exact observed spelling may be queried.');
            } catch (InvalidArgumentException $error) {
                self::assertSame('Expected an exact observed class name.', $error->getMessage());
            }
        }
    }

    #[Test]
    public function itDoesNotWarmAnExternalParentDuringAColdContextLookup(): void
    {
        $child = SymbolPath::fromClassFqn('App\ChildType');
        $parent = SymbolPath::fromClassFqn('Lib\ParentType');
        $graph = self::graphWith([[$child, $parent, DependencyType::Extends]], [self::declaration($child, ClassType::Class_, true)]);
        $source = self::externalSource([
            'Lib\ParentType' => new ExternalSupertypes(true, 'Lib\ParentType', ClassType::Class_, null, [], ['Lib\T'], false, true, null),
            'Lib\T' => self::externalFacts('Lib\T', ClassType::Trait_),
        ]);
        $ordinary = null;
        foreach (['ordinary', 'lookup', 'warm'] as $mode) {
            $factory = new ClassContextFactory();
            $factory->bindExternalSupertypeSource($source);
            $registry = new LayerRegistry([new LayerDefinition('test', new MembershipSpec(extends: ['Stringable']))], $factory);
            $registry->bindGraph($graph, [$child]);
            if ($mode === 'lookup') {
                try {
                    LayerExplanation::forLayer($registry, 0, 'Lib\ParentType');
                    self::fail('A lookup must not resolve the parent before the child.');
                } catch (LogicException $error) {
                    self::assertStringContainsString('already resolved', $error->getMessage());
                }
            } elseif ($mode === 'warm') {
                $factory->build($parent);
            }
            self::assertNull($registry->resolveLayer($child));
            $answer = LayerExplanation::forLayer($registry, 0, 'App\ChildType');
            if ($mode === 'ordinary') {
                $ordinary = $answer;
            } elseif ($mode === 'lookup') {
                self::assertEquals($ordinary, $answer);
            }
            self::assertSame($mode !== 'warm', $answer->context->implicitStringableKnown);
            self::assertSame($mode === 'warm', $answer->membership->undecided);
            self::assertSame($mode === 'warm' ? ['test'] : [], $registry->undecidedLayers($child));
        }
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false, false, true, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true, false, false, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false, true, false, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false, true, false, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, true, false, true, true])]
    public function itMergesStringableEvidenceAcrossBodiesInEitherOrder(bool $method, bool $alias, bool $mixed, bool $positive, bool $known): void
    {
        $name = SymbolPath::forClass('App', 'Repeated');
        $first = self::declaration($name, ClassType::Class_, $method, false);
        $second = ClassLikeDeclaration::of(
            DeclarationPath::of($name, RelativePath::fromString('other.php'), DeclarationOrdinal::fromRank(0)),
            $mixed ? ClassType::Trait_ : ClassType::Class_,
            false,
            $alias,
        );
        foreach ([[$first, $second], [$second, $first]] as $bodies) {
            $factory = new ClassContextFactory();
            $factory->bindGraph(self::graphWith([], $bodies), [$name]);
            $context = $factory->build($name);
            self::assertSame($positive, \in_array('Stringable', $context->interfaces, true));
            self::assertSame($known, $context->implicitStringableKnown);
        }
    }

    #[Test]
    public function itDerivesImplicitStringableFromDeclarationsTraitsParentsAndInterfaces(): void
    {
        $string = SymbolPath::forClass('App', 'Str');
        $abstractString = SymbolPath::forClass('App', 'AbsStr');
        $stringInterface = SymbolPath::forClass('App', 'StrIface');
        $implementsStringInterface = SymbolPath::forClass('App', 'ImplStrIface');
        $stringTrait = SymbolPath::forClass('App', 'TraitStr');
        $deepStringTrait = SymbolPath::forClass('App', 'DeepTraitStr');
        $usesStringTrait = SymbolPath::forClass('App', 'UsesTraitStr');
        $usesDeepStringTrait = SymbolPath::forClass('App', 'UsesDeepTraitStr');
        $childOfString = SymbolPath::forClass('App', 'ChildOfStr');
        $parentUsingTrait = SymbolPath::forClass('App', 'ParentUsingTrait');
        $childOfTraitString = SymbolPath::forClass('App', 'ChildOfTraitStr');

        $graph = self::graphWith([
            [$implementsStringInterface, $stringInterface, DependencyType::Implements],
            [$usesStringTrait, $stringTrait, DependencyType::TraitUse],
            [$deepStringTrait, $stringTrait, DependencyType::TraitUse],
            [$usesDeepStringTrait, $deepStringTrait, DependencyType::TraitUse],
            [$childOfString, $string, DependencyType::Extends],
            [$parentUsingTrait, $stringTrait, DependencyType::TraitUse],
            [$childOfTraitString, $parentUsingTrait, DependencyType::Extends],
        ], [
            self::declaration($string, ClassType::Class_, true),
            self::declaration($abstractString, ClassType::Class_, true),
            self::declaration($stringInterface, ClassType::Interface_, true),
            self::declaration($implementsStringInterface, ClassType::Class_),
            self::declaration($stringTrait, ClassType::Trait_, true),
            self::declaration($deepStringTrait, ClassType::Trait_),
            self::declaration($usesStringTrait, ClassType::Class_),
            self::declaration($usesDeepStringTrait, ClassType::Class_),
            self::declaration($childOfString, ClassType::Class_),
            self::declaration($parentUsingTrait, ClassType::Class_),
            self::declaration($childOfTraitString, ClassType::Class_),
        ]);

        $factory = new ClassContextFactory();
        $factory->bindGraph($graph, [
            $string,
            $abstractString,
            $stringInterface,
            $implementsStringInterface,
            $stringTrait,
            $deepStringTrait,
            $usesStringTrait,
            $usesDeepStringTrait,
            $childOfString,
            $parentUsingTrait,
            $childOfTraitString,
        ]);

        foreach ([$string, $abstractString, $implementsStringInterface, $usesStringTrait, $usesDeepStringTrait, $childOfString, $childOfTraitString] as $subject) {
            self::assertContains('Stringable', $factory->build($subject)->interfaces, $subject->toString());
        }
        self::assertContains('Stringable', $factory->build($stringInterface)->interfaces);
        self::assertContains('Stringable', $factory->build($stringInterface)->parentClasses);
        self::assertNotContains('Stringable', $factory->build($stringTrait)->interfaces);
        self::assertNotContains('Stringable', $factory->build($deepStringTrait)->interfaces);
    }

    #[Test]
    public function itKeepsOneObservedSpellingWithoutMakingWrongCaseCriteriaKnown(): void
    {
        $subject = SymbolPath::forClass('App', 'Subject');
        $target = SymbolPath::forClass('Vendor', 'Contract');
        $graph = self::graphWith(
            [[$subject, $target, DependencyType::Implements]],
            [self::declaration($subject, ClassType::Class_)],
        );
        $index = new NameSpellingIndex($graph, [$subject]);
        $factory = new ClassContextFactory();
        $factory->bindGraph($graph, [$subject]);

        self::assertSame('Vendor\\Contract', $index->spellingOf('vendor\\contract'));
        self::assertTrue(KnownTypes::fromContext($factory)->met('Vendor\\Contract'));
        self::assertFalse(KnownTypes::fromContext($factory)->met('vendor\\contract'));
    }

    #[Test]
    public function itWalksExternalParentInterfaceAndTraitChains(): void
    {
        $subject = SymbolPath::forClass('App', 'Subject');
        $base = SymbolPath::forClass('Vendor', 'Base');
        $factory = new ClassContextFactory();
        $factory->bindExternalSupertypeSource(self::externalSource([
            'Vendor\\Base' => self::externalFacts(
                'Vendor\\Base',
                ClassType::Class_,
                parent: 'Vendor\\Root',
                interfaces: ['Vendor\\Readable'],
                traits: ['Vendor\\StringTrait'],
            ),
            'Vendor\\Root' => self::externalFacts('Vendor\\Root', ClassType::Class_),
            'Vendor\\Readable' => self::externalFacts('Vendor\\Readable', ClassType::Interface_, interfaces: ['Vendor\\BaseContract']),
            'Vendor\\BaseContract' => self::externalFacts('Vendor\\BaseContract', ClassType::Interface_),
            'Vendor\\StringTrait' => self::externalFacts('Vendor\\StringTrait', ClassType::Trait_, declaresToString: true),
        ]));
        $factory->bindGraph(self::graphWith(
            [[$subject, $base, DependencyType::Extends]],
            [self::declaration($subject, ClassType::Class_)],
        ), [$subject]);
        self::assertTrue(KnownTypes::fromContext($factory)->met('Vendor\\Readable'));

        $context = $factory->build($subject);

        self::assertSame(['Vendor\\Base', 'Vendor\\Root'], $context->parentClasses);
        self::assertContains('Vendor\\Readable', $context->interfaces);
        self::assertContains('Vendor\\BaseContract', $context->interfaces);
        self::assertContains('Stringable', $context->interfaces);
        self::assertTrue($context->parentChainKnown());
        self::assertTrue($context->interfacesKnown());
    }

    #[Test]
    public function itKeepsUnreadableAndUnmappedExternalLinksAsDoubts(): void
    {
        $subject = SymbolPath::forClass('App', 'Subject');
        $factory = new ClassContextFactory();
        $factory->bindExternalSupertypeSource(self::externalSource([
            'Vendor\\Unreadable' => ExternalSupertypes::unreadable('test parse failure'),
        ]));
        $factory->bindGraph(self::graphWith([
            [$subject, SymbolPath::fromClassFqn('Vendor\\Unreadable'), DependencyType::Extends],
            [$subject, SymbolPath::fromClassFqn('Vendor\\Unmapped'), DependencyType::Implements],
        ], [self::declaration($subject, ClassType::Class_)]), [$subject]);

        $context = $factory->build($subject);

        self::assertContains('Vendor\\Unreadable', $context->ancestryCuts['parentChain']);
        self::assertContains('Vendor\\Unmapped', $context->ancestryCuts['interfaces']);
        self::assertFalse($context->parentChainKnown());
        self::assertFalse($context->interfacesKnown());
    }

    #[Test]
    public function itKeepsATraitAliasToToStringAsADoubtWithoutPositiveEvidence(): void
    {
        $subject = SymbolPath::forClass('App', 'Subject');
        $trait = SymbolPath::forClass('App', 'AliasTrait');
        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith(
            [[$subject, $trait, DependencyType::TraitUse]],
            [
                self::declaration($subject, ClassType::Class_),
                self::declaration($trait, ClassType::Trait_, aliasesTraitMethodAsToString: true),
            ],
        ), [$subject, $trait]);

        $context = $factory->build($subject);

        self::assertNotContains('Stringable', $context->interfaces);
        self::assertTrue($context->interfacesKnown(), 'A trait alias affects only implicit Stringable, not the generic interface closure.');
        self::assertFalse($context->implicitStringableKnown);

        $stringable = new \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition(
            'stringable',
            new \Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec(implements: ['Stringable']),
        );
        $unrelated = new \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition(
            'unrelated',
            new \Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec(implements: ['Vendor\\Other']),
        );
        self::assertTrue($stringable->matches($context)->undecided);
        self::assertFalse($unrelated->matches($context)->undecided);
    }

    #[Test]
    public function itDoesNotTreatACompleteBuiltinParentAsAnImplicitStringableDoubt(): void
    {
        $subject = SymbolPath::forClass('App', 'Collection');
        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith(
            [[$subject, SymbolPath::fromClassFqn('ArrayObject'), DependencyType::Extends]],
            [self::declaration($subject, ClassType::Class_)],
        ), [$subject]);

        $context = $factory->build($subject);
        $stringable = new \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition(
            'stringable',
            new \Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec(implements: ['Stringable']),
        );

        self::assertTrue($context->implicitStringableKnown);
        self::assertFalse($stringable->matches($context)->matched);
        self::assertFalse($stringable->matches($context)->undecided);
    }

    #[Test]
    public function itPlacesImplicitStringableByTheExternalDeclarationKind(): void
    {
        $factory = new ClassContextFactory();
        $factory->bindExternalSupertypeSource(self::externalSource([
            'Vendor\\StringClass' => self::externalFacts('Vendor\\StringClass', ClassType::Class_, declaresToString: true),
            'Vendor\\StringInterface' => self::externalFacts('Vendor\\StringInterface', ClassType::Interface_, declaresToString: true),
        ]));
        $factory->bindGraph(self::graphWith([]), []);

        $class = $factory->build(SymbolPath::fromClassFqn('Vendor\\StringClass'));
        $interface = $factory->build(SymbolPath::fromClassFqn('Vendor\\StringInterface'));

        self::assertSame([], $class->parentClasses);
        self::assertContains('Stringable', $class->interfaces);
        self::assertContains('Stringable', $interface->parentClasses);
        self::assertContains('Stringable', $interface->interfaces);
    }

    #[Test]
    public function itDoesNotTreatReadableExternalSupertypesAsAnAnalysedDeclarationHeader(): void
    {
        $factory = new ClassContextFactory();
        $factory->bindExternalSupertypeSource(self::externalSource([
            'Vendor\\Base' => self::externalFacts('Vendor\\Base', ClassType::Class_, parent: 'Vendor\\Root'),
            'Vendor\\Root' => self::externalFacts('Vendor\\Root', ClassType::Class_),
        ]));
        $factory->bindGraph(self::graphWith([]), []);

        $context = $factory->build(SymbolPath::fromClassFqn('Vendor\\Base'));
        $classAttribute = new \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition(
            'class-attribute',
            new \Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec(attributes: ['Vendor\\Entity']),
        );
        $memberAttribute = new \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition(
            'member-attribute',
            new \Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec(memberAttributes: ['Vendor\\Route']),
        );

        self::assertFalse($context->declarationAnalysed);
        self::assertTrue($context->parentChainKnown());
        self::assertTrue($classAttribute->matches($context)->undecided);
        self::assertTrue($memberAttribute->matches($context)->undecided);
    }

    #[Test]
    public function itCutsEachExternalInheritanceBranchAtTheDepthLimit(): void
    {
        $parentCalls = 0;
        $parentFactory = new ClassContextFactory();
        $parentFactory->bindExternalSupertypeSource(self::deepExternalSource(
            'Parent',
            ClassType::Class_,
            static function () use (&$parentCalls): void {
                ++$parentCalls;
            },
        ));
        $parentFactory->bindGraph(self::graphWith([]), []);

        $parentContext = $parentFactory->build(SymbolPath::fromClassFqn('Vendor\\Parent000'));

        self::assertCount(256, $parentContext->parentClasses);
        self::assertSame('Vendor\\Parent256', $parentContext->parentClasses[255]);
        self::assertSame(['Vendor\\Parent257'], $parentContext->ancestryCuts['parentChain']);
        self::assertFalse($parentContext->parentChainKnown());
        self::assertSame(257, $parentCalls);

        $interfaceCalls = 0;
        $interfaceFactory = new ClassContextFactory();
        $interfaceFactory->bindExternalSupertypeSource(self::deepExternalSource(
            'Interface',
            ClassType::Interface_,
            static function () use (&$interfaceCalls): void {
                ++$interfaceCalls;
            },
        ));
        $interfaceFactory->bindGraph(self::graphWith([]), []);

        $interfaceContext = $interfaceFactory->build(SymbolPath::fromClassFqn('Vendor\\Interface000'));

        self::assertCount(256, $interfaceContext->parentClasses);
        self::assertSame('Vendor\\Interface256', $interfaceContext->parentClasses[255]);
        self::assertSame(['Vendor\\Interface257'], $interfaceContext->ancestryCuts['parentChain']);
        self::assertFalse($interfaceContext->interfacesKnown());
        self::assertSame(257, $interfaceCalls);
    }

    #[Test]
    public function itDropsExternalFactsWhenANewRunIsBound(): void
    {
        $source = new class implements ExternalSupertypeSourceInterface {
            public string $parent = 'Vendor\\First';

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                return self::external($fqcn, $fqcn === 'Vendor\\Base' ? $this->parent : null);
            }

            private static function external(string $spelling, ?string $parent): ExternalSupertypes
            {
                return new ExternalSupertypes(true, $spelling, ClassType::Class_, $parent, [], [], false, false, null);
            }
        };
        $subject = SymbolPath::forClass('App', 'Subject');
        $graph = self::graphWith(
            [[$subject, SymbolPath::fromClassFqn('Vendor\\Base'), DependencyType::Extends]],
            [self::declaration($subject, ClassType::Class_)],
        );
        $factory = new ClassContextFactory();
        $factory->bindExternalSupertypeSource($source);
        $factory->bindGraph($graph, [$subject]);
        self::assertSame(['Vendor\\Base', 'Vendor\\First'], $factory->build($subject)->parentClasses);

        $source->parent = 'Vendor\\Second';
        $factory->bindExternalSupertypeSource($source);
        $factory->bindGraph($graph, [$subject]);

        self::assertSame(['Vendor\\Base', 'Vendor\\Second'], $factory->build($subject)->parentClasses);
    }

    /**
     * The optional fourth element of an edge marks an `Extends` edge an
     * interface declares.
     *
     * @param list<array{0: SymbolPath, 1: SymbolPath, 2: DependencyType, 3?: bool, 4?: AttributeSite, 5?: bool}> $edges
     * @param list<ClassLikeDeclaration> $declarations
     */
    private static function graphWith(array $edges, array $declarations = []): DependencyGraphInterface
    {
        $deps = [];
        foreach ($edges as $edge) {
            [$source, $target, $type] = $edge;
            $declaration = DeclarationPath::of($source, RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
            $deps[] = $type === DependencyType::Attribute
                ? Dependency::ofAttribute(
                    $declaration,
                    new LogicalClassPath($target),
                    Location::none(),
                    $edge[4] ?? AttributeSite::ClassHeader,
                    $edge[5] ?? false,
                )
                : Dependency::ofClassLike(
                    $declaration,
                    new LogicalClassPath($target),
                    $type,
                    Location::none(),
                    false,
                    $edge[3] ?? false,
                );
        }

        return new readonly class ($deps, $declarations) implements DependencyGraphInterface {
            /**
             * @param list<Dependency> $deps
             * @param list<ClassLikeDeclaration> $declarations
             */
            public function __construct(private array $deps, private array $declarations) {}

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
                return $this->declarations;
            }
        };
    }

    private static function declaration(
        SymbolPath $symbol,
        ClassType $type,
        bool $declaresToString = false,
        bool $aliasesTraitMethodAsToString = false,
    ): ClassLikeDeclaration {
        return ClassLikeDeclaration::of(
            DeclarationPath::of($symbol, RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0)),
            $type,
            $declaresToString,
            $aliasesTraitMethodAsToString,
        );
    }

    /** @param array<string, ExternalSupertypes> $facts */
    private static function externalSource(array $facts): ExternalSupertypeSourceInterface
    {
        return new readonly class ($facts) implements ExternalSupertypeSourceInterface {
            /** @param array<string, ExternalSupertypes> $facts */
            public function __construct(private array $facts) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                return $this->facts[$fqcn] ?? ExternalSupertypes::notPlaced();
            }
        };
    }

    /**
     * @param list<string> $interfaces
     * @param list<string> $traits
     */
    private static function externalFacts(
        string $spelling,
        ClassType $type,
        ?string $parent = null,
        array $interfaces = [],
        array $traits = [],
        bool $declaresToString = false,
    ): ExternalSupertypes {
        return new ExternalSupertypes(
            true,
            $spelling,
            $type,
            $parent,
            $interfaces,
            $traits,
            $declaresToString,
            false,
            null,
        );
    }

    private static function deepExternalSource(
        string $prefix,
        ClassType $type,
        Closure $recordRead,
    ): ExternalSupertypeSourceInterface {
        return new readonly class ($prefix, $type, $recordRead) implements ExternalSupertypeSourceInterface {
            public function __construct(
                private string $prefix,
                private ClassType $type,
                private Closure $recordRead,
            ) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                ($this->recordRead)();
                if (preg_match('/^Vendor\\\\' . $this->prefix . '(\\d{3})$/D', $fqcn, $match) !== 1) {
                    return ExternalSupertypes::notPlaced();
                }

                $index = (int) $match[1];
                $next = $index < 300 ? \sprintf('Vendor\\%s%03d', $this->prefix, $index + 1) : null;

                return new ExternalSupertypes(
                    true,
                    $fqcn,
                    $this->type,
                    $this->type === ClassType::Class_ ? $next : null,
                    $this->type === ClassType::Interface_ && $next !== null ? [$next] : [],
                    [],
                    false,
                    false,
                    null,
                );
            }
        };
    }
}
