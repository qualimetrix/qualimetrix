<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleExecutionIdentity;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleOptions;
use Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessOptions;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationOptions;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationOptions;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;
use Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassOptions;
use Qualimetrix\Analysis\Policy\Architecture\View\AssignmentSchedule;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;
use ReflectionClass;
use WeakReference;

#[CoversClass(AssignmentSchedule::class)]
#[CoversClass(ViewSet::class)]
#[CoversClass(LayerEvidenceCollector::class)]
final class AssignmentScheduleTest extends TestCase
{
    #[Test]
    #[TestWith([0])]
    #[TestWith([99])]
    #[TestWith([100])]
    #[TestWith([101])]
    public function itCapturesEveryIterationOnceAcrossViewsAndMemoHits(int $count): void
    {
        $policy = self::policy();
        $graph = AdjacencyGraphBuilder::empty();
        $a = SymbolPath::fromClassFqn('App\A');
        $b = SymbolPath::fromClassFqn('App\B');
        $policy->prepare($graph, [$a, $b]);
        $views = $policy->getPreparedConfiguration();
        self::assertNotNull($views);
        $paths = array_fill(0, $count, $a);
        if ($count > 0) {
            $paths[1] = $b;
        }
        $metrics = self::createMock(MetricRepositoryInterface::class);
        $metrics->expects(self::once())->method('allLogicalClasses')->willReturn((static function () use ($paths) {
            foreach ($paths as $path) {
                yield new SymbolInfo($path, null, null);
            }
        })());
        $identity = new RuleExecutionIdentity();
        $context = new AnalysisContext($metrics, $graph, executionIdentity: $identity);
        $scope = $context->projectScope;
        self::assertTrue($views->startSchedule($scope, 100));
        self::assertNull($policy->notJudgedWarning($scope));
        $collector = self::collector($policy);
        $rows = $collector->collect($context);
        self::assertCount(2, $rows);
        self::assertSame($rows, $collector->collect($context));
        self::assertSame($count, $rows['first']->assignedHits['app']);
        $result = $views->finishSchedule($scope, $identity);
        self::assertSame($count > 100 ? null : ['queried' => true, 'paths' => $paths], $result);
        self::assertNull($views->finishSchedule($scope, $identity));
        self::assertFalse($views->startSchedule($scope, 100));
        self::assertNull($views->beginEvidence($scope, $identity));
        $weak = WeakReference::create($context);
        unset($context);
        self::assertNull($weak->get());
    }

    #[Test]
    public function itSeparatesAnAbsentWalkFromAnInvalidInterval(): void
    {
        $scope = new ProjectScopeJudgement();
        $identity = new RuleExecutionIdentity();
        $views = new ViewSet([]);
        self::assertNull($views->finishSchedule($scope, $identity));
        self::assertFalse($views->startSchedule($scope, 0));
        self::assertTrue($views->startSchedule($scope, 1));
        self::assertFalse((new ReflectionClass($views))->isCloneable());
        self::assertSame(['queried' => false, 'paths' => null], $views->finishSchedule($scope, $identity));

        $policy = new ArchitecturePolicy();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([])));
        $graph = AdjacencyGraphBuilder::empty();
        $policy->prepare($graph, []);
        $empty = $policy->getPreparedConfiguration();
        self::assertNotNull($empty);
        self::assertTrue($empty->startSchedule($scope, 1));
        self::assertNull($policy->notJudgedWarning($scope));
        $metrics = self::createMock(MetricRepositoryInterface::class);
        $metrics->expects(self::never())->method('allLogicalClasses');
        self::assertSame([], self::collector($policy)->collect(new AnalysisContext($metrics, $graph, projectScope: $scope, executionIdentity: $identity)));
        self::assertSame(['queried' => true, 'paths' => null], $empty->finishSchedule($scope, $identity));
    }

    #[Test]
    #[TestWith(['reset'])]
    #[TestWith(['replace'])]
    #[TestWith(['double'])]
    #[TestWith(['query'])]
    #[TestWith(['scope'])]
    #[TestWith(['unmarked'])]
    #[TestWith(['foreign'])]
    #[TestWith(['repeat'])]
    #[TestWith(['late'])]
    public function itNeverSealsAmbiguousEvidence(string $action): void
    {
        $policy = self::policy();
        $graph = AdjacencyGraphBuilder::empty();
        $policy->prepare($graph, []);
        $views = $policy->getPreparedConfiguration();
        self::assertNotNull($views);
        $scope = new ProjectScopeJudgement();
        $identity = new RuleExecutionIdentity();
        self::assertTrue($views->startSchedule($scope, 1));
        $collector = self::collector($policy);
        $context = new AnalysisContext(new InMemoryMetricRepository(), $graph, projectScope: $scope, executionIdentity: $identity);
        if ($action === 'reset') {
            $policy->reset();
        } elseif ($action === 'replace') {
            $policy->prepare($graph, []);
        } elseif ($action === 'double') {
            self::assertFalse($views->startSchedule($scope, 2));
        } elseif ($action === 'query') {
            $policy->notJudgedWarning($scope);
            $policy->notJudgedWarning($scope);
        } elseif ($action === 'scope') {
            $policy->notJudgedWarning(new ProjectScopeJudgement());
        } elseif ($action === 'unmarked') {
            $collector->collect(new AnalysisContext($context->metrics, $graph, projectScope: $scope));
        } else {
            $collector->collect($context);
            match ($action) {
                'foreign' => $identity = new RuleExecutionIdentity(),
                'repeat' => $collector->collect(clone $context),
                'late' => $policy->notJudgedWarning($scope),
                default => self::fail('Unexpected lifecycle case'),
            };
        }
        self::assertNull($views->finishSchedule($scope, $identity));
        if ($action === 'foreign') {
            // A rejected finish must revoke the slot even for the correct identity.
            self::assertNull($views->finishSchedule($scope, $context->executionIdentity));
        }
    }

    #[Test]
    #[TestWith(['warning'])]
    #[TestWith(['finish'])]
    #[TestWith(['abort'])]
    #[TestWith(['start'])]
    #[TestWith(['control'])]
    #[TestWith(['warning', true])]
    #[TestWith(['finish', true])]
    #[TestWith(['abort', true])]
    #[TestWith(['start', true])]
    #[TestWith(['control', true])]
    public function itInvalidatesReentryDuringEitherWalkWithoutChangingJudgement(string $action, bool $isolated = false): void
    {
        $source = self::createStub(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $policy = self::policy($source);
        $paths = [SymbolPath::fromClassFqn('App\A'), SymbolPath::fromClassFqn('App\B')];
        $graph = $isolated ? AdjacencyGraphBuilder::empty() : AdjacencyGraphBuilder::typed([
            'App\A' => [['Lib\One', DependencyType::Docblock], ['Lib\Two', DependencyType::Docblock]],
        ]);
        $policy->prepare($graph, $paths);
        $views = $policy->getPreparedConfiguration();
        self::assertNotNull($views);
        $scope = new ProjectScopeJudgement();
        $identity = new RuleExecutionIdentity();
        $calls = [];
        $trigger = $isolated ? 'App\A' : 'Lib\Two';
        $source->method('supertypesOf')->willReturnCallback(static function (string $name) use (&$calls, $action, $policy, $scope, $views, $identity, $trigger): ExternalSupertypes {
            $calls[] = $name;
            if ($name === $trigger && $action !== 'control') {
                match ($action) {
                    'warning' => $policy->notJudgedWarning($scope),
                    'finish' => self::assertNull($views->finishSchedule($scope, $identity)),
                    'abort' => $views->abortSchedule(),
                    'start' => self::assertFalse($views->startSchedule($scope, 1)),
                    default => self::fail('Unexpected reentry case'),
                };
            }

            return ExternalSupertypes::notPlaced();
        });
        $metrics = self::createStub(MetricRepositoryInterface::class);
        $metrics->method('allLogicalClasses')->willReturn($isolated ? [new SymbolInfo($paths[0], null, null), new SymbolInfo($paths[1], null, null)] : []);
        self::assertTrue($views->startSchedule($scope, 2));
        $rows = self::collector($policy)->collect(new AnalysisContext($metrics, $graph, projectScope: $scope, executionIdentity: $identity));
        self::assertSame($isolated ? ['App\A', 'App\B'] : ['App\A', 'Lib\One', 'Lib\Two'], $calls);
        self::assertSame(2, $rows['first']->assignedHits['app']);
        $expected = $action === 'control' ? ['queried' => false, 'paths' => $isolated ? $paths : []] : null;
        self::assertSame($expected, $views->finishSchedule($scope, $identity));
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['1'])]
    public function itDiscardsPartialEnumerationEvenWithARetainedException(string $ignore): void
    {
        $policy = self::policy();
        $graph = AdjacencyGraphBuilder::empty();
        $policy->prepare($graph, []);
        $views = $policy->getPreparedConfiguration();
        self::assertNotNull($views);
        $scope = new ProjectScopeJudgement();
        $identity = new RuleExecutionIdentity();
        $metrics = self::createStub(MetricRepositoryInterface::class);
        $metrics->method('allLogicalClasses')->willReturnCallback(static function () {
            yield new SymbolInfo(SymbolPath::fromClassFqn('App\A'), null, null);
            throw new LogicException('Interrupted enumeration');
        });
        self::assertTrue($views->startSchedule($scope, 10));
        $old = ini_set('zend.exception_ignore_args', $ignore);
        self::assertNotFalse($old);
        try {
            self::collector($policy)->collect(new AnalysisContext($metrics, $graph, projectScope: $scope, executionIdentity: $identity));
            self::fail('Enumeration failure must propagate.');
        } catch (LogicException $held) {
            self::assertSame('Interrupted enumeration', $held->getMessage());
            self::assertNull($views->finishSchedule($scope, $identity));
            $views->abortSchedule();
        } finally {
            ini_set('zend.exception_ignore_args', $old);
        }
    }

    #[Test]
    #[TestWith(['query'])]
    #[TestWith(['edges'])]
    #[TestWith(['classes'])]
    #[TestWith(['assembly'])]
    #[TestWith(['missing identity'])]
    #[TestWith(['foreign scope'])]
    public function itCannotRepairAPrematureOrUncorrelatedFinish(string $at): void
    {
        $scope = new ProjectScopeJudgement();
        $identity = new RuleExecutionIdentity();
        $slot = new AssignmentSchedule($scope, 1);
        if ($at === 'query') {
            $slot->beginQuery($scope);
        } elseif ($at === 'edges' || $at === 'classes' || $at === 'assembly') {
            self::assertSame($slot, $slot->beginEvidence($scope, $identity));
            if ($at !== 'edges') {
                $slot->beginClasses();
            }
            if ($at === 'assembly') {
                $slot->endClasses([]);
            }
        }
        self::assertNull($slot->finish($at === 'foreign scope' ? new ProjectScopeJudgement() : $scope, $at === 'missing identity' ? null : $identity));
        self::assertNull($slot->beginEvidence($scope, $identity));
        self::assertNull($slot->finish($scope, $identity));
    }

    #[Test]
    public function itRejectsAnIncompleteTransferAndReleasesTheOpeningScope(): void
    {
        $scope = new ProjectScopeJudgement();
        $weak = WeakReference::create($scope);
        $identity = new RuleExecutionIdentity();
        $views = new ViewSet([]);
        self::assertTrue($views->startSchedule($scope, 1));
        $slot = $views->beginEvidence($scope, $identity);
        self::assertNotNull($slot);
        self::assertFalse((new ReflectionClass($slot))->isCloneable());
        $slot->beginClasses();
        self::assertTrue($slot->reservePath());
        $slot->endClasses([]);
        $slot->endEvidence();
        self::assertNull($views->finishSchedule($scope, $identity));
        unset($scope);
        self::assertNull($weak->get());
    }

    private static function policy(?ExternalSupertypeSourceInterface $source = null): ArchitecturePolicy
    {
        $policy = new ArchitecturePolicy(install: $source);
        $view = ['layers' => [['name' => 'app', 'patterns' => ['App\**']]]];
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file(['views' => ['first' => $view, 'second' => $view]])));

        return $policy;
    }

    private static function collector(ArchitecturePolicy $policy): LayerEvidenceCollector
    {
        return new LayerEvidenceCollector(
            static fn() => new LayerViolationOptions(),
            static fn() => new UnassignedClassOptions(),
            static fn() => new LayerDeclarationOptions(),
            $policy,
            static fn() => new InternalAccessOptions(enabled: false),
            static fn() => new GroupCycleOptions(enabled: false),
            static fn() => new \Qualimetrix\Analysis\Policy\Architecture\ContractLeak\ContractLeakOptions(enabled: false),
        );
    }
}
