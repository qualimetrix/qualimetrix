<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionPhaseOutput;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\ScopeFacts;
use Qualimetrix\Analysis\Run\Discovery\Selection\CandidateSelection;
use Qualimetrix\Analysis\Run\Preparation\CollectionAttempts;
use Qualimetrix\Analysis\Run\Preparation\CollectionEvidence;
use Qualimetrix\Analysis\Run\Preparation\DiscoveryResult;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Core\Symbol\TraitComposition\Contract\TraitCompositionFailure;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Qualimetrix\Tests\TestSupport\Logging\Support\RecordingLogger;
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
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/qmx-attempt-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        $root = AbsolutePath::fromString($this->directory);
        $probe = $this->probe = new AttemptProbe();
        $logger = $this->logger = new RecordingLogger();
        $this->fixture = PreparedAnalysis::start($root, [$root], [
            'only_rules' => ['duplication.clone', 'architecture.layer-violation'],
            'architecture' => ['layers' => [['name' => 'all', 'patterns' => ['**']]]],
        ], static function (ContainerBuilder $container) use ($probe, $logger): void {
            $container->getAlias(CollectionOrchestratorInterface::class)->setPublic(true);
            $container->getDefinition(RunPreparation::class)->setArgument(2, $probe)->setArgument(10, $logger);
        });
        $inner = $this->fixture->container()->get(CollectionOrchestratorInterface::class);
        self::assertInstanceOf(CollectionOrchestratorInterface::class, $inner);
        $probe->inner = $inner;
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
        self::assertNull($run->collectionEvidence);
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
        self::assertTrue($stable->collectionEvidence?->hasCompleteProof());
        $this->probe->after = static function (CollectionPhaseOutput $output) use ($file): CollectionPhaseOutput {
            unlink($file);

            return $output;
        };
        [$late] = $this->preparation->prepare($configuration, shouldObserveSources: true);
        $evidence = $late->collectionEvidence;
        self::assertNotNull($evidence);
        self::assertFalse($evidence->hasCompleteProof());
        self::assertSame(['Lost.php'], $evidence->inspectionFailures);
        self::assertSame(hash('sha256', $bytes), $evidence->outcomes[0]->proof?->sha256);
        self::assertCount(1, $late->coverage->failures);
        self::assertSame($parse ? AnalysisFailureKind::Parse : AnalysisFailureKind::UnreadableFile, $late->coverage->failures[0]->kind);
        if (!$parse) {
            self::assertNotNull($late->context->dependencyGraph);
            self::assertNotEmpty(iterator_to_array($late->context->dependencyGraph->getAllDependencies()));
        }
        $this->probe->after = null;
        [$empty] = $this->preparation->prepare($configuration, shouldObserveSources: true);
        self::assertSame([], $empty->collectionEvidence?->outcomes);
        self::assertTrue($empty->collectionEvidence->hasCompleteProof());
    }

    #[Test]
    public function itWithholdsInconsistentEvidenceWithoutLosingCoverage(): void
    {
        file_put_contents($this->directory . '/A.php', '<?php');
        file_put_contents($this->directory . '/B.php', '<?php');
        $configuration = $this->fixture->prepared()->runConfiguration;
        [$ordinary] = $this->preparation->prepare($configuration);
        self::assertNull($ordinary->collectionEvidence);
        $message = 'Collection evidence reconciliation completed';
        self::assertNotContains($message, array_column($this->logger->records, 'message'));
        foreach (['missing', 'short', 'order', 'mixed', 'terminal', 'unproved'] as $fault) {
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
                    'missing' => new CollectionPhaseOutput($output->analyzedFiles, [], []),
                    'short' => $output->withObservations([$rows[0]]),
                    'order' => $output->withObservations(array_reverse($rows)),
                    default => $output->withObservations([$rows[0], $replacement]),
                };
            };
            [$run] = $this->preparation->prepare($configuration, shouldObserveSources: true);
            self::assertEquals($ordinary->coverage, $run->coverage);
            $records = array_filter($this->logger->records, static fn(array $record): bool => $record['message'] === $message);
            self::assertSame([[
                'level' => 'debug',
                'message' => $message,
                'context' => ['roster_verified' => $fault === 'unproved'],
            ]], array_values($records));
            if ($fault === 'unproved') {
                self::assertNotNull($run->collectionEvidence);
                self::assertFalse($run->collectionEvidence->hasCompleteProof());
            } else {
                self::assertNull($run->collectionEvidence, $fault);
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
        $this->probe->before = static function (int $count) use (&$prior, $file, $new): void {
            if ($count === 1) {
                self::assertNotNull($prior);
                self::assertNull($prior->get());
                file_put_contents($file, $new);
            }
        };
        $old = ini_set('zend.exception_ignore_args', $ignore);
        self::assertNotFalse($old);
        try {
            $configuration = $this->fixture->prepared()->runConfiguration;
            [$run] = $this->preparation->prepare($configuration, shouldObserveSources: true);
            $evidence = $run->collectionEvidence;
            self::assertNotNull($evidence);
            self::assertSame(['Broken.php'], $evidence->removedPaths);
            self::assertSame(hash('sha256', $broken), $evidence->outcomes[0]->proof?->sha256);
            self::assertSame(hash('sha256', $new), $evidence->outcomes[1]->proof?->sha256);
            self::assertFalse($evidence->hasCompleteProof());
            $this->probe->before = null;
            unlink($file);
            [$none] = $this->preparation->prepare($configuration, shouldObserveSources: true);
            self::assertSame(['Broken.php'], $none->collectionEvidence?->removedPaths);
            self::assertCount(1, $none->collectionEvidence->outcomes);
            self::assertFalse($none->collectionEvidence->hasCompleteProof());
        } finally {
            ini_set('zend.exception_ignore_args', $old);
        }
    }
}

/** A mock's invocation history would retain the rejected repository. */
final class AttemptProbe implements CollectionOrchestratorInterface
{
    public CollectionOrchestratorInterface $inner;
    public ?Closure $before = null;
    public ?Closure $after = null;

    public function collect(array $files, MetricRepositoryInterface $repository, AbsolutePath $projectRoot, CollectionMode $mode = CollectionMode::Full, array $sourceVersions = [], bool $shouldObserveSources = false): CollectionPhaseOutput
    {
        if ($this->before !== null) {
            ($this->before)(\count($files));
        }
        $output = $this->inner->collect($files, $repository, $projectRoot, $mode, $sourceVersions, $shouldObserveSources);

        return $this->after === null ? $output : ($this->after)($output);
    }
}
