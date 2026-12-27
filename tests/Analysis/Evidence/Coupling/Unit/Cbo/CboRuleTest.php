<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Coupling\Unit\Cbo;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\CboOptions;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\CboRule;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\ClassCboOptions;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\NamespaceCboOptions;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\CliAliasReader;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\RuleConfiguration\RuleOptionsRegistry;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;

#[CoversClass(CboRule::class)]
#[CoversClass(CboOptions::class)]
#[CoversClass(ClassCboOptions::class)]
#[CoversClass(NamespaceCboOptions::class)]
final class CboRuleTest extends TestCase
{
    #[Test]
    public function itRecordsOwnClassesBelowAndAtThePopulationBoundary(): void
    {
        $repository = self::createStub(MetricRepositoryInterface::class);
        $paths = [SymbolPath::forNamespace('App\\Below'), SymbolPath::forNamespace('App\\At')];
        $repository->method('all')->willReturn(array_map(static fn($path) => self::subjectInfo($path, null, null), $paths));
        $repository->method('get')->willReturnCallback(static fn(SymbolPath $path): MetricBag => MetricBag::fromArray([
            'size.class-count' => $path->namespace === 'App\\Below' ? 1 : 2,
            'coupling.cbo-own' => 0, 'coupling.ca-own' => 0, 'coupling.ce-own' => 0,
        ]));
        $session = new \Qualimetrix\Analysis\Finding\Population\PopulationSession(static fn(): bool => true);
        $rule = new CboRule(new CboOptions(namespace: new NamespaceCboOptions(enabled: true, minClassCount: 2)));
        self::assertSame([], $rule->analyzeLevel(SymbolLevel::Namespace_, (new AnalysisContext($repository))->withPopulationTrace($session)));
        $population = $session->freeze();
        self::assertSame(1, $population->judgedCount());
        self::assertSame(1, $population->unjudgedCount());
        self::assertSame('own-classes', $population->abstentions()[0]->gate);
        self::assertSame('namespace', $population->abstentions()[0]->unit);
        self::assertSame(1, $population->abstentions()[0]->count);
    }

    #[Test]
    public function itAccountsMeasuredZeroAndMissingSelectedPublicationBeforeSeverity(): void
    {
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')->willReturn([
            self::subjectInfo(SymbolPath::forClass('Population', 'Healthy'), RelativePath::fromString('src/Healthy.php'), 1),
            self::subjectInfo(SymbolPath::forClass('Population', 'Missing'), RelativePath::fromString('src/Missing.php'), 1),
        ]);
        $repository->method('getSubject')->willReturnCallback(static fn(\Qualimetrix\Core\Symbol\MetricSubject $subject): MetricBag => $subject->toSymbolPath()->type === 'Healthy' ? (new MetricBag())->with('coupling.cbo-app', 0)->with('coupling.ca', 0)->with('coupling.ce', 0) : (new MetricBag())->with('coupling.cbo', 90)->with('coupling.ca', 0)->with('coupling.ce', 0));
        $decisions = [];
        foreach (CboRule::channelDeclarations() as $channel => $declaration) {
            foreach ($declaration->levels as $level) {
                $decisions[] = new \Qualimetrix\Analysis\Finding\Contract\EnablementDecision(new \Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress(CboRule::NAME, new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel($channel), $level, \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole::Selectable), new \Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision(\Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch::On, \Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission::Direct));
            }
        }
        $session = new \Qualimetrix\Analysis\Finding\Population\PopulationSession((new \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication(new \Qualimetrix\Analysis\Finding\Contract\RuleEnablement($decisions, null)))->publishes(...));
        $rule = new CboRule(new CboOptions(class: new ClassCboOptions(scope: 'application')));
        self::assertSame([], $rule->analyzeLevel(\Qualimetrix\Core\Symbol\SymbolLevel::Class_, (new AnalysisContext($repository))->withPopulationTrace($session)));
        self::assertSame(1, $session->freeze()->judgedCount());
        self::assertSame(1, $session->freeze()->unjudgedCount());
        self::assertStringContainsString('Missing', $session->freeze()->abstentions()[0]->examples[0]);
        self::assertSame('declaration', $session->freeze()->abstentions()[0]->unit);
    }

    #[Test]
    public function itReturnsCorrectName(): void
    {
        $rule = new CboRule(new CboOptions());

        self::assertSame('coupling.cbo', $rule->getName());
    }

    #[Test]
    public function itReturnsCorrectDescription(): void
    {
        $rule = new CboRule(new CboOptions());

        self::assertSame(
            'Checks CBO (Coupling Between Objects) for classes by default and namespaces on request',
            $rule::getDescription(),
        );
    }

    #[Test]
    public function itReturnsCorrectOptionsClass(): void
    {
        self::assertSame(
            CboOptions::class,
            CboRule::getOptionsClass(),
        );
    }

    #[Test]
    public function itReturnsClassAndNamespaceLevels(): void
    {
        $rule = new CboRule(new CboOptions());

        self::assertSame([SymbolLevel::Class_, SymbolLevel::Namespace_], $rule->getSupportedLevels());
    }

    #[Test]
    public function itDeclaresCorrectCliAliases(): void
    {
        self::assertSame([
            'cbo-warning' => 'class.warning',
            'cbo-error' => 'class.error',
            'cbo-ns-warning' => 'namespace.warning',
            'cbo-ns-error' => 'namespace.error',
        ], CliAliasReader::read(CboRule::class));
    }

    #[Test]
    public function itThrowsForInvalidOptionsType(): void
    {
        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage('Expected');

        $invalidOptions = self::createStub(\Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface::class);
        new CboRule($invalidOptions);
    }

    // Class-level tests

    #[Test]
    public function itReturnsEmptyWhenClassLevelDisabled(): void
    {
        $rule = new CboRule(
            new CboOptions(
                class: new ClassCboOptions(enabled: false),
            ),
        );

        $repository = $this->createMock(MetricRepositoryInterface::class);
        $repository->expects(self::never())->method('all');

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyzeLevel(SymbolLevel::Class_, $context));
    }

    #[Test]
    public function itReturnsEmptyForTheUnsupportedCallableDispatchWithoutReadingMetrics(): void
    {
        $repository = $this->createMock(MetricRepositoryInterface::class);
        $repository->expects(self::never())->method('allClassDeclarations');
        $repository->expects(self::never())->method('all');

        self::assertSame([], (new CboRule(new CboOptions()))
            ->analyzeLevel(SymbolLevel::Callable, new AnalysisContext($repository)));
    }

    #[Test]
    public function itReadsCouplingPresentationMetricsThroughTheAnalysisContext(): void
    {
        $symbolPath = SymbolPath::forClass('App', 'ContextOwned');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/ContextOwned.php'), 10);
        $repository = $this->createMock(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')->willReturn([$classInfo]);
        $repository->expects(self::exactly(2))
            ->method('getSubject')
            ->with($classInfo->subject)
            ->willReturn((new MetricBag())->with('coupling.cbo', 18)->with('coupling.ca', 8)->with('coupling.ce', 10));

        $findings = (new CboRule(new CboOptions()))
            ->analyzeLevel(SymbolLevel::Class_, new AnalysisContext($repository));

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame($classInfo->subject?->toCanonical(), $findings[0]->subject->toCanonical());
    }

    #[Test]
    public function itReturnsEmptyWhenNoClasses(): void
    {
        $rule = new CboRule(new CboOptions());

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([]);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyzeLevel(SymbolLevel::Class_, $context));
    }

    #[Test]
    public function itSkipsClassesWithoutCboMetric(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = new MetricBag();

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyzeLevel(SymbolLevel::Class_, $context));
    }

    #[Test]
    public function itEmitsNoFindingWhenCboBelowThreshold(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // CBO = 10, below warning threshold (14)
        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 10)
            ->with('coupling.ca', 5)
            ->with('coupling.ce', 5);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(0, $findings);
    }

    #[Test]
    public function itGeneratesClassCboWarning(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // CBO = 18, above warning (14), below error (20)
        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 18)
            ->with('coupling.ca', 8)
            ->with('coupling.ce', 10);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame('CBO: 18 distinct classes (threshold: 14); observed for this class name: 8 incoming (Ca), 10 outgoing (Ce)', $findings[0]->message);
        self::assertSame(18.0, $findings[0]->metricValue);
        self::assertSame('coupling.cbo', $findings[0]->ruleName);
        self::assertSame('coupling.cbo', $findings[0]->code);
    }

    #[Test]
    public function itGeneratesClassCboError(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // CBO = 25, above error threshold (20)
        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 25)
            ->with('coupling.ca', 10)
            ->with('coupling.ce', 15);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
        self::assertStringContainsString('threshold: 20', $findings[0]->message);
        self::assertSame(25.0, $findings[0]->metricValue);
    }

    #[Test]
    public function itRespectsCustomClassCboThresholds(): void
    {
        $rule = new CboRule(
            new CboOptions(
                class: new ClassCboOptions(
                    warning: 10,
                    error: 15,
                ),
            ),
        );

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // CBO = 12, above custom warning (10), below custom error (15)
        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 12)
            ->with('coupling.ca', 6)
            ->with('coupling.ce', 6);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertStringContainsString('threshold: 10', $findings[0]->message);
    }

    // Direction-aware message tests

    #[Test]
    public function itKeepsTheSmallerOutgoingCountVisible(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Core', 'OutputInterface');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Core/OutputInterface.php'), 5);

        // Ca=44, Ce=1 — strongly afferent
        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 45)
            ->with('coupling.ca', 44)
            ->with('coupling.ce', 1);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertStringContainsString('44 incoming (Ca), 1 outgoing (Ce)', $findings[0]->message);
        self::assertNull($findings[0]->recommendation);
    }

    #[Test]
    public function itReportsOutgoingOnlyCoupling(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'GodService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/GodService.php'), 10);

        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 22)
            ->with('coupling.ca', 0)
            ->with('coupling.ce', 22);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertStringContainsString('0 incoming (Ca), 22 outgoing (Ce)', $findings[0]->message);
        self::assertNull($findings[0]->recommendation);
    }

    #[Test]
    public function itKeepsTheUnionDistinctFromTheSumOfOverlappingDirections(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'MixedService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/MixedService.php'), 10);

        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 14)
            ->with('coupling.ca', 10)
            ->with('coupling.ce', 10);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertSame('CBO: 14 distinct classes (threshold: 14); observed for this class name: 10 incoming (Ca), 10 outgoing (Ce)', $findings[0]->message);
        self::assertNull($findings[0]->recommendation);
    }

    // Namespace-level tests

    #[Test]
    public function itReturnsEmptyWhenNamespaceLevelDisabled(): void
    {
        $rule = new CboRule(
            new CboOptions(
                namespace: new NamespaceCboOptions(enabled: false),
            ),
        );

        $repository = $this->createMock(MetricRepositoryInterface::class);
        $repository->expects(self::never())->method('all');

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyzeLevel(SymbolLevel::Namespace_, $context));
    }

    #[Test]
    public function itGeneratesNamespaceCboWarning(): void
    {
        $rule = new CboRule(new CboOptions(namespace: new NamespaceCboOptions(enabled: true)));

        $symbolPath = SymbolPath::forNamespace('App\Service');
        $nsInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service'), null);

        // Own scope: CBO = 16. The subtree values beside it would read as an
        // error with a different direction if the rule judged them.
        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 30)
            ->with('coupling.ca', 1)
            ->with('coupling.ce', 40)
            ->with('coupling.cbo-own', 16)
            ->with('coupling.ca-own', 6)
            ->with('coupling.ce-own', 10)
            ->with('size.class-count.sum', 9)
            ->with('size.class-count', 5);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturn([$nsInfo]);
        $repository->method('get')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Namespace_, $context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        // Ca and Ce count classes, namespace CBO counts namespaces: the message
        // names the unit so the union never reads smaller than its parts.
        self::assertSame('CBO: 16 namespaces (threshold: 14); outside classes linked to own declarations: 6 incoming (Ca), 10 outgoing (Ce)', $findings[0]->message);
        self::assertSame('Subnamespaces count as separate namespaces.', $findings[0]->recommendation);
        self::assertSame('coupling.cbo', $findings[0]->code);
    }

    #[Test]
    public function itGeneratesNamespaceCboError(): void
    {
        $rule = new CboRule(new CboOptions(namespace: new NamespaceCboOptions(enabled: true)));

        $symbolPath = SymbolPath::forNamespace('App\Service');
        $nsInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service'), null);

        // CBO = 25
        $metricBag = (new MetricBag())
            ->with('coupling.cbo-own', 25)
            ->with('coupling.ca-own', 10)
            ->with('coupling.ce-own', 15)
            ->with('size.class-count', 5);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturn([$nsInfo]);
        $repository->method('get')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Namespace_, $context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
        self::assertSame(25.0, $findings[0]->metricValue);
    }

    /**
     * A namespace is judged on the coupling of its own declarations, parent or
     * not, so the verdict does not depend on which of its sub-namespaces the
     * run holds. The subtree `coupling.cbo` beside it is published, not judged.
     */
    #[Test]
    public function itJudgesEveryNamespaceOnTheCouplingOfItsOwnDeclarations(): void
    {
        $rule = new CboRule(new CboOptions(namespace: new NamespaceCboOptions(enabled: true)));

        $parent = SymbolPath::forNamespace('App\Service');
        $leaf = SymbolPath::forNamespace('App\Service\Auth');
        $bags = [
            // A parent coupled over the threshold on its own classes.
            'App\Service' => (new MetricBag())
                ->with('coupling.cbo', 8)
                ->with('coupling.cbo-own', 25)
                ->with('coupling.ca-own', 10)
                ->with('coupling.ce-own', 15)
                ->with('size.class-count', 3),
            // A leaf whose own coupling is low, whatever its subtree value says.
            'App\Service\Auth' => (new MetricBag())
                ->with('coupling.cbo', 40)
                ->with('coupling.cbo-own', 5)
                ->with('coupling.ca-own', 2)
                ->with('coupling.ce-own', 3)
                ->with('size.class-count', 3),
        ];

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')->willReturn([
            self::subjectInfo($parent, RelativePath::fromString('src/Service'), null),
            self::subjectInfo($leaf, RelativePath::fromString('src/Service/Auth'), null),
        ]);
        $repository->method('get')->willReturnCallback(
            static fn(SymbolPath $path): MetricBag => $bags[(string) $path->namespace],
        );

        $findings = $rule->analyzeLevel(SymbolLevel::Namespace_, new AnalysisContext($repository));

        self::assertCount(1, $findings);
        self::assertSame('App\Service', $findings[0]->symbolPath->namespace);
        self::assertSame(25.0, $findings[0]->metricValue);
        self::assertStringContainsString('CBO: 25 namespaces (threshold: 20); outside classes linked to own declarations: 10 incoming (Ca), 15 outgoing (Ce)', $findings[0]->message);
    }

    /**
     * A namespace declaring no type of its own publishes no own CBO: there is
     * no package to judge, and a 0 would not be a measurement.
     */
    #[Test]
    public function itDoesNotJudgeANamespaceWithoutAnOwnCbo(): void
    {
        $rule = new CboRule(new CboOptions(namespace: new NamespaceCboOptions(enabled: true, minClassCount: 0)));

        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 50)
            ->with('coupling.ca', 20)
            ->with('coupling.ce', 30)
            ->with('size.class-count.sum', 9);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')->willReturn([
            self::subjectInfo(SymbolPath::forNamespace('App'), RelativePath::fromString('src'), null),
        ]);
        $repository->method('get')->willReturn($metricBag);

        self::assertSame([], $rule->analyzeLevel(SymbolLevel::Namespace_, new AnalysisContext($repository)));
    }

    // Namespace minClassCount tests

    #[Test]
    public function itSkipsNamespaceBelowMinClassCount(): void
    {
        $rule = new CboRule(new CboOptions(namespace: new NamespaceCboOptions(enabled: true)));

        $symbolPath = SymbolPath::forNamespace('App\Service');
        $nsInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service'), null);

        // One class of its own, below the default minClassCount (3), however
        // many its sub-namespaces hold.
        $metricBag = (new MetricBag())
            ->with('coupling.cbo-own', 50)
            ->with('coupling.ca-own', 20)
            ->with('coupling.ce-own', 30)
            ->with('size.class-count.sum', 12)
            ->with('size.class-count', 1);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturn([$nsInfo]);
        $repository->method('get')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Namespace_, $context);

        self::assertCount(0, $findings);
    }

    // Legacy analyze() tests

    #[Test]
    public function itAnalyzesBothLevels(): void
    {
        $rule = new CboRule(new CboOptions(namespace: new NamespaceCboOptions(enabled: true)));

        $classPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($classPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $nsPath = SymbolPath::forNamespace('App\Service');
        $nsInfo = self::subjectInfo($nsPath, RelativePath::fromString('src/Service'), null);

        $classBag = (new MetricBag())
            ->with('coupling.cbo', 18)
            ->with('coupling.ca', 8)
            ->with('coupling.ce', 10);
        $nsBag = (new MetricBag())
            ->with('coupling.cbo-own', 16)
            ->with('coupling.ca-own', 6)
            ->with('coupling.ce-own', 10)
            ->with('size.class-count', 5);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturnCallback(fn(SymbolLevel $level) => match ($level) {
                SymbolLevel::Class_ => [$classInfo],
                SymbolLevel::Namespace_ => [$nsInfo],
                default => [],
            });
        $repository->method('allClassDeclarations')->willReturn([$classInfo]);
        $repository->method('getSubject')->willReturn($classBag);
        $repository->method('get')->willReturn($nsBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(2, $findings);
    }

    // Options tests

    #[Test]
    public function itParsesClassOptionsFromArray(): void
    {
        $options = ClassCboOptions::fromResolved(ResolvedOptionsFixture::values(ClassCboOptions::class, [
            'enabled' => false,
            'warning' => 10,
            'error' => 15,
        ]));

        self::assertFalse($options->enabled);
        self::assertSame(10, $options->warning);
        self::assertSame(15, $options->error);
    }

    #[Test]
    public function itUsesClassOptionDefaults(): void
    {
        $options = ClassCboOptions::fromResolved(ResolvedOptionsFixture::values(ClassCboOptions::class, []));

        self::assertTrue($options->enabled);
        self::assertSame(14, $options->warning);
        self::assertSame(20, $options->error);
    }

    #[Test]
    public function itParsesNamespaceOptionsFromArray(): void
    {
        $options = NamespaceCboOptions::fromResolved(ResolvedOptionsFixture::values(NamespaceCboOptions::class, [
            'enabled' => false,
            'warning' => 10,
            'error' => 16,
        ]));

        self::assertFalse($options->enabled);
        self::assertSame(10, $options->warning);
        self::assertSame(16, $options->error);
    }

    #[Test]
    public function itParsesCboOptionsFromHierarchicalArray(): void
    {
        $options = CboOptions::fromResolved(ResolvedOptionsFixture::values(CboOptions::class, [
            'class' => [
                'warning' => 10,
                'error' => 15,
            ],
            'namespace' => [
                'warning' => 12,
                'error' => 18,
            ],
        ]));

        self::assertTrue($options->isEnabled());
        self::assertTrue($options->class->isEnabled());
        self::assertSame(10, $options->class->warning);
        self::assertTrue($options->namespace->isEnabled());
        self::assertSame(12, $options->namespace->warning);
    }

    #[Test]
    public function itReturnsCorrectOptionsForLevel(): void
    {
        $options = new CboOptions();

        self::assertSame($options->class, $options->forLevel(SymbolLevel::Class_));
        self::assertSame($options->namespace, $options->forLevel(SymbolLevel::Namespace_));
    }

    #[Test]
    public function itThrowsForUnsupportedLevel(): void
    {
        $options = new CboOptions();

        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage('Level callable is not supported by CboRule');

        $options->forLevel(SymbolLevel::Callable);
    }

    #[Test]
    public function itChecksWhetherLevelIsEnabled(): void
    {
        $options = new CboOptions(
            class: new ClassCboOptions(enabled: true),
            namespace: new NamespaceCboOptions(enabled: false),
        );

        self::assertTrue($options->isLevelEnabled(SymbolLevel::Class_));
        self::assertFalse($options->isLevelEnabled(SymbolLevel::Namespace_));
    }

    #[Test]
    public function itGetsSupportedLevels(): void
    {
        $options = new CboOptions();

        self::assertSame([SymbolLevel::Class_, SymbolLevel::Namespace_], $options->getSupportedLevels());
    }

    #[Test]
    public function itParsesNamespaceMinClassCountFromArray(): void
    {
        $options = NamespaceCboOptions::fromResolved(ResolvedOptionsFixture::values(NamespaceCboOptions::class, [
            'min_class_count' => 5,
        ]));

        self::assertSame(5, $options->minClassCount);
    }

    #[Test]
    public function itDefaultsNamespaceMinClassCountToThree(): void
    {
        $options = NamespaceCboOptions::fromResolved(ResolvedOptionsFixture::values(NamespaceCboOptions::class, [
            'enabled' => true,
        ]));

        self::assertSame(3, $options->minClassCount);
    }

    #[Test]
    public function itParsesNamespaceMinClassCountCamelCaseAlias(): void
    {
        $options = NamespaceCboOptions::fromResolved(ResolvedOptionsFixture::values(NamespaceCboOptions::class, [
            'minClassCount' => 7,
        ]));

        self::assertSame(7, $options->minClassCount);
    }

    // Dependency list in recommendation tests

    #[Test]
    public function itIncludesTopDependenciesInRecommendationWhenGraphAvailable(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'GodService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/GodService.php'), 10);

        // CBO = 25, Ce = 22 — efferent dominant
        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 25)
            ->with('coupling.ca', 3)
            ->with('coupling.ce', 22);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $location = new Location(RelativePath::fromString('src/Service/GodService.php'), 10);

        // Create mock dependencies — 7 unique targets with varying occurrence counts
        $deps = [
            $this->dependency($symbolPath, SymbolPath::forClass('App\Repository', 'UserRepository'), DependencyType::TypeHint, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Repository', 'UserRepository'), DependencyType::New_, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Repository', 'UserRepository'), DependencyType::TypeHint, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Service', 'Logger'), DependencyType::TypeHint, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Service', 'Logger'), DependencyType::TypeHint, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Dto', 'UserDto'), DependencyType::New_, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Event', 'UserCreated'), DependencyType::New_, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Contract', 'EventDispatcher'), DependencyType::TypeHint, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Validator', 'EmailValidator'), DependencyType::New_, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Cache', 'CacheManager'), DependencyType::TypeHint, $location),
        ];

        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getClassDependencies')
            ->willReturn($deps);

        $context = new AnalysisContext($repository, dependencyGraph: $graph);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertNotNull($findings[0]->recommendation);
        // UserRepository has 3 occurrences, Logger has 2, rest have 1
        self::assertStringContainsString('Top dependencies: UserRepository, Logger', $findings[0]->recommendation);
        self::assertStringNotContainsString('threshold', $findings[0]->recommendation);
    }

    #[Test]
    public function itKeepsCollidingDependencyIdentitiesDistinctUsingTheirShortestNamespaceSuffix(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'GodService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/GodService.php'), 10);

        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 25)
            ->with('coupling.ca', 3)
            ->with('coupling.ce', 22);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $location = new Location(RelativePath::fromString('src/Service/GodService.php'), 10);

        $deps = [
            $this->dependency($symbolPath, SymbolPath::forClass('App\Repository', 'C'), DependencyType::TypeHint, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Repository', 'C'), DependencyType::New_, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Repository', 'C'), DependencyType::TypeHint, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Service', 'C'), DependencyType::TypeHint, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Service', 'C'), DependencyType::TypeHint, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Dto', 'UserDto'), DependencyType::New_, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Event', 'UserCreated'), DependencyType::New_, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Contract', 'EventDispatcher'), DependencyType::TypeHint, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Validator', 'EmailValidator'), DependencyType::New_, $location),
            $this->dependency($symbolPath, SymbolPath::forClass('App\Cache', 'CacheManager'), DependencyType::TypeHint, $location),
        ];

        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getClassDependencies')
            ->willReturn($deps);

        $context = new AnalysisContext($repository, dependencyGraph: $graph);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertNotNull($findings[0]->recommendation);
        self::assertStringContainsString('Top dependencies: Repository\\C, Service\\C', $findings[0]->recommendation);
        self::assertStringNotContainsString('extract', $findings[0]->recommendation);
    }

    #[Test]
    public function itLimitsRecommendationToFiveDependencies(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'HugeService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/HugeService.php'), 10);

        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 25)
            ->with('coupling.ca', 3)
            ->with('coupling.ce', 22);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $location = new Location(RelativePath::fromString('src/Service/HugeService.php'), 10);

        // Create 7 unique dependencies — only top 5 should appear
        $deps = [];
        $classes = ['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot', 'Golf'];
        foreach ($classes as $className) {
            $deps[] = $this->dependency(
                $symbolPath,
                SymbolPath::forClass('App\Deps', $className),
                DependencyType::TypeHint,
                $location,
            );
        }

        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getClassDependencies')
            ->willReturn($deps);

        $context = new AnalysisContext($repository, dependencyGraph: $graph);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        $recommendation = $findings[0]->recommendation;
        self::assertNotNull($recommendation);

        // Count the number of class names listed after "Top dependencies: "
        self::assertStringContainsString('Top dependencies:', $recommendation);
        if (preg_match('/Top dependencies: ([^.]+)\./', $recommendation, $matches) !== 1) {
            self::fail('Top dependencies pattern not found in: ' . $recommendation);
        }
        $listedDeps = explode(', ', $matches[1]);
        self::assertSame(['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo'], $listedDeps);

        // Foxtrot and Golf should NOT be in the list (they are 6th and 7th)
        self::assertStringNotContainsString('Foxtrot', $recommendation);
        self::assertStringNotContainsString('Golf', $recommendation);
    }

    #[Test]
    public function itOmitsTargetsWithoutDependencyGraph(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 25)
            ->with('coupling.ca', 10)
            ->with('coupling.ce', 15);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        // No dependency graph
        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertNull($findings[0]->recommendation);
    }

    #[Test]
    public function itReportsIncomingOnlyCouplingWithoutSuggestingOutgoingChanges(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'Isolated');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/Isolated.php'), 10);

        // CBO from afferent only
        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 25)
            ->with('coupling.ca', 25)
            ->with('coupling.ce', 0);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getClassDependencies')
            ->willReturn([]);

        $context = new AnalysisContext($repository, dependencyGraph: $graph);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertStringContainsString('25 incoming (Ca), 0 outgoing (Ce)', $findings[0]->message);
        self::assertNull($findings[0]->recommendation);
    }

    #[Test]
    public function itOmitsDependencyListFromNamespaceLevelRecommendation(): void
    {
        $rule = new CboRule(new CboOptions(namespace: new NamespaceCboOptions(enabled: true)));

        $symbolPath = SymbolPath::forNamespace('App\Service');
        $nsInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service'), null);

        $metricBag = (new MetricBag())
            ->with('coupling.cbo-own', 25)
            ->with('coupling.ca-own', 10)
            ->with('coupling.ce-own', 15)
            ->with('size.class-count', 5);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturn([$nsInfo]);
        $repository->method('get')
            ->willReturn($metricBag);

        $graph = self::createStub(DependencyGraphInterface::class);

        $context = new AnalysisContext($repository, dependencyGraph: $graph);
        $findings = $rule->analyzeLevel(SymbolLevel::Namespace_, $context);

        self::assertCount(1, $findings);
        self::assertNotNull($findings[0]->recommendation);
        self::assertStringNotContainsString('Top dependencies:', $findings[0]->recommendation);
    }

    #[Test]
    public function itHandlesGlobalClassDependencyInRecommendation(): void
    {
        $rule = new CboRule(new CboOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'MyService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/MyService.php'), 10);

        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 20)
            ->with('coupling.ca', 3)
            ->with('coupling.ce', 17);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $location = new Location(RelativePath::fromString('src/Service/MyService.php'), 10);

        // Dependency on a global class (no namespace)
        $deps = [
            $this->dependency($symbolPath, SymbolPath::forClass('', 'stdClass'), DependencyType::New_, $location),
        ];

        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getClassDependencies')
            ->willReturn($deps);

        $context = new AnalysisContext($repository, dependencyGraph: $graph);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertNotNull($findings[0]->recommendation);
        self::assertStringContainsString('Top dependencies: stdClass', $findings[0]->recommendation);
    }

    #[Test]
    #[DataProvider('cboThresholdDataProvider')]
    public function itRespectsCboThresholdBoundaries(
        int $cbo,
        int $warning,
        int $error,
        ?Severity $expectedSeverity,
    ): void {
        $rule = new CboRule(
            new CboOptions(
                class: new ClassCboOptions(
                    warning: $warning,
                    error: $error,
                ),
            ),
        );

        $symbolPath = SymbolPath::forClass('App', 'Test');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('test.php'), 1);

        $metricBag = (new MetricBag())
            ->with('coupling.cbo', $cbo)
            ->with('coupling.ca', 5)
            ->with('coupling.ce', $cbo - 5);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        if ($expectedSeverity === null) {
            self::assertCount(0, $findings);
        } else {
            self::assertCount(1, $findings);
            self::assertSame($expectedSeverity, $findings[0]->severity);
        }
    }

    /**
     * @return iterable<string, array{int, int, int, ?Severity}>
     */
    public static function cboThresholdDataProvider(): iterable
    {
        yield 'below warning threshold' => [13, 14, 20, null];
        yield 'at warning threshold' => [14, 14, 20, Severity::Warning];
        yield 'above warning, below error' => [18, 14, 20, Severity::Warning];
        yield 'at error threshold' => [20, 14, 20, Severity::Error];
        yield 'above error threshold' => [25, 14, 20, Severity::Error];
    }

    // Scope tests

    #[Test]
    #[DataProvider('frameworkCounts')]
    public function itDistinguishesMissingFrameworkEvidenceFromZero(?int $frameworkCe, string $suffix): void
    {
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')->willReturn([
            self::subjectInfo(SymbolPath::forClass('App', 'Isolated'), RelativePath::fromString('src/Isolated.php'), 1),
        ]);
        $bag = MetricBag::fromArray(['coupling.cbo-app' => 0, 'coupling.ca' => 0, 'coupling.ce' => 0]);
        $repository->method('getSubject')->willReturn($frameworkCe === null ? $bag : $bag->with('coupling.ce-framework', $frameworkCe));
        $rule = new CboRule(new CboOptions(class: new ClassCboOptions(warning: 0, scope: 'application')));
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, new AnalysisContext($repository));
        self::assertSame('CBO_APP: 0 distinct classes (threshold: 0), framework excluded; unfiltered graph for this class name: 0 incoming (Ca), 0 outgoing (Ce)' . $suffix, $findings[0]->message);
    }

    /** @return iterable<string, array{?int, string}> */
    public static function frameworkCounts(): iterable
    {
        yield 'missing' => [null, ''];
        yield 'zero' => [0, ', 0 outgoing framework targets'];
    }

    #[Test]
    public function itAppliesTopLevelApplicationScopeThroughTheFactoryWithoutRefusingTheKey(): void
    {
        $registry = new RuleOptionsRegistry();
        $factory = new ResolvedOptionsFixture($registry);
        $factory->inputs(['rules' => [
            'coupling.cbo' => [
                'scope' => 'application',
                'class' => ['warning' => 5, 'error' => 10],
            ],
        ]]);

        /** @var CboOptions $options */
        $options = $factory->create('coupling.cbo', CboOptions::class);
        $rule = new CboRule($options);

        $symbolPath = SymbolPath::forClass('App\\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);
        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 30)
            ->with('coupling.cbo-app', 7)
            ->with('coupling.ca', 5)
            ->with('coupling.ce', 25)
            ->with('coupling.ce-framework', 23);
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')->willReturn([$classInfo]);
        $repository->method('getSubject')->willReturn($metricBag);

        $findings = $rule->analyzeLevel(SymbolLevel::Class_, new AnalysisContext($repository));

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame(7.0, $findings[0]->metricValue);
        self::assertStringContainsString('CBO_APP: 7', $findings[0]->message);
    }

    #[Test]
    public function itUsesCboAppMetricForApplicationScope(): void
    {
        $rule = new CboRule(
            new CboOptions(
                class: new ClassCboOptions(
                    warning: 5,
                    error: 10,
                    scope: 'application',
                ),
            ),
        );

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // CBO = 15 (above error), CBO_APP = 3 (below warning)
        // With scope=application, should use CBO_APP → no finding
        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 15)
            ->with('coupling.cbo-app', 3)
            ->with('coupling.ca', 5)
            ->with('coupling.ce', 10);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(0, $findings);
    }

    #[Test]
    public function itGeneratesWarningFromCboAppWhenApplicationScope(): void
    {
        $rule = new CboRule(
            new CboOptions(
                class: new ClassCboOptions(
                    warning: 5,
                    error: 10,
                    scope: 'application',
                ),
            ),
        );

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // CBO = 30, CBO_APP = 7 (between warning=5 and error=10), CE_FRAMEWORK = 23
        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 30)
            ->with('coupling.cbo-app', 7)
            ->with('coupling.ca', 5)
            ->with('coupling.ce', 25)
            ->with('coupling.ce-framework', 23);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame(7.0, $findings[0]->metricValue);
        // Message should reference CBO_APP metric name
        self::assertStringContainsString('CBO_APP', $findings[0]->message);
        // Message should use CBO_APP label and show framework exclusion count
        self::assertStringContainsString('CBO_APP: 7', $findings[0]->message);
        self::assertSame('CBO_APP: 7 distinct classes (threshold: 5), framework excluded; unfiltered graph for this class name: 5 incoming (Ca), 25 outgoing (Ce), 23 outgoing framework targets', $findings[0]->message);
    }

    #[Test]
    public function itUsesCboMetricForDefaultScopeAll(): void
    {
        // Default scope is 'all', should use CBO
        $rule = new CboRule(
            new CboOptions(
                class: new ClassCboOptions(
                    warning: 5,
                    error: 10,
                ),
            ),
        );

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // CBO = 15 (above error), CBO_APP = 3 (below warning)
        // Default scope=all should use CBO → error
        $metricBag = (new MetricBag())
            ->with('coupling.cbo', 15)
            ->with('coupling.cbo-app', 3)
            ->with('coupling.ca', 5)
            ->with('coupling.ce', 10);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
        self::assertSame(15.0, $findings[0]->metricValue);
    }

    // Scope options parsing tests

    #[Test]
    public function itParsesScopeInClassCboOptions(): void
    {
        $options = ClassCboOptions::fromResolved(ResolvedOptionsFixture::values(ClassCboOptions::class, [
            'scope' => 'application',
        ]));

        self::assertSame('application', $options->scope);
    }

    #[Test]
    public function itDefaultsClassCboScopeToAll(): void
    {
        $options = ClassCboOptions::fromResolved(ResolvedOptionsFixture::values(ClassCboOptions::class, []));

        self::assertSame('all', $options->scope);
    }

    #[Test]
    public function itRefusesAnUnknownScopeInTheAuthoredDocument(): void
    {
        self::expectException(ConfigurationRefusal::class);
        self::expectExceptionMessage('"rules.fixture.scope" in configuration file "/project/qmx.yaml" must be one of all, application, got "invalid".');

        ClassCboOptions::fromResolved(ResolvedOptionsFixture::values(ClassCboOptions::class, [
            'scope' => 'invalid',
        ]));
    }

    #[Test]
    public function itPropagatesTopLevelScopeToClassOptions(): void
    {
        $options = CboOptions::fromResolved(ResolvedOptionsFixture::values(CboOptions::class, [
            'scope' => 'application',
        ]));

        self::assertSame('application', $options->class->scope);
    }

    #[Test]
    public function itRefusesTheRootScopeOverlappingTheClassScope(): void
    {
        self::expectException(\Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal::class);
        self::expectExceptionMessage('"rules.fixture" in configuration file "/project/qmx.yaml" writes both "scope" and "class.scope" in one layer; "scope" is shorthand for "class.scope" — write either the shorthand or the full keys in one layer.');
        CboOptions::fromResolved(ResolvedOptionsFixture::values(CboOptions::class, [
            'scope' => 'application',
            'class' => [
                'scope' => 'all',
            ],
        ]));
    }

    #[Test]
    public function itProjectsDuplicateLogicalClassScoresToIndependentExactDeclarations(): void
    {
        $class = SymbolPath::forClass('App\\Service', 'Twin');
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')->willReturn([
            self::subjectInfo($class, RelativePath::fromString('src/A.php'), 100),
            self::subjectInfo($class, RelativePath::fromString('src/B.php'), 200),
        ]);
        $repository->method('getSubject')->willReturn(
            (new MetricBag())->with('coupling.cbo', 18)->with('coupling.ca', 8)->with('coupling.ce', 10),
        );

        $findings = (new CboRule(new CboOptions()))
            ->analyzeLevel(SymbolLevel::Class_, new AnalysisContext($repository));

        self::assertCount(2, $findings);
        $subjects = array_map(static fn($finding): string => $finding->subject->toCanonical(), $findings);
        sort($subjects);
        self::assertSame([
            'declaration:class:App\\Service\\Twin@src/A.php',
            'declaration:class:App\\Service\\Twin@src/B.php',
        ], $subjects);
    }

    private function dependency(SymbolPath $source, SymbolPath $target, DependencyType $type, Location $location): Dependency
    {
        return Dependency::ofKind(
            DeclarationPath::of($source, $location->file ?? RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0)),
            new LogicalClassPath($target),
            $type,
            $location,
        );
    }
    private static function subjectInfo(\Qualimetrix\Core\Symbol\SymbolPath $symbolPath, ?\Qualimetrix\Core\Path\RelativePath $file, ?int $line): \Qualimetrix\Core\Symbol\SymbolInfo
    {
        $type = $symbolPath->getType();
        if (\in_array($type, [\Qualimetrix\Core\Symbol\SymbolType::File, \Qualimetrix\Core\Symbol\SymbolType::Namespace_, \Qualimetrix\Core\Symbol\SymbolType::Project], true)) {
            return new \Qualimetrix\Core\Symbol\SymbolInfo(\Qualimetrix\Core\Symbol\MetricSubject::aggregate($symbolPath), $file, $line);
        }

        \assert($file !== null);
        $kind = $type === \Qualimetrix\Core\Symbol\SymbolType::Class_ ? null : ($type === \Qualimetrix\Core\Symbol\SymbolType::Function_ ? \Qualimetrix\Core\Symbol\CallableKind::Function : \Qualimetrix\Core\Symbol\CallableKind::Method);

        return new \Qualimetrix\Core\Symbol\SymbolInfo(
            \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of($symbolPath, $file, \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0))),
            $file,
            $line,
            $kind,
            $kind === \Qualimetrix\Core\Symbol\CallableKind::Method ? \Qualimetrix\Core\Symbol\DeclarationPath::of(\Qualimetrix\Core\Symbol\SymbolPath::forClass($symbolPath->namespace ?? '', $symbolPath->type ?? ''), $file, \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0)) : null,
        );
    }
}
