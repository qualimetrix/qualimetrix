<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuild;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\SpellingBindingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ObservedGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionPhaseOutput;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReason;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservationRequest;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservedAnalysisInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MeasuredRunResult;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Run\Discovery\Scope\ScopeFacts;
use Qualimetrix\Analysis\Run\Discovery\Selection\CandidateSelection;
use Qualimetrix\Analysis\Run\ExcludeBinding\UnmatchedExcludeAudit;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Analysis\Run\Pipeline\RunTransfer;
use Qualimetrix\Analysis\Run\Preparation\CollectionAttempts;
use Qualimetrix\Analysis\Run\Preparation\CollectionEvidence;
use Qualimetrix\Analysis\Run\Preparation\DiscoveryResult;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Profiler\Contract\ProfilerInterface;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Core\Symbol\TraitComposition\Contract\TraitCompositionFailure;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservation;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Qualimetrix\Tests\TestSupport\Logging\Support\RecordingLogger;
use ReflectionProperty;
use SplFileInfo;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use WeakReference;

#[CoversClass(CollectionAttempts::class)]
#[CoversClass(CollectionEvidence::class)]
#[CoversClass(DiscoveryResult::class)]
#[CoversClass(RunPreparation::class)]
final class CollectionEvidenceTest extends TestCase
{
    private string $directory;
    private PreparedAnalysis $fixture;
    private RunPreparation $preparation;
    private AttemptProbe $probe;
    private AttemptGraphProbe $graphs;
    private RecordingLogger $logger;
    /** @var Closure(string): void|null */
    private ?Closure $onStop = null;
    private ?LogicException $assemblyFailure = null;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/qmx-attempt-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        $root = AbsolutePath::fromString($this->directory);
        $probe = $this->probe = new AttemptProbe();
        $graphs = $this->graphs = new AttemptGraphProbe();
        $logger = $this->logger = new RecordingLogger();
        $profiler = self::createStub(ProfilerInterface::class);
        $exclude = self::createStub(RuleOptionsInterface::class);
        $exclude->method('isEnabled')->willReturnCallback(fn(): bool => $this->assemblyFailure === null ? false : throw $this->assemblyFailure);
        $profiler->method('stop')->willReturnCallback(function (string $phase): void {
            if ($this->onStop !== null) {
                ($this->onStop)($phase);
            }
        });
        $this->fixture = PreparedAnalysis::start($root, [$root], [
            'only_rules' => ['duplication.clone', 'architecture.layer-violation'],
            'architecture' => ['layers' => [['name' => 'all', 'patterns' => ['**']]], 'required_roots' => ['.' => ['all']]],
        ], static function (ContainerBuilder $container) use ($probe, $logger, $graphs, $profiler, $exclude): void {
            $container->getDefinition(RunPreparation::class)->setArgument(1, new UnmatchedExcludeAudit($exclude));
            $container->getAlias(CollectionOrchestratorInterface::class)->setPublic(true);
            $container->getAlias(ExternalClassSpellingInterface::class)->setPublic(true);
            $container->getDefinition(RunPreparation::class)->setArgument(8, $graphs);
            $container->getDefinition(RunPreparation::class)->setArgument(9, $profiler);
            $container->getDefinition(RunPreparation::class)->setArgument(2, $probe)->setArgument(10, $logger);
        });
        $inner = $this->fixture->container()->get(CollectionOrchestratorInterface::class);
        self::assertInstanceOf(CollectionOrchestratorInterface::class, $inner);
        $probe->inner = $inner;
        $builder = $this->fixture->container()->get(DependencyGraphBuilderInterface::class);
        self::assertInstanceOf(ObservedGraphBuilderInterface::class, $builder);
        $graphs->inner = $builder;
        $preparation = $this->fixture->container()->get(RunPreparation::class);
        self::assertInstanceOf(RunPreparation::class, $preparation);
        $this->preparation = $preparation;
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->close();
        }
        (new Filesystem())->remove($this->directory);
    }

    #[Test]
    #[TestWith(['architecture-prepare', false])]
    #[TestWith(['architecture-prepare', true])]
    #[TestWith(['rules', false])]
    #[TestWith(['analysis', false])]
    #[TestWith(['analysis', true])]
    #[TestWith(['assembly', false])]
    #[TestWith(['assembly', true])]
    #[TestWith(['retry', true])]
    #[TestWith(['replace', true])]
    public function itReleasesOnlyTheOwnedBindingEvenAcrossProfilerFailureAndRetry(string $phase, bool $replace): void
    {
        file_put_contents($this->directory . '/Valid.php', '<?php class Valid {}');
        if ($phase === 'retry') {
            file_put_contents($this->directory . '/Broken.php', '<?php trait T {} enum Broken { use T { x as y; } }');
        }
        $reader = $this->fixture->container()->get(ExternalSupertypeSourceInterface::class);
        $policy = $this->fixture->container()->get(LayerPolicyPreparationInterface::class);
        self::assertInstanceOf(DeclaredSupertypeReader::class, $reader);
        self::assertInstanceOf(ArchitecturePolicy::class, $policy);
        $attempts = $reader->declarationAttempts(50);
        $failure = new LogicException('Profiler interrupted');
        $foreign = null;
        $at = match ($phase) {
            'retry' => 'architecture-prepare',
            'replace', 'assembly' => 'analysis',
            default => $phase,
        };
        $this->onStop = function (string $name) use ($at, $replace, $policy, &$foreign, $phase, $failure): void {
            if ($name !== $at) {
                return;
            }
            self::assertNotNull($policy->getPreparedConfiguration());
            if ($replace) {
                $foreign = $policy->reset();
            }
            if ($phase === 'assembly') {
                $this->assemblyFailure = $failure;
            } elseif ($phase !== 'retry' && $phase !== 'replace') {
                throw $failure;
            }
        };
        try {
            $pair = $this->preparation->prepareObserved($this->fixture->prepared()->runConfiguration, CollectionMode::Full, new ObservedPreparation($attempts, 10));
            self::assertSame('replace', $phase);
            self::assertNotNull($pair);
            self::assertNotNull($pair[0]->observations?->graphInput);
            self::assertNull($pair[0]->observations->assignment);
            self::assertNotNull($attempts->finish());
        } catch (LogicException $error) {
            if ($phase === 'retry') {
                self::assertStringContainsString('Lost the prepared layer policy', $error->getMessage());
            } else {
                self::assertSame($failure, $error);
            }
            self::assertNull($attempts->finish());
        }
        self::assertSame(['observed'], $this->graphs->calls);
        self::assertNull($policy->getPreparedConfiguration());
        if ($replace) {
            self::assertNotNull($foreign);
            self::assertTrue($policy->isCurrentBinding($foreign));
        }
    }

    /** @param list<string>|null $expected */
    #[Test]
    #[TestWith(['function f() {}', 1, []])]
    #[TestWith(['$a = new class {};', 1, []])]
    #[TestWith(['class A {} class B {}', 1, null])]
    #[TestWith(['class A {} class B {}', 2, ['A', 'B']])]
    public function itKeepsEmptyWalksAndRefusesOnlyTheOverflowingSchedule(string $code, int $cap, ?array $expected): void
    {
        file_put_contents($this->directory . '/Valid.php', '<?php ' . $code);
        $reader = $this->fixture->container()->get(ExternalSupertypeSourceInterface::class);
        self::assertInstanceOf(DeclaredSupertypeReader::class, $reader);
        $attempts = $reader->declarationAttempts(50);
        $observation = new ObservedPreparation($attempts, $cap);
        $configuration = $this->fixture->prepared()->runConfiguration;
        $pair = $this->preparation->prepareObserved($configuration, CollectionMode::Full, $observation);
        self::assertNotNull($pair);
        self::assertNotNull($pair[0]->observations?->graphInput);
        $facts = $pair[0]->observations->assignment;
        if ($expected === null) {
            self::assertNull($facts);
        } else {
            self::assertNotNull($facts);
            self::assertNull($observation->confirm($facts));
            self::assertNotNull($facts['paths']);
            self::assertSame($expected, array_map(static fn(SymbolPath $path): string => $path->toString(), $facts['paths']));
        }
        self::assertNotNull($attempts->finish());
        [$ordinary] = $this->preparation->prepare($configuration, shouldObserveSources: true);
        self::assertEquals($ordinary->ruleExecution->published, $pair[0]->ruleExecution->published);
        self::assertNull($ordinary->observations?->assignment);
        $this->expectExceptionMessage('single-use');
        $this->preparation->prepareObserved($configuration, CollectionMode::Full, $observation);
    }

    #[Test]
    public function itDistinguishesADeclinedStartFromAnEmptyRunWithOrWithoutEvidence(): void
    {
        $container = $this->fixture->container();
        $pipeline = $container->get(AnalysisPipelineInterface::class);
        $reader = $container->get(ExternalSupertypeSourceInterface::class);
        $spelling = $container->get(ExternalClassSpellingInterface::class);
        self::assertInstanceOf(ObservedAnalysisInterface::class, $pipeline);
        self::assertInstanceOf(DeclaredSupertypeReader::class, $reader);
        self::assertInstanceOf(ExternalClassSpellingInterface::class, $spelling);
        $configuration = $this->fixture->prepared()->runConfiguration;
        $declined = new ObservationRequest($reader->declarationAttempts(0), $spelling, 500, 50000);
        self::assertNull($pipeline->analyzeObserved($configuration, MetricRequirement::Required, $declined));
        self::assertSame([], $this->probe->observing);

        foreach ([1 => false, 500 => true] as $entries => $fits) {
            $request = new ObservationRequest($reader->declarationAttempts(50), $spelling, $entries, 50000);
            $pair = $pipeline->analyzeObserved($configuration, MetricRequirement::Required, $request);
            self::assertNotNull($pair);
            [$result, $transfer] = $pair;
            try {
                self::assertSame(0, $result->measured->coverage->analyzedFilesCount());
                self::assertSame($fits ? true : null, $transfer->take()?->isCurrent());
            } finally {
                $transfer->close();
            }
        }
        self::assertSame([false, true], $this->probe->observing);
        self::assertSame(['ordinary', 'observed'], $this->graphs->calls);
    }

    #[Test]
    #[TestWith([1, 100, false])]
    #[TestWith([100, 10, false])]
    #[TestWith([500, 50000, true])]
    public function itLimitsTheTransferJournalWithoutRebuildingOrLoggingReconciliation(int $entries, int $bytes, bool $fits): void
    {
        file_put_contents($this->directory . '/Valid.php', '<?php class Valid extends Other implements Absent {}');
        $reader = $this->fixture->container()->get(ExternalSupertypeSourceInterface::class);
        $spelling = $this->fixture->container()->get(ExternalClassSpellingInterface::class);
        self::assertInstanceOf(DeclaredSupertypeReader::class, $reader);
        self::assertInstanceOf(ExternalClassSpellingInterface::class, $spelling);
        $configuration = $this->fixture->prepared()->runConfiguration;
        [$ordinary] = $this->preparation->prepare($configuration);
        $owner = RunTransfer::controller(new ObservationRequest($reader->declarationAttempts(50), $spelling, $entries, $bytes));
        try {
            $pair = $this->preparation->prepareForTransfer($configuration, CollectionMode::Full, $owner);
            self::assertNotNull($pair);
            $observed = $pair[0];
            self::assertSame(['ordinary', $fits ? 'observed' : 'ordinary'], $this->graphs->calls);
            self::assertSame([false, $fits], $this->probe->observing);
            self::assertSame($fits, $observed->observations?->collection !== null);
            self::assertSame($fits, $observed->observations?->graphInput !== null);
            self::assertEquals($ordinary->context->dependencyGraph, $observed->context->dependencyGraph);
            self::assertEquals($ordinary->ruleExecution->published, $observed->ruleExecution->published);
            self::assertNotContains('Collection evidence reconciliation completed', array_column($this->logger->records, 'message'));
        } finally {
            $owner->abort();
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itAdmitsTheFinalMeasurementBeforeReturningEvidence(bool $oversized): void
    {
        file_put_contents($this->directory . '/Valid.php', '<?php class Valid extends Other {}');
        $container = $this->fixture->container();
        $reader = $container->get(ExternalSupertypeSourceInterface::class);
        $spelling = $container->get(ExternalClassSpellingInterface::class);
        self::assertInstanceOf(DeclaredSupertypeReader::class, $reader);
        self::assertInstanceOf(ExternalClassSpellingInterface::class, $spelling);
        $owner = RunTransfer::controller(new ObservationRequest($reader->declarationAttempts(50), $spelling, 500, 50000));
        $pair = $this->preparation->prepareForTransfer($this->fixture->prepared()->runConfiguration, CollectionMode::Full, $owner);
        self::assertNotNull($pair);
        [$prepared, $scope] = $pair;
        self::assertNotNull($prepared->observations?->graphInput);
        if ($oversized) {
            $scope = new ProjectScopeMeasurement(
                $scope->universe,
                $scope->paths,
                $scope->state(),
                $scope->uncoveredRoots,
                $scope->judgement(),
                array_fill(0, 501, ProjectScopeReason::installedConfiguration('vendor/config.yaml')),
                $scope->installedConfigurationSources,
            );
        }
        $measured = new MeasuredRunResult($prepared->context->metrics, $prepared->coverage, null, $scope, 0.0, $prepared->subjectCoverage);
        $weak = WeakReference::create($measured);
        $transfer = new RunTransfer($prepared, $owner, 500, 50000, $measured);
        unset($measured);
        try {
            self::assertSame(!$oversized, $transfer->take() !== null);
            self::assertNull($weak->get());
            self::assertNull($transfer->take());
        } finally {
            $transfer->close();
        }
        self::assertNull($owner->current());
    }

    #[Test]
    #[TestWith([600, 2])]
    #[TestWith([0, 35])]
    public function itStopsBeforeRequestingSlotsWhenDiscoveryOrCollectionDoesNotFit(int $generated, int $eligible): void
    {
        for ($i = 0; $i < $generated; ++$i) {
            file_put_contents($this->directory . "/G$i.php", "<?php\n// @generated\n");
        }
        for ($i = 0; $i < $eligible; ++$i) {
            file_put_contents($this->directory . "/C$i.php", "<?php class C$i {}");
        }
        $container = $this->fixture->container();
        $reader = $container->get(ExternalSupertypeSourceInterface::class);
        $spelling = $container->get(ExternalClassSpellingInterface::class);
        self::assertInstanceOf(DeclaredSupertypeReader::class, $reader);
        self::assertInstanceOf(ExternalClassSpellingInterface::class, $spelling);
        $configuration = $this->fixture->prepared()->runConfiguration;
        [$ordinary] = $this->preparation->prepare($configuration);
        $owner = RunTransfer::controller(new ObservationRequest($reader->declarationAttempts(50), $spelling, 500, 10000000));
        try {
            $pair = $this->preparation->prepareForTransfer($configuration, CollectionMode::Full, $owner);
            self::assertNotNull($pair);
            $run = $pair[0];
            self::assertNull($run->observations);
            self::assertSame([false, false], $this->probe->observing);
            self::assertSame(['ordinary', 'ordinary'], $this->graphs->calls);
            self::assertSame($eligible, $run->coverage->analyzedFilesCount());
            self::assertSame($generated, $run->coverage->generatedExcludedFilesCount());
            self::assertEquals($ordinary->coverage, $run->coverage);
            self::assertEquals($ordinary->ruleExecution->published, $run->ruleExecution->published);
        } finally {
            $owner->abort();
        }
    }

    #[Test]
    public function itAbortsDeclarationObservationOnAFailureAfterGraphConstruction(): void
    {
        file_put_contents($this->directory . '/Valid.php', '<?php class Valid extends Other {}');
        $reader = $this->fixture->container()->get(ExternalSupertypeSourceInterface::class);
        self::assertInstanceOf(DeclaredSupertypeReader::class, $reader);
        $attempts = $reader->declarationAttempts(50);
        $failure = new LogicException('After graph construction');
        $this->graphs->afterBuild = static fn(): never => throw $failure;
        try {
            $this->preparation->prepareObserved($this->fixture->prepared()->runConfiguration, CollectionMode::Declarations, new ObservedPreparation($attempts, 1000));
            self::fail('Graph exception must propagate.');
        } catch (LogicException $error) {
            self::assertSame($failure, $error);
        }
        $next = $reader->declarationAttempts(1);
        self::assertTrue($next->begin());
        self::assertNull($attempts->finish());
        self::assertNotNull($next->finish());
    }

    #[Test]
    public function itStopsBeforeRecollectionWhenTheDeclarationIntervalWasReplaced(): void
    {
        file_put_contents($this->directory . '/Broken.php', '<?php trait T {} enum Broken { use T { x as y; } }');
        file_put_contents($this->directory . '/Valid.php', '<?php class Valid extends Other {}');
        $reader = $this->fixture->container()->get(ExternalSupertypeSourceInterface::class);
        self::assertInstanceOf(DeclaredSupertypeReader::class, $reader);
        $attempts = $reader->declarationAttempts(50);
        $foreign = $reader->declarationAttempts(50);
        $slot = (new ReflectionProperty($reader, 'observation'))->getValue($reader);
        self::assertInstanceOf(DeclarationObservation::class, $slot);
        $this->graphs->afterBuild = static function () use ($foreign, $slot): void {
            $slot->discard();
            self::assertTrue($foreign->begin());
        };
        $this->probe->before = static function (int $count): void {
            self::assertSame(2, $count, 'Survivors must never use the foreign journal.');
        };
        try {
            $this->preparation->prepareObserved($this->fixture->prepared()->runConfiguration, CollectionMode::Full, new ObservedPreparation($attempts, 1000));
            self::fail('Expected ownership loss to interrupt the retry.');
        } catch (LogicException $error) {
            self::assertStringContainsString('Lost the declaration interval', $error->getMessage());
        }
        self::assertSame(['observed'], $this->graphs->calls);
        self::assertNull($attempts->finish());
        self::assertNotNull($foreign->finish());
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itBuildsOnceEvenWhenObservationIsUnsupportedOrThrows(bool $throws): void
    {
        file_put_contents($this->directory . '/A.php', '<?php class A {}');
        $builder = $this->createMock($throws ? ObservedGraphBuilderInterface::class : DependencyGraphBuilderInterface::class);
        $builder->expects($throws ? self::never() : self::once())->method('build')->willReturnCallback($this->graphs->inner->build(...));
        if ($throws) {
            $builder->expects(self::once())->method('buildObserved')->willThrowException(new LogicException('Graph failed'));
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('Graph failed');
        }
        $root = AbsolutePath::fromString($this->directory);
        $fixture = PreparedAnalysis::start($root, [$root], [], static function (ContainerBuilder $container) use ($builder): void {
            $container->getDefinition(RunPreparation::class)->setArgument(8, $builder);
        });
        try {
            $preparation = $fixture->container()->get(RunPreparation::class);
            self::assertInstanceOf(RunPreparation::class, $preparation);
            [$run] = $preparation->prepare($fixture->prepared()->runConfiguration, shouldObserveSources: true);
            self::assertNotNull($run->observations?->collection);
            self::assertNull($run->observations->graphInput);
            self::assertCount(1, $run->context->dependencyGraph?->getAllClasses() ?? []);
        } finally {
            $fixture->close();
        }
    }

    #[Test]
    public function itRequiresOriginalDiscoveryNamesAndOneResultPerAttempt(): void
    {
        $absolute = $this->directory . '/A.php';
        file_put_contents($absolute, '<?php class A {}');
        $configuration = $this->fixture->prepared()->runConfiguration;
        $phase = null;
        $this->probe->after = static function (CollectionPhaseOutput $output) use (&$phase): CollectionPhaseOutput {
            return $phase = $output;
        };
        $this->preparation->prepare($configuration, shouldObserveSources: true);
        self::assertInstanceOf(CollectionPhaseOutput::class, $phase);
        $path = RelativePath::fromString('A.php');
        $tracker = static function (string ...$names) use ($absolute, $configuration, $path): CollectionAttempts {
            $files = new DiscoveredProjectFiles(
                array_map(static fn(string $name): SplFileInfo => new SplFileInfo($name), array_values($names)),
                [],
                [],
                [],
                [],
                new ScopeFacts([], [], [], false),
                CandidateSelection::unavailable(\count($names)),
            );

            return new CollectionAttempts(new DiscoveryResult(
                $configuration->projectScope,
                array_fill(0, \count($names), $path),
                [$absolute => $path],
                [],
                $files,
            ));
        };
        $control = $tracker($absolute);
        $control->record($phase);
        $unsupported = $this->createMock(DependencyGraphBuilderInterface::class);
        $unsupported->expects(self::never())->method('build');
        self::assertNull($control->tryObservedBuild($unsupported, $phase));
        self::assertTrue($control->finish([])?->hasCompleteProof());
        self::assertNull($control->finish([]));
        foreach ([$tracker('A.php'), $tracker('./A.php'), $tracker($absolute, $absolute)] as $invalid) {
            $invalid->record($phase);
            self::assertNull($invalid->finish([]));
        }
        $early = $tracker($absolute);
        self::assertNull($early->finish([]));
        $double = $tracker($absolute);
        $double->record($phase);
        $double->record($phase);
        self::assertNull($double->finish([]));
        $missing = $tracker($absolute);
        $missing->reject('A.php');
        $missing->record($phase);
        self::assertNull($missing->finish([]));
        file_put_contents($absolute, '<?php function (');
        $this->preparation->prepare($configuration, shouldObserveSources: true);
        self::assertSame(1, $phase->filesSkipped);
        $failed = $tracker($absolute);
        $failed->record($phase);
        $failed->reject('A.php');
        $failed->record((new CollectionPhaseOutput([], [], []))->withObservations([]));
        self::assertNull($failed->finish([]));
    }

    #[Test]
    public function itCannotRecoverEvidenceAfterAnAttemptFailsBeforeDelivery(): void
    {
        file_put_contents($this->directory . '/A.php', '<?php trait T {} enum A { use T { x as y; } }');
        file_put_contents($this->directory . '/B.php', '<?php class B {}');
        file_put_contents($this->directory . '/C.php', '<?php class C {}');
        $this->probe->before = static function (int $count): void {
            if ($count === 2) {
                throw new TraitCompositionFailure('interrupted', DeclarationPath::of(
                    SymbolPath::forClass('', 'B'),
                    RelativePath::fromString('B.php'),
                    DeclarationOrdinal::fromRank(0),
                ));
            }
        };
        [$run] = $this->preparation->prepare($this->fixture->prepared()->runConfiguration, shouldObserveSources: true);
        self::assertNotNull($run->observations);
        self::assertNull($run->observations->collection);
        self::assertNull($run->observations->graphInput);
        self::assertSame(['observed', 'ordinary'], $this->graphs->calls);
        self::assertSame(['A: Unknown trait alias method x', 'B: interrupted'], array_column($run->coverage->failures, 'message'));
        self::assertEquals([RelativePath::fromString('C.php')], $run->coverage->analyzedFiles);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itKeepsLateFailuresEvenWhenCoverageMasksThem(bool $parse): void
    {
        $file = $this->directory . '/Lost.php';
        $bytes = $parse ? '<?php function (' : '<?php class Lost extends ParentClass {}';
        file_put_contents($file, $bytes);
        $configuration = $this->fixture->prepared()->runConfiguration;
        [$stable] = $this->preparation->prepare($configuration, shouldObserveSources: true);
        self::assertNotNull($stable->observations);
        self::assertTrue($stable->observations->collection?->hasCompleteProof());
        self::assertNotNull($stable->observations->selection);
        self::assertNull($stable->observations->selection->problem);
        self::assertSame([0], $stable->observations->selection->candidates);
        $this->probe->after = static function (CollectionPhaseOutput $output) use ($file): CollectionPhaseOutput {
            unlink($file);

            return $output;
        };
        [$late] = $this->preparation->prepare($configuration, shouldObserveSources: true);
        self::assertNotNull($late->observations);
        self::assertNotNull($late->observations->graphInput);
        $evidence = $late->observations->collection;
        self::assertNotNull($late->observations->selection?->problem);
        self::assertNotNull($evidence);
        self::assertFalse($evidence->hasCompleteProof());
        self::assertSame(['Lost.php'], $evidence->inspectionFailures);
        $policy = $this->fixture->container()->get(LayerPolicyPreparationInterface::class);
        self::assertInstanceOf(ArchitecturePolicy::class, $policy);
        self::assertNotNull($late->context->dependencyGraph);
        $roots = $policy->requiredRootEvidence($late->context->dependencyGraph);
        self::assertNotNull($roots);
        self::assertArrayHasKey('Lost.php', $roots->gaps);
        self::assertArrayNotHasKey('Lost.php', $roots->files);
        self::assertSame(hash('sha256', $bytes), $evidence->outcomes[0]->proof?->sha256);
        self::assertCount(1, $late->coverage->failures);
        self::assertFalse($late->context->collectionComplete);
        self::assertSame($parse ? AnalysisFailureKind::Parse : AnalysisFailureKind::UnreadableFile, $late->coverage->failures[0]->kind);
        if (!$parse) {
            self::assertNotNull($late->context->dependencyGraph);
            self::assertNotEmpty(iterator_to_array($late->context->dependencyGraph->getAllDependencies()));
        }
        $this->probe->after = null;
        [$empty] = $this->preparation->prepare($configuration, shouldObserveSources: true);
        self::assertNotNull($empty->observations);
        self::assertSame([], $empty->observations->graphInput?->declarations);
        self::assertSame([], $empty->observations->graphInput->dependencies);
        self::assertSame([], $empty->observations->collection?->outcomes);
        self::assertSame([], $empty->observations->selection?->candidates);
        self::assertNull($empty->observations->selection->problem);
        self::assertTrue($empty->observations->collection->hasCompleteProof());
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRechecksUncollectedRoutesAtHandoff(bool $skip): void
    {
        $file = $this->directory . '/A.php';
        $other = $this->directory . '/Other.php';
        $route = $this->directory . '/Route.php';
        file_put_contents($file, '<?php class A {}');
        file_put_contents($other, '<?php class Other {}');
        if ($skip) {
            symlink($file, $route);
        } else {
            file_put_contents($route, "<?php\n// @generated\n");
        }
        $configuration = $this->fixture->prepared()->runConfiguration;
        [$stable] = $this->preparation->prepare($configuration, shouldObserveSources: true);
        self::assertNotNull($stable->observations?->selection);
        self::assertNull($stable->observations->selection->problem);
        $this->probe->after = static function (CollectionPhaseOutput $output) use ($route, $skip, $other): CollectionPhaseOutput {
            if ($skip) {
                unlink($route);
                symlink($other, $route);
            } else {
                file_put_contents($route, '<?php class Changed {}');
            }

            return $output;
        };
        [$changed] = $this->preparation->prepare($configuration, shouldObserveSources: true);
        self::assertTrue($changed->observations?->collection?->hasCompleteProof());
        self::assertSame($skip ? 'changed-skip' : 'changed-candidate', $changed->observations->selection?->problem);
        self::assertEquals($stable->coverage, $changed->coverage);
    }

    #[Test]
    public function itWithholdsInconsistentEvidenceWithoutLosingCoverage(): void
    {
        file_put_contents($this->directory . '/A.php', '<?php class A extends B {}');
        file_put_contents($this->directory . '/B.php', '<?php class B {}');
        $configuration = $this->fixture->prepared()->runConfiguration;
        [$ordinary] = $this->preparation->prepare($configuration);
        self::assertNull($ordinary->observations);
        $graph = $ordinary->context->dependencyGraph;
        self::assertNotNull($graph);
        self::assertCount(2, $graph->getClassLikeDeclarations());
        self::assertCount(1, $graph->getAllDependencies());
        $message = 'Collection evidence reconciliation completed';
        self::assertNotContains($message, array_column($this->logger->records, 'message'));
        foreach (['missing', 'short', 'duplicate', 'order', 'mixed', 'terminal', 'unproved'] as $fault) {
            $this->graphs->calls = [];
            $this->logger->records = [];
            $this->probe->after = static function (CollectionPhaseOutput $output) use ($fault): CollectionPhaseOutput {
                $rows = $output->observations;
                self::assertNotNull($rows);
                $slot = $rows[1]->slot;
                $other = new SourceSlot(random_bytes(16), 1, $slot->lexicalPath, $slot->publishedPath, $slot->binding);
                $replacement = match ($fault) {
                    'mixed' => SourceOutcome::forResult($other, null, $rows[1]->proof),
                    'terminal' => SourceOutcome::forResult($slot, FileProcessingFailureKind::Parse, $rows[1]->proof),
                    'unproved' => SourceOutcome::forResult($slot, null, null),
                    default => $rows[1],
                };
                self::assertNotNull($replacement);

                return match ($fault) {
                    'missing' => (new CollectionPhaseOutput(
                        $output->analyzedFiles,
                        $output->failures,
                        $output->classLikeDeclarations,
                        $output->suppressions,
                        $output->thresholdOverrides,
                        $output->thresholdDiagnostics,
                        $output->dependencies,
                    ))->withVersionMatches($output->versionMatches),
                    'short' => $output->withObservations([$rows[0]]),
                    'duplicate' => $output->withObservations([$rows[0], $rows[0]]),
                    'order' => $output->withObservations(array_reverse($rows)),
                    default => $output->withObservations([$rows[0], $replacement]),
                };
            };
            [$run] = $this->preparation->prepare($configuration, shouldObserveSources: true);
            self::assertEquals($ordinary->coverage, $run->coverage);
            self::assertEquals($ordinary->context->dependencyGraph, $run->context->dependencyGraph);
            self::assertSame([$fault === 'unproved' ? 'observed' : 'ordinary'], $this->graphs->calls);
            $records = array_filter($this->logger->records, static fn(array $record): bool => $record['message'] === $message);
            self::assertSame([[
                'level' => 'debug',
                'message' => $message,
                'context' => ['roster_verified' => $fault === 'unproved'],
            ]], array_values($records));
            if ($fault === 'unproved') {
                self::assertNotNull($run->observations);
                self::assertNotNull($run->observations->collection);
                self::assertNotNull($run->observations->graphInput);
                self::assertFalse($run->observations->collection->hasCompleteProof());
            } else {
                self::assertNotNull($run->observations);
                self::assertNull($run->observations->collection, $fault);
                self::assertNull($run->observations->graphInput);
            }
        }
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['1'])]
    public function itDropsRejectedSurvivorsBeforeCapturingTheirReplacement(string $ignore): void
    {
        $broken = '<?php trait T {} enum Broken { use T { x as y; } }';
        file_put_contents($this->directory . '/Broken.php', $broken);
        $file = $this->directory . '/Survivor.php';
        file_put_contents($file, '<?php class OldVersion {}');
        $new = '<?php class NewVersion extends BaseClass {}';
        $prior = null;
        $this->probe->after = static function (CollectionPhaseOutput $output) use (&$prior): CollectionPhaseOutput {
            if ($output->totalFiles() === 2) {
                self::assertNotNull($output->observations);
                $prior = WeakReference::create($output->observations[1]);
            }

            return $output;
        };
        $graphs = $this->graphs;
        $this->probe->before = static function (int $count) use (&$prior, $file, $new, $graphs): void {
            if ($count === 1) {
                self::assertNotNull($prior);
                self::assertNull($prior->get());
                self::assertNull($graphs->input->get());
                self::assertNull($graphs->graph->get());
                self::assertNull($graphs->firstDeclaration->get());
                file_put_contents($file, $new);
            }
        };
        $old = ini_set('zend.exception_ignore_args', $ignore);
        self::assertNotFalse($old);
        try {
            $configuration = $this->fixture->prepared()->runConfiguration;
            [$run] = $this->preparation->prepare($configuration, shouldObserveSources: true);
            self::assertNotNull($run->observations);
            $evidence = $run->observations->collection;
            self::assertNotNull($evidence);
            self::assertSame(['Broken.php'], $evidence->removedPaths);
            self::assertSame(hash('sha256', $broken), $evidence->outcomes[0]->proof?->sha256);
            self::assertSame(hash('sha256', $new), $evidence->outcomes[1]->proof?->sha256);
            $input = $run->observations->graphInput;
            self::assertNotNull($input);
            self::assertSame($input, $graphs->input->get());
            self::assertSame(['observed', 'observed'], $graphs->calls);
            self::assertCount(1, $input->declarations);
            self::assertSame('NewVersion', $input->declarations[0]->logical->symbolPath->toString());
            self::assertSame([['BaseClass', null]], $input->lookups);
            self::assertFalse($evidence->hasCompleteProof());
            $this->probe->before = null;
            unlink($file);
            [$none] = $this->preparation->prepare($configuration, shouldObserveSources: true);
            self::assertNotNull($none->observations);
            self::assertSame([], $none->observations->graphInput?->dependencies);
            self::assertSame([], $none->observations->graphInput->declarations);
            self::assertSame(['observed', 'observed', 'observed', 'observed'], $graphs->calls);
            self::assertSame(['Broken.php'], $none->observations->collection?->removedPaths);
            self::assertCount(1, $none->observations->collection->outcomes);
            self::assertFalse($none->observations->collection->hasCompleteProof());
        } finally {
            ini_set('zend.exception_ignore_args', $old);
        }
    }
}

final class AttemptGraphProbe implements ObservedGraphBuilderInterface, SpellingBindingInterface
{
    public ObservedGraphBuilderInterface $inner;
    public ?Closure $afterBuild = null;
    /** @var list<string> */
    public array $calls = [];
    /** @var WeakReference<object> */
    public WeakReference $input;
    /** @var WeakReference<object> */
    public WeakReference $graph;
    /** @var WeakReference<object> */
    public WeakReference $firstDeclaration;

    public function build(array $dependencies, iterable $classLikeDeclarations): DependencyGraphBuild
    {
        $this->calls[] = 'ordinary';

        return $this->inner->build($dependencies, $classLikeDeclarations);
    }

    public function usesSpelling(ExternalClassSpellingInterface $source): bool
    {
        return $this->inner instanceof SpellingBindingInterface && $this->inner->usesSpelling($source);
    }

    public function buildObserved(
        array $dependencies,
        iterable $classLikeDeclarations,
        int $maxEntries = \PHP_INT_MAX,
        int $maxBytes = \PHP_INT_MAX,
    ): DependencyGraphBuild {
        $this->calls[] = 'observed';
        $build = $this->inner->buildObserved($dependencies, $classLikeDeclarations, $maxEntries, $maxBytes);
        if ($this->afterBuild !== null) {
            ($this->afterBuild)();
        }
        $this->graph = WeakReference::create($build->graph);
        if ($build->input !== null) {
            $this->input = WeakReference::create($build->input);
            if ($build->input->declarations !== []) {
                $this->firstDeclaration = WeakReference::create($build->input->declarations[0]);
            }
        }

        return $build;
    }
}

/** A mock's invocation history would retain the rejected repository. */
final class AttemptProbe implements CollectionOrchestratorInterface
{
    /** @var list<bool> */
    public array $observing = [];
    public CollectionOrchestratorInterface $inner;
    public ?Closure $before = null;
    public ?Closure $after = null;

    public function collect(
        array $files,
        MetricRepositoryInterface $repository,
        AbsolutePath $projectRoot,
        CollectionMode $mode = CollectionMode::Full,
        array $sourceVersions = [],
        bool $shouldObserveSources = false,
        array $requestedSources = [],
    ): CollectionPhaseOutput {
        $this->observing[] = $shouldObserveSources;
        if ($this->before !== null) {
            ($this->before)(\count($files));
        }
        $output = $this->inner->collect($files, $repository, $projectRoot, $mode, $sourceVersions, $shouldObserveSources, $requestedSources);

        return $this->after === null ? $output : ($this->after)($output);
    }
}
