<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Integration;

use ArrayObject;
use Closure;
use InvalidArgumentException;
use IteratorIterator;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Qualimetrix\Analysis\Evidence\Complexity\Npath\NpathArithmetic;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Configuration\ComputedMetricConfiguratorInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphRecords;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\DetachedAssignments;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\AssignmentStream;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceRequest;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Analysis\Run\Contract\Collection\Strategy\ExecutionStrategyInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\Strategy\StrategySelectorInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface as Discovery;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterFreshness;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Analysis\Snapshot\Capture\ClosedInstall;
use Qualimetrix\Analysis\Snapshot\Capture\ObservationAssembler;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallObservationInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\MeasurementTransfer;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\ObservationAssemblerInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\CurrentSnapshot;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\FixedQuestions;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageEnvelope;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageWriteFailure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\PendingImageInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\Recording;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotReadFailure;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementDigest;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementValue;
use Qualimetrix\Analysis\Snapshot\Format\ObservationReader;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Format\RecordCursor;
use Qualimetrix\Analysis\Snapshot\Format\RecordLine;
use Qualimetrix\Analysis\Snapshot\Format\ScopeRecord;
use Qualimetrix\Analysis\Snapshot\Format\StoredSnapshot;
use Qualimetrix\Analysis\Snapshot\Query\DirectDependencies;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageDatabase;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\InstalledExternalClassSpelling;
use Qualimetrix\Infrastructure\Composer\Observation\InstallObservation;
use Qualimetrix\Infrastructure\Console\Snapshot\CaptureInvocation;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy;
use Qualimetrix\Infrastructure\Parallel\WorkerPool;
use Qualimetrix\Infrastructure\Parallel\WorkerStartFailure;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Qualimetrix\Tests\TestSupport\Logging\Support\RecordingLogger;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use SplFileInfo;
use SQLite3;
use SQLite3Exception;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use Traversable;
use UnexpectedValueException;
use WeakReference;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(ObservationAssembler::class)]
#[CoversClass(FixedQuestions::class)]
#[CoversClass(DirectDependencies::class)]
#[CoversClass(ClosedInstall::class)]
#[CoversClass(CaptureInvocation::class)]
final class ObservationTest extends TestCase
{
    private string $root;
    private CaptureInvocation $invocation;
    private PreparedAnalysis $fixture;
    /** @var list<list<SourceOutcome>> */
    private array $deliveries = [];
    /** @var array<string,array{levels:list<string>,formula:string}> */
    private array $computedMetrics = [];

    /** @param list<SourceOutcome> $outcomes */
    private function recordOutcomes(array $outcomes): void
    {
        $this->deliveries[] = $outcomes;
    }

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-observation-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src', 0o700, true);
        mkdir($this->root . '/lib');
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"Lib\\\\":"lib/"}}}');
        file_put_contents($this->root . '/lib/Base.php', '<?php namespace Lib; class Base extends Ancestor {}');
        file_put_contents($this->root . '/lib/Ancestor.php', '<?php namespace Lib; class Ancestor {}');
        file_put_contents($this->root . '/src/A.php', "<?php\nclass A extends Lib\\Base { public Missing \$missing; }\nclass B {}");
    }

    protected function tearDown(): void
    {
        if (isset($this->invocation)) {
            $this->invocation->close();
        }
        if (isset($this->fixture)) {
            $this->fixture->close();
        }
        (new Filesystem())->remove([$this->root, $this->root . '-cache']);
    }

    #[Test]
    #[TestWith([MetricRequirement::Required])]
    #[TestWith([MetricRequirement::Optional])]
    public function itDetachesOneMeasuredRunBeforeReporting(MetricRequirement $requirement): void
    {
        $this->prepare();
        $run = $this->fixture->prepared()->runConfiguration;
        $pair = $this->invocation->analyze($run, $requirement);
        self::assertIsArray($pair);
        [$analysis, $observation] = $pair;
        self::assertInstanceOf(AnalysisObservation::class, $observation);
        self::assertTrue($observation->hasReuseProof());
        self::assertSame($analysis->measured->projectScope, $observation->scope->measurement);
        self::assertSame([2, 3], array_values($observation->roster->declarationLines));
        self::assertSame('external', $observation->graph->statusByFold['lib\base']);
        self::assertSame('unresolved', $observation->graph->statusByFold['missing']);
        self::assertSame('declared', $observation->graph->statusByFold['a']);
        self::assertArrayHasKey('Lib\Ancestor', $observation->install->answers);
        self::assertArrayHasKey('Missing', $observation->install->answers);
        $repository = WeakReference::create($analysis->measured->repository);
        $policy = $this->fixture->container()->get(LayerPolicyPreparationInterface::class);
        self::assertInstanceOf(ArchitecturePolicy::class, $policy);
        self::assertNull($policy->getPreparedConfiguration());
        unset($analysis, $pair);
        gc_collect_cycles();
        self::assertNull($repository->get());
        $assignments = $observation->assignments;
        $rows = iterator_to_array($assignments->assignments(), false);
        $why = $assignments->explain('A', 'default', 0);
        self::assertNotEmpty($rows);
        self::assertNotEmpty($why);
        (new Filesystem())->remove($this->root);
        self::assertSame($rows, iterator_to_array($assignments->assignments(), false));
        self::assertSame($why, $assignments->explain('A', 'default', 0));
        self::assertCount(2, $observation->graph->graph()->getAllDependencies());
        $this->expectException(LogicException::class);
        $this->invocation->analyze($run, $requirement);
    }

    #[Test]
    public function itPublishesOneMeasuredGraphAndRestoresItWithoutTheCheckoutInputs(): void
    {
        [$reader, $files, $id, $live] = $this->recordSnapshot();
        $this->fixture->close();
        (new Filesystem())->remove([$this->root . '/src', $this->root . '/lib', $this->root . '/composer.json']);
        $saved = $reader->fixed($files, $id);
        self::assertSame('before', $saved->publication->pin);
        self::assertEquals($live->roster->evidence['outcomes'], $saved->roster['outcomes']);
        self::assertSame($live->roster->declarationLines, $saved->roster['declarationLines']);
        self::assertEquals($live->install, $saved->install);
        self::assertEquals($live->graph->input, $saved->graph->input);
        self::assertSame($live->graph->statusByFold, $saved->graph->statusByFold);
        self::assertInstanceOf(AssignmentEvidence::class, $saved->assignments);
        self::assertTrue($live->assignments->equivalentTo($saved->assignments));
        self::assertSame($live->assignments->explain('A', 'default', 0), $saved->assignments->explain('A', 'default', 0));
    }

    #[Test]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith(['lexical'])]
    #[TestWith(['published'])]
    public function itFinishesAnalysisAndRefusesPublicationAfterAnEarlyWriteFailure(int|string $fault): void
    {
        $files = $this->prepareImage();
        $image = $files->beginImage();
        $pending = $this->unpublishedImage($image);
        $pending->expects(self::once())->method('append')->with('sources', self::isIterable())->willReturnCallback($image->append(...));
        $pending->expects(self::never())->method('seal');
        $recording = $this->recording($files, $pending);
        $run = $this->fixture->prepared()->runConfiguration;
        try {
            if (\is_int($fault)) {
                // Only this connection can see the uncommitted schema. Fail the header or the final source INSERT.
                $writer = (new ReflectionProperty($image, 'writer'))->getValue($image);
                self::assertInstanceOf(ImageDatabase::class, $writer);
                $db = (new ReflectionProperty($writer, 'db'))->getValue($writer);
                self::assertInstanceOf(SQLite3::class, $db);
                self::assertTrue($db->exec("CREATE TEMP TRIGGER refuse BEFORE INSERT ON records WHEN NEW.id = $fault BEGIN SELECT RAISE(ABORT, 'stop'); END"));
            }
            $pair = $this->invocation->analyze($run, MetricRequirement::Required, function (array $outcomes) use ($recording, $fault): void {
                $this->recordOutcomes($outcomes);
                $recording->sources(\is_int($fault) ? $outcomes : [self::oversizedSource($outcomes[0], $fault)]);
            });
            self::assertIsArray($pair);
            self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
            self::assertSame([$pair[1]->roster->evidence['outcomes']], $this->deliveries);
            self::assertSame($pair[0]->measured->projectScope, $pair[1]->scope->measurement);
            self::assertCount(1, $pair[1]->roster->evidence['outcomes']);
            try {
                $recording->publishAutomatic($pair[1], static function (): void {});
                self::fail('Published after a failed source transfer.');
            } catch (ImageWriteFailure $failure) {
                self::assertInstanceOf(\is_int($fault) ? DatabaseFailure::class : UnexpectedValueException::class, $failure->getPrevious());
                self::assertNull($recording->candidate);
                self::assertSame('pending', $recording->publicationState());
                if (\is_int($fault)) {
                    self::assertSame($fault - 1, $db->querySingle('SELECT count(*) FROM records'));
                }
            }
        } finally {
            $recording->discard();
        }
        self::assertSame([], $files->inventory());
    }

    private static function oversizedSource(SourceOutcome $source, string $field): SourceOutcome
    {
        $slot = $source->slot;
        $path = str_repeat('x', RecordLine::MAX_BYTES) . '/A.php';
        $oversized = new SourceSlot(
            $slot->correlation,
            $slot->ordinal,
            $field === 'lexical' ? AbsolutePath::fromString('/' . $path) : $slot->lexicalPath,
            $field === 'published' ? RelativePath::fromString($path) : $slot->publishedPath,
            $slot->binding,
        );
        $result = SourceOutcome::forResult($oversized, $source->failure, $source->proof);
        self::assertNotNull($result);

        return $result;
    }

    #[Test]
    public function itPropagatesAnUnrelatedCallbackFailureImmediately(): void
    {
        $failure = new RuntimeException('Producer failed.');
        $pending = self::createStub(PendingImageInterface::class);
        $pending->method('append')->willThrowException($failure);
        $files = self::createStub(ProjectFilesInterface::class);
        $files->method('beginImage')->willReturn($pending);
        $recording = new Recording($files, hash('sha256', 'build'), new AssignmentStream(), new InstallLimits(100_000, 10_000_000, 1_000_000));
        try {
            $this->expectExceptionObject($failure);
            $recording->sources([]);
        } finally {
            $recording->discard();
        }
    }

    #[Test]
    #[TestWith(['reinstall'])]
    #[TestWith(['replace'])]
    #[TestWith(['restore'])]
    public function itKeepsTheResultButRefusesAReplacedFormulaInstallation(string $change): void
    {
        $files = $this->prepareImage();
        $configurator = $this->fixture->container()->get(ComputedMetricConfiguratorInterface::class);
        self::assertInstanceOf(ComputedMetricConfiguratorInterface::class, $configurator);
        $definitions = (new ReflectionProperty($configurator, 'definitions'))->getValue($configurator);
        self::assertInstanceOf(ResolvedComputedMetricDefinitions::class, $definitions);
        if ($change !== 'reinstall') {
            $configurator->replace(new ResolvedComputedMetricDefinitions([]));
        }
        if ($change !== 'replace') {
            $configurator->replace($definitions);
        }
        $recording = new Recording($files, hash('sha256', 'binding'), new AssignmentStream(), self::limits());
        try {
            $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required, $recording);
            self::assertIsArray($pair);
            self::assertTrue($pair[0]->measured->isComplete());
            self::assertSame(CaptureRefusal::Observation, $pair[1]);
        } finally {
            $recording->discard();
        }
        self::assertSame([], $files->inventory());
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itCannotIssueATransferFromDetachedCallbackEvidence(bool $rebuild): void
    {
        $files = $this->prepareImage();
        $recording = new Recording($files, hash('sha256', 'binding'), new AssignmentStream(), self::limits());
        try {
            $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required, $recording->sources(...));
            self::assertIsArray($pair);
            $live = $pair[1];
            self::assertInstanceOf(AnalysisObservation::class, $live);
            if ($rebuild) {
                $live = new AnalysisObservation($live->scope, $live->roster, $live->graph, $live->assignments, $live->schedule, $live->install);
            }
            self::assertFalse((new ReflectionClass(MeasurementTransfer::class))->isInstantiable());
            self::assertNull((new ReflectionProperty($this->invocation, 'transfer'))->getValue($this->invocation));
            $this->expectException(LogicException::class);
            $recording->publishAutomatic($live, static function (): void {});
        } finally {
            $recording->discard();
            self::assertSame([], $files->inventory());
        }
    }

    #[Test]
    #[TestWith(['copied-scope'])]
    #[TestWith(['copied-roster'])]
    public function itRequiresTheLiveScopeAndRosterAtTransferIssue(string $fault): void
    {
        $files = $this->prepareImage($fault);
        $recording = new Recording($files, hash('sha256', 'binding'), new AssignmentStream(), self::limits());
        try {
            $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required, $recording);
            self::assertIsArray($pair);
            self::assertSame(CaptureRefusal::Binding, $pair[1]);
            self::assertTrue($pair[0]->measured->isComplete());
            $this->expectException(LogicException::class);
            $this->invocation->deliver($recording, static function (): void {});
        } finally {
            $recording->discard();
            self::assertSame([], $files->inventory());
        }
    }

    #[Test]
    #[TestWith(['definitions', 'prefix'])]
    #[TestWith(['subjects', 'prefix'])]
    #[TestWith(['values', 'prefix'])]
    #[TestWith(['values', 'skip'])]
    #[TestWith(['values', 'write'])]
    #[TestWith(['values', 'memory'])]
    #[TestWith(['values', 'cancel'])]
    public function itCannotSealAfterAnInterruptedMeasurementStream(string $relation, string $failure): void
    {
        $files = $this->prepareImage();
        $image = $files->beginImage();
        $pending = $this->unpublishedImage($image);
        $pending->method('append')->willReturnCallback($image->append(...));
        $pending->expects(self::never())->method('seal');
        $interruption = new RuntimeException('Cancelled.');
        $writing = false;
        $pending->method('appendMeasurements')->willReturnCallback(static function (string $name, iterable $rows) use ($relation, $image, $failure, &$writing): void {
            if (!\in_array($name, ['definitions', 'subjects', 'values'], true)) {
                self::fail('Unexpected relation.');
            }
            if ($relation !== $name) {
                $image->appendMeasurements($name, $rows);

                return;
            }
            if ($failure === 'skip') {
                return;
            }
            $writing = true;
            if ($failure === 'cancel') {
                $image->appendMeasurements($name, $rows);

                return;
            }
            foreach ($rows as $row) {
                $image->appendMeasurements($name, [$row]);
                if ($failure === 'memory') {
                    throw new ImageWriteFailure('Insufficient memory.');
                }
                if ($failure === 'write') {
                    $image->appendMeasurements($name, [$row]);
                }

                return;
            }
        });
        $recording = $this->recording($files, $pending);
        try {
            $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required, $recording);
            self::assertIsArray($pair);
            self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
            try {
                $this->invocation->deliver($recording, static function () use (&$writing, $failure, $interruption): void {
                    if ($writing && $failure === 'cancel') {
                        throw $interruption;
                    }
                });
                self::fail('Accepted an incomplete measurement stream.');
            } catch (RuntimeException $error) {
                if ($failure === 'cancel') {
                    self::assertSame($interruption, $error);
                } else {
                    self::assertInstanceOf(ImageWriteFailure::class, $error);
                    if ($failure === 'prefix' || $failure === 'skip') {
                        self::assertSame('Incomplete measurement transfer.', $error->getMessage());
                    }
                }
            }
            self::assertTrue($pair[0]->measured->isComplete());
            $this->expectException(LogicException::class);
            $recording->publishAutomatic($pair[1], static function (): void {});
        } finally {
            $recording->discard();
            self::assertSame([], $files->inventory());
        }
    }

    #[Test]
    #[TestWith(['released'])]
    #[TestWith(['other'])]
    #[TestWith(['repeat'])]
    #[TestWith(['missing'])]
    #[TestWith(['clone'])]
    #[TestWith(['reentry'])]
    #[TestWith(['discard'])]
    public function itBindsTheOriginalPairToExactlyOneRecording(string $scenario): void
    {
        if ($scenario === 'other') {
            unlink($this->root . '/src/A.php');
        }
        $files = $this->prepareImage();
        $recording = new Recording($files, hash('sha256', 'binding'), new AssignmentStream(), self::limits());
        $other = null;
        try {
            $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required, $recording);
            self::assertIsArray($pair);
            $live = $pair[1];
            self::assertInstanceOf(AnalysisObservation::class, $live);
            $transfer = (new ReflectionProperty($this->invocation, 'transfer'))->getValue($this->invocation);
            self::assertInstanceOf(MeasurementTransfer::class, $transfer);
            $cancel = static function (): void {};
            if ($scenario === 'released') {
                $copy = clone $pair[0];
                $original = WeakReference::create($pair[0]);
                unset($pair);
                gc_collect_cycles();
                self::assertNull($original->get());
                self::assertSame($copy->measured->projectScope, $live->scope->measurement);
            } elseif ($scenario === 'other') {
                $other = new Recording($files, hash('sha256', 'binding'), new AssignmentStream(), self::limits());
                self::assertSame([], $live->roster->evidence['outcomes']);
                $other->sources([]);
            } elseif ($scenario === 'discard') {
                $recording->discard();
            } elseif ($scenario === 'reentry') {
                $cancel = static function () use ($transfer, $recording): void {
                    $recording->measurements($transfer, static function (): void {});
                };
            } elseif ($scenario === 'repeat' || $scenario === 'clone') {
                $this->invocation->deliver($recording, $cancel);
            }
            $this->expectException(LogicException::class);
            if ($scenario === 'released') {
                $this->expectExceptionMessage('Missing live measurement pair.');
            }
            match ($scenario) {
                'missing' => $recording->publishAutomatic($live, $cancel),
                'clone' => $recording->publishAutomatic(clone $live, $cancel),
                'other' => $other?->pair($transfer),
                'repeat' => $recording->measurements($transfer, $cancel),
                default => $this->invocation->deliver($recording, $cancel),
            };
        } finally {
            $recording->discard();
            $other?->discard();
            self::assertSame([], $files->inventory());
        }
    }

    #[Test]
    #[TestWith(['views', false])]
    #[TestWith(['owners', false])]
    #[TestWith(['views', true])]
    #[TestWith(['outgoing', false])]
    #[TestWith(['outgoing', true])]
    public function itDiscardsInterruptedIndexTransfersWithoutLosingTheReport(string $section, bool $cancel): void
    {
        $files = $this->prepareImage();
        $image = $files->beginImage();
        $pending = $this->unpublishedImage($image);
        $state = new ArrayObject(['writing' => false]);
        $pending->method('append')->willReturnCallback(static function (string $name, iterable $rows) use ($image, $section, $state): void {
            $state['writing'] = $name === $section;
            if ($name === 'outgoing' && $name === $section) {
                foreach ($rows as $_) {
                    self::fail('Index yielded before checking cancellation and memory.');
                }
            }
            $image->append($name, $rows);
            $state['writing'] = false;
        });
        $pending->method('appendMeasurements')->willReturnCallback($image->appendMeasurements(...));
        $pending->expects(self::never())->method('seal');
        $failure = $cancel ? new RuntimeException('Cancelled.') : new ImageWriteFailure('Insufficient memory.');
        $pending->method('checkpoint')->willReturnCallback(static function (int $bytes) use ($state, $failure, $cancel): void {
            if ($state['writing'] === true && !$cancel) {
                self::assertGreaterThanOrEqual(0, $bytes);
                throw $failure;
            }
        });
        $recording = $this->recording($files, $pending);
        try {
            $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required, $recording);
            self::assertIsArray($pair);
            self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
            $this->invocation->deliver($recording, static function (): void {});
            try {
                $recording->publishAutomatic($pair[1], static function () use ($state, $failure, $cancel): void {
                    if ($state['writing'] === true && $cancel) {
                        throw $failure;
                    }
                });
                self::fail('Accepted an interrupted index transfer.');
            } catch (RuntimeException $error) {
                self::assertSame($failure, $error);
            }
            self::assertTrue($pair[0]->measured->isComplete());
            self::assertNotEmpty(iterator_to_array($pair[0]->measured->repository->allLogicalClasses(), false));
        } finally {
            $recording->discard();
            self::assertSame([], $files->inventory());
        }
    }

    #[Test]
    #[TestWith(['changed'])]
    #[TestWith(['missing'])]
    #[TestWith(['unconsumed'])]
    #[TestWith(['owner-code'])]
    #[TestWith(['owners'])]
    #[TestWith(['owner-short'])]
    #[TestWith(['moved'])]
    #[TestWith(['summary'])]
    #[TestWith(['measurement'])]
    #[TestWith(['outgoing-short'])]
    public function itRefusesAContradictorySealedImageBeforePublication(string $fault): void
    {
        $files = $this->prepareImage($fault === 'unconsumed' ? $fault : null);
        $image = $files->beginImage();
        $pending = $this->unpublishedImage($image);
        $pending->method('append')->willReturnCallback($image->append(...));
        $pending->method('appendMeasurements')->willReturnCallback($image->appendMeasurements(...));
        $pending->expects(self::once())->method('seal')->willReturnCallback(static function (string $suffix, Closure $terminal, Closure $validate, Closure $cancel) use ($image, $fault): ImageEnvelope {
            return $image->seal($suffix, $terminal, static function (ImageSessionInterface $session) use ($validate, $fault): void {
                $changed = self::alterReadback($session, $fault);
                if ($fault === 'changed') {
                    self::assertValidChangedSource($changed);
                }
                $validate($changed);
            }, $cancel);
        });
        $recording = $this->recording($files, $pending);
        try {
            $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required, $recording);
            self::assertIsArray($pair);
            self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
            $live = $pair[1];
            $this->invocation->deliver($recording, static function (): void {});
            try {
                $recording->publishAutomatic($live, static function (): void {});
                self::fail('Accepted contradictory evidence.');
            } catch (UnexpectedValueException $error) {
                if (str_starts_with($fault, 'owner') || $fault === 'outgoing-short') {
                    self::assertStringContainsString('differs from the accepted transfer', $error->getMessage());
                }
                self::assertNotNull($recording->candidate);
                self::assertSame('pending', $recording->publicationState());
            }
        } finally {
            $recording->discard();
        }
        self::assertSame([], $files->inventory());
    }

    /** Only the transfer digest binds the original correlation. The new token is valid in isolation. */
    private static function assertValidChangedSource(ImageSessionInterface $changed): void
    {
        $publication = Publication::read($changed->terminal(), null);
        $reader = new ObservationReader(self::limits(), $publication->build, new AssignmentStream());
        try {
            $restored = $reader->image($changed, $publication->project, $publication->id);
        } catch (UnexpectedValueException $error) {
            self::fail('Independent replay rejected the control: ' . $error->getMessage());
        }
        self::assertSame(str_repeat('x', 16), $restored->roster['outcomes'][0]->slot->correlation);
    }

    private function prepareImage(?string $foreign = null): ProjectFiles
    {
        if (!\extension_loaded('sqlite3')) {
            self::markTestSkipped('Requires ext-sqlite3.');
        }
        $this->prepare($foreign);

        return new ProjectFiles($this->fixture->prepared()->runConfiguration->projectRoot, AbsolutePath::fromString($this->root . '-cache'));
    }

    private static function limits(): InstallLimits
    {
        return new InstallLimits(100_000, 10_000_000, 1_000_000);
    }

    private function unpublishedImage(PendingImageInterface $image): PendingImageInterface&MockObject
    {
        $pending = self::createMock(PendingImageInterface::class);
        $pending->method('publicationState')->willReturnCallback($image->publicationState(...));
        $pending->expects(self::never())->method('publish');
        $pending->expects(self::once())->method('discard')->willReturnCallback($image->discard(...));

        return $pending;
    }

    private function recording(ProjectFiles $files, PendingImageInterface $pending): Recording
    {
        $storage = self::createMock(ProjectFilesInterface::class);
        $storage->expects(self::once())->method('beginImage')->willReturn($pending);
        $storage->method('projectKey')->willReturn($files->projectKey());

        return new Recording($storage, hash('sha256', 'build'), new AssignmentStream(), self::limits());
    }

    private static function withUnusedDemand(AnalysisObservation $live): AnalysisObservation
    {
        // Add the probe before transfer so all section digests still match.
        $install = $live->install;
        $extra = new InstallEvidence(
            $install->configured,
            $install->answers,
            [...$install->demands, $install->configured],
            $install->metadata,
            $install->reusable,
        );

        return new AnalysisObservation($live->scope, $live->roster, $live->graph, $live->assignments, $live->schedule, $extra);
    }

    #[Test]
    #[TestWith(['', 'inflated'])]
    #[TestWith([' class D {function go(){}}', 'inflated'])]
    #[TestWith([' class D {}', 'reduced'])]
    #[TestWith(['', 'omitted'])]
    #[TestWith(['', 'overflow'])]
    #[TestWith([' class D {} class E {function go(){}}', 'sample-present'])]
    #[TestWith([' class D {} class E {function go(){}}', 'sample-repeat'])]
    public function itChecksAbsenceTotalsBeyondTheThreeRecordedExamples(string $extra, string $fault): void
    {
        if (!\extension_loaded('sqlite3')) {
            self::markTestSkipped('Requires ext-sqlite3.');
        }
        file_put_contents($this->root . '/src/A.php', '<?php class A {} class B {} class C {}' . $extra);
        $this->computedMetrics['computed.cost'] = ['levels' => ['class'], 'formula' => 'm["complexity.wmc"] > 0 ? 1 : null'];
        [$reader, $files, $id] = $this->recordSnapshot(self::limits());
        $session = $files->hold($id)(hash('sha256', 'test-build'));
        $reader->image($session, $files->projectKey(), $id);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage(match ($fault) {
            'sample-present' => 'Value contradicts computed absence.',
            'sample-repeat' => 'Invalid computed absence sample.',
            default => 'Impossible computed absence count.',
        });
        $reader->image(self::alterReadback($session, $fault), $files->projectKey(), $id);
    }

    #[Test]
    public function itUnwindsOwnerRecordsWhileTheMismatchIsStillRetained(): void
    {
        if (!\extension_loaded('sqlite3')) {
            self::markTestSkipped('Requires ext-sqlite3.');
        }
        [$reader, $files, $id] = $this->recordSnapshot(self::limits());
        $source = $files->hold($id)(hash('sha256', 'test-build'));
        $session = self::createStub(ImageSessionInterface::class);
        $session->method('terminal')->willReturn($source->terminal());
        $closed = false;
        $session->method('records')->willReturnCallback(static function (string $section) use ($source, &$closed): iterable {
            if ($section !== 'owners') {
                yield from $source->records($section);

                return;
            }
            try {
                yield RecordLine::encode(['owners', -1, 0]);
            } finally {
                $closed = true;
            }
        });
        $previous = ini_set('zend.exception_ignore_args', '0');
        self::assertIsString($previous);
        try {
            $reader->image($session, $files->projectKey(), $id);
            self::fail('Accepted an inconsistent projection.');
        } catch (UnexpectedValueException $error) {
            self::assertStringContainsString('Owner projection contradicts', $error->getMessage());
            self::assertTrue($closed);
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
            $source->release();
        }
    }

    #[Test]
    #[TestWith(['owner-code'])]
    #[TestWith(['owners'])]
    #[TestWith(['owner-short'])]
    #[TestWith(['moved'])]
    #[TestWith(['summary'])]
    #[TestWith(['measurement'])]
    #[TestWith(['extra-site'])]
    #[TestWith(['changed-site'])]
    #[TestWith(['covered'])]
    #[TestWith(['measured-absence'])]
    #[TestWith(['empty-relations'])]
    #[TestWith(['definitions'])]
    #[TestWith(['subjects'])]
    #[TestWith(['values'])]
    #[TestWith(['quality'])]
    #[TestWith(['logical'])]
    #[TestWith(['outgoing-short'])]
    #[TestWith(['outgoing-extra'])]
    public function itRejectsMisplacedOrExtraRecordsDuringIndependentReplay(string $fault): void
    {
        if (!\extension_loaded('sqlite3')) {
            self::markTestSkipped('Requires ext-sqlite3.');
        }
        [$reader, $files, $id] = $this->recordSnapshot(self::limits());
        $session = $files->hold($id)(hash('sha256', 'test-build'));
        $changed = self::alterReadback($session, $fault);
        $this->expectException(UnexpectedValueException::class);
        if (str_starts_with($fault, 'owner')) {
            $this->expectExceptionMessage($fault === 'owner-short' ? 'Incomplete owner projection' : 'Owner projection contradicts');
        } elseif ($fault === 'extra-site') {
            $this->expectExceptionMessage('sites without declarations');
        } elseif ($fault === 'covered') {
            $this->expectExceptionMessage('Measured scope contradicts the recorded selection.');
        } elseif ($fault === 'measured-absence') {
            $this->expectExceptionMessage('Value contradicts computed absence.');
        } elseif ($fault === 'empty-relations') {
            $this->expectExceptionMessage('Incomplete measured declaration set.');
        } elseif ($fault === 'outgoing-short') {
            $this->expectExceptionMessage('Incomplete outgoing index.');
        } elseif ($fault === 'outgoing-extra') {
            $this->expectExceptionMessage('Outgoing index contradicts the graph.');
        }
        $reader->image($changed, $files->projectKey(), $id);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itReleasesAnOwnedImageOnDecodeFailureEvenWithRetainedCursors(bool $early): void
    {
        if (!\extension_loaded('sqlite3')) {
            self::markTestSkipped('Requires ext-sqlite3.');
        }
        [$reader, , $id] = $this->recordSnapshot(self::limits());
        $releases = 0;
        $files = new ProjectFiles(
            $this->fixture->prepared()->runConfiguration->projectRoot,
            AbsolutePath::fromString($this->root . '-cache'),
            registerExhaustion: static function () use (&$releases): Closure {
                return static function () use (&$releases): void {
                    ++$releases;
                    throw new RuntimeException('Cleanup failed.');
                };
            },
        );
        $session = $files->hold($id)(hash('sha256', 'test-build'));
        $records = $session->records('sources');
        self::assertInstanceOf(Traversable::class, $records);
        $cursor = new IteratorIterator($records);
        $cursor->rewind();
        self::assertTrue($cursor->valid());
        try {
            $reader->image($session, $files->projectKey(), 'wrong-id', expected: $early ? [] : null);
            self::fail('Accepted a mismatched image.');
        } catch (UnexpectedValueException $failure) {
            self::assertStringContainsString($early ? 'accepted transfer' : 'misplaced snapshot', $failure->getMessage());
        }
        $afterFailure = $releases;
        $session->release();
        self::assertSame([1, 1], [$afterFailure, $releases]);
        $this->expectException(DatabaseFailure::class);
        $session->verify();
    }

    private static function alterReadback(ImageSessionInterface $session, string $fault): ImageSessionInterface
    {
        if ($fault === 'unconsumed') {
            return $session;
        }
        $changed = self::createStub(ImageSessionInterface::class);
        $changed->method('terminal')->willReturn($session->terminal());
        $changed->method('measurements')->willReturnCallback(static function (string $relation) use ($session, $fault): iterable {
            if ($fault === 'empty-relations' && $relation !== 'definitions') {
                return;
            }
            if (!\in_array($relation, ['definitions', 'subjects', 'values'], true)) {
                self::fail('Unexpected measurement relation.');
            }
            $first = true;
            foreach ($session->measurements($relation) as $row) {
                if ($first && $fault === $relation) {
                    $first = false;
                    continue;
                }
                if ($fault === 'quality' && $relation === 'values') {
                    $row[5] = 3;
                }
                if ($fault === 'logical' && $relation === 'subjects' && $row[2] === 'class') {
                    $row[3] = 1;
                }
                yield $row;
            }
        });
        $changed->method('records')->willReturnCallback(static function (string $name) use ($session, $fault): iterable {
            if ($name === 'outgoing' && str_starts_with($fault, 'outgoing-')) {
                $rows = iterator_to_array($session->records($name), false);
                $run = array_pop($rows);
                self::assertNotNull($run);
                self::assertSame('run', RecordLine::decode($run)[0]);
                yield from $rows;
                if ($fault === 'outgoing-extra') {
                    yield $run;
                    yield $run;
                }

                return;
            }
            if ($fault === 'moved' && $name === 'scope') {
                return;
            }
            $site = null;
            foreach ($session->records($name) as $line) {
                if ($name === 'measurement' && str_starts_with($fault, 'sample-')
                    && RecordLine::decode($line) === ['sample', 'declaration:class:C@src/A.php']) {
                    $class = $fault === 'sample-present' ? 'E' : 'B';
                    $line = RecordLine::encode(['sample', 'declaration:class:' . $class . '@src/A.php']);
                }
                if ($fault === 'overflow' && $name === 'measurement' && RecordLine::decode($line)[0] === 'absence') {
                    yield RecordLine::encode(['absence', 'class', 'computed.cost', \PHP_INT_MAX, \PHP_INT_MAX]);
                    yield RecordLine::encode(['missing', 'complexity.wmc']);
                    continue;
                }
                if ($fault === 'omitted' && $name === 'measurement' && \in_array(RecordLine::decode($line)[0], ['absence', 'sample'], true)) {
                    continue;
                }
                if (($fault === 'inflated' || $fault === 'reduced') && $name === 'measurement') {
                    $row = RecordLine::decode($line);
                    if ($row[0] === 'absence') {
                        self::assertSame(['absence', 'class', 'computed.cost', 0, $fault === 'inflated' ? 3 : 4], $row);
                        $line = RecordLine::encode(['absence', 'class', 'computed.cost', 0, $fault === 'inflated' ? 4 : 3]);
                    }
                }
                if ($fault === 'empty-relations' && $name === 'measurement') {
                    $row = RecordLine::decode($line);
                    if ($row[0] === 'measurements') {
                        $empty = (new MeasurementDigest())->finish();
                        $line = RecordLine::encode([$row[0], $row[1], $row[2], $row[3], $empty, $empty]);
                    }
                }
                if ($fault === 'covered' && $name === 'measurement') {
                    $row = RecordLine::decode($line);
                    if ($row[0] === 'scope') {
                        self::assertSame('narrowed', $row[1]);
                        $line = RecordLine::encode(['scope', 'covered']);
                    }
                }
                if ($fault === 'extra-site' && $name === 'roster') {
                    $row = RecordLine::decode($line);
                    if ($row[0] === 'site') {
                        $site = $row;
                    }
                    if ($row[0] === 'end-roster') {
                        self::assertNotNull($site);
                        yield RecordLine::encode(['site', $site[1] . '#42', $site[2]]);
                        $line = RecordLine::encode(['end-roster', $row[1] + 1]);
                    }
                }
                if ($fault === 'missing' && $name === 'sources' && RecordLine::decode($line)[0] === 'source') {
                    continue;
                }
                if ($name === 'owners' && ($fault === 'owner-code' || $fault === 'owner-short')) {
                    $row = RecordLine::decode($line);
                    if ($row[0] === 'codes') {
                        if ($fault === 'owner-short') {
                            continue;
                        }
                        $bytes = base64_decode($row[2], true);
                        self::assertIsString($bytes);
                        $changed = substr($bytes, 0, 4) === pack('N', 2) ? 3 : 2;
                        $line = RecordLine::encode(['codes', $row[1], base64_encode(pack('N', $changed) . substr($bytes, 4))]);
                    }
                }
                if ($fault === 'changed' && $name === 'sources') {
                    $row = RecordLine::decode($line);
                    if ($row[0] === 'source') {
                        $row[1][0] = str_repeat('x', 16);
                        $line = RecordLine::encode($row);
                    }
                }
                if ($fault === 'changed-site' && $name === 'roster') {
                    $row = RecordLine::decode($line);
                    if ($row[0] === 'site' && $row[2] === 2) {
                        $line = RecordLine::encode(['site', $row[1], 42]);
                    }
                }
                yield $line;
            }
            if ($fault === 'moved' && $name === 'sources') {
                yield from $session->records('scope');
            }
            if ($fault === 'measured-absence' && $name === 'measurement') {
                yield RecordLine::encode(['absence', 'class', 'complexity.wmc', 0, 1]);
                yield RecordLine::encode(['sample', 'declaration:class:A@src/A.php']);
            }
            if ($name === $fault) {
                yield RecordLine::encode([$name, 1]);
            }
        });

        return $changed;
    }

    #[Test]
    public function itReplaysCappedPathsAndLowerBoundDepthsWithTheirOwnerEvidence(): void
    {
        if (!\extension_loaded('sqlite3')) {
            self::markTestSkipped('Requires ext-sqlite3.');
        }
        file_put_contents($this->root . '/src/A.php', '<?php class A extends Unknown {} function f(bool $b) {' . str_repeat('if ($b) { echo 1; }', 70) . '}');
        [$reader, $files, $id] = $this->recordSnapshot(self::limits());
        $session = $files->hold($id)(hash('sha256', 'test-build'));
        $reader->image($session, $files->projectKey(), $id);
        $keys = [];
        foreach ($session->measurements('definitions') as [$definition, , $key]) {
            $keys[$definition] = $key;
        }
        $facts = [];
        foreach ($session->measurements('values') as [, $definition, , $number, , $quality]) {
            $facts[$keys[$definition]] = [$number, $quality];
        }
        self::assertSame([NpathArithmetic::LIMIT, 3], $facts['complexity.npath']);
        self::assertSame([1, 2], $facts['design.dit']);
        self::assertSame([1, 0], $facts['design.dit-unresolved']);
    }

    #[Test]
    public function itJoinsWmcToTheExactDeclarationAndItsIncomingSite(): void
    {
        if (!\extension_loaded('sqlite3')) {
            self::markTestSkipped('Requires ext-sqlite3.');
        }
        file_put_contents($this->root . '/src/A.php', <<<'PHP'
            <?php
            class Zero {}
            class One { function run() {} }
            class Two { function choose(bool $b) { if ($b) return 1; return 2; } }
            class Caller { function useIt(Two $target) {} }
            PHP);
        [$reader, $files, $id] = $this->recordSnapshot(self::limits());
        $session = $files->hold($id)(hash('sha256', 'test-build'));
        $loaded = $reader->image($session, $files->projectKey(), $id);
        $key = null;
        foreach ($session->measurements('definitions') as [$definition, $level, $name]) {
            if ($level === 'class' && $name === 'complexity.wmc') {
                $key = $definition;
            }
        }
        self::assertNotNull($key);
        $subjects = [];
        foreach ($session->measurements('subjects') as [$subject, $canonical]) {
            $subjects[$subject] = $canonical;
        }
        $values = [];
        foreach ($session->measurements('values') as [$subject, $definition, , $number]) {
            if ($definition === $key) {
                $values[$subjects[$subject]] = $number;
            }
        }
        self::assertSame(0, $values['declaration:class:Zero@src/A.php']);
        self::assertSame(1, $values['declaration:class:One@src/A.php']);
        self::assertCount(1, $loaded->graph->input->dependencies);
        $site = $loaded->graph->input->dependencies[0];
        $target = $site->targetLogical()->toString();
        self::assertSame('Two', $target);
        foreach ($loaded->graph->input->declarations as $class) {
            if ($class->logical->symbolPath->toString() === $target) {
                self::assertSame(2, $values[$class->declaration->toCanonical()]);

                return;
            }
        }
        self::fail('Missing incoming target.');
    }

    #[Test]
    public function itVerifiesTheSealedImageAndIndependentlyReplaysItOffline(): void
    {
        if (!\extension_loaded('sqlite3')) {
            self::markTestSkipped('Requires ext-sqlite3.');
        }
        [$reader, $files, $id, $live] = $this->recordSnapshot(new InstallLimits(100_000, 10_000_000, 1_000_000));
        $this->fixture->close();
        (new Filesystem())->remove([$this->root . '/src', $this->root . '/lib', $this->root . '/composer.json']);
        $session = $files->hold($id)(hash('sha256', 'test-build'));
        $session->verify();
        $saved = $reader->image($session, $files->projectKey(), $id);
        $lease = WeakReference::create($session);
        unset($session);
        gc_collect_cycles();
        self::assertNull($lease->get(), 'Detached evidence retained the read budget and its session.');
        self::assertSame('before', $saved->publication->pin);
        self::assertEquals($live->roster->evidence['outcomes'], $saved->roster['outcomes']);
        self::assertEquals($live->install, $saved->install);
        self::assertEquals($live->graph->input, $saved->graph->input);
        self::assertInstanceOf(AssignmentEvidence::class, $saved->assignments);
        self::assertTrue($live->assignments->equivalentTo($saved->assignments));
        self::assertSame($live->assignments->explain('A', 'default', 0), $saved->assignments->explain('A', 'default', 0));
    }

    #[Test]
    #[TestWith(['sources'])]
    #[TestWith(['scope'])]
    #[TestWith(['schedule'])]
    #[TestWith(['roster'])]
    #[TestWith(['install'])]
    #[TestWith([RecordCursor::class, 'checkMemory'])]
    #[TestWith([ClosedInstall::class, '__construct'])]
    #[TestWith([GraphRecords::class, 'decode'])]
    #[TestWith([AssignmentStream::class, 'decode'])]
    #[TestWith([AssignmentStream::class, 'verifyCandidate'])]
    #[TestWith([GraphObservation::class, 'facts'])]
    #[TestWith([DetachedAssignments::class, 'verifyGraph'])]
    public function itPropagatesTheSessionRefusalFromEachReplayPhase(string $phase, ?string $method = null): void
    {
        if (!\extension_loaded('sqlite3')) {
            self::markTestSkipped('Requires ext-sqlite3.');
        }
        [$reader, $files, $id, $live] = $this->recordSnapshot(self::limits());
        $session = $files->hold($id)(hash('sha256', 'test-build'));
        $guarded = self::createMock(ImageSessionInterface::class);
        $guarded->method('terminal')->willReturn($session->terminal());
        $sections = new ArrayObject(['current' => '', 'last' => '', 'roster' => 'pending']);
        $guarded->method('records')->willReturnCallback(static function (string $name) use ($session, $sections): iterable {
            $sections['current'] = $name;
            $sections[$name] = 'started';
            yield from $session->records($name);
            $sections['last'] = $name;
            $sections['current'] = '';
        });
        $failure = new DatabaseFailure('Image read budget exhausted.');
        $guarded->method('checkpoint')->willReturnCallback(static function (int $bytes) use ($phase, $method, $sections, $failure): void {
            if ($method === null) {
                if ($bytes > 0 && $sections['current'] === $phase) {
                    throw $failure;
                }

                return;
            }
            if ($phase === GraphRecords::class && ($sections['last'] !== 'graph' || $sections['current'] !== '')) {
                return;
            }
            if ($phase === RecordCursor::class && ($sections['roster'] !== 'pending' || $bytes === 0)) {
                return;
            }
            // Select the owner without coupling the test to a number or ordering of allocations.
            foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                if (($frame['class'] ?? null) === $phase && $frame['function'] === $method) {
                    throw $failure;
                }
            }
        });
        $guarded->expects(self::once())->method('release')->willReturnCallback($session->release(...));
        $this->expectExceptionObject($failure);
        $reader->image($guarded, $files->projectKey(), $id, $method === 'verifyCandidate' ? $live : null);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itKeepsTheImageBudgetAfterTheLastRow(bool $candidate): void
    {
        if (!\extension_loaded('sqlite3')) {
            self::markTestSkipped('Requires ext-sqlite3.');
        }
        [$reader, $files, $id, $live] = $this->recordSnapshot(self::limits());
        $session = $files->hold($id)(hash('sha256', 'test-build'));
        $guarded = self::createMock(ImageSessionInterface::class);
        $guarded->method('terminal')->willReturn($session->terminal());
        $finished = false;
        $guarded->method('records')->willReturnCallback(static function (string $section) use ($session, &$finished): iterable {
            yield from $session->records($section);
            if ($section === 'views') {
                $finished = true;
            }
        });
        $failure = new DatabaseFailure('Insufficient memory for the snapshot image.');
        $guarded->method('checkpoint')->willReturnCallback(static function () use (&$finished, $failure): void {
            if ($finished) {
                throw $failure;
            }
        });
        $guarded->expects(self::once())->method('release')->willReturnCallback($session->release(...));
        $this->expectExceptionObject($failure);
        $reader->image($guarded, $files->projectKey(), $id, $candidate ? $live : null);
    }

    #[Test]
    #[TestWith(['namespace', 'Missing measured namespace population.'])]
    #[TestWith(['project', 'Expected one measured project.'])]
    public function itChecksAggregatePresenceBeyondConsistentPopulationDigests(string $drop, string $reason): void
    {
        file_put_contents($this->root . '/src/A.php', '<?php namespace Demo; echo 1;');
        [, $files, $id] = $this->recordSnapshot();
        $build = hash('sha256', 'test-build');
        $source = ($files->hold($id))($build);
        $subjects = $values = $ids = [];
        $population = new MeasurementDigest();
        $numbers = new MeasurementDigest();
        foreach ($source->measurements('subjects') as [$old, $key, $kind, $link, $metadata]) {
            self::assertNull($link);
            if ($kind === $drop) {
                continue;
            }
            $next = $ids[$old] = \count($subjects) + 1;
            $subjects[] = [$next, $key, $kind, null, $metadata];
            $population->add([$next, $key, $kind, null, RecordLine::decode($metadata)]);
        }
        foreach ($source->measurements('values') as $row) {
            if (isset($ids[$row[0]])) {
                $row[0] = $ids[$row[0]];
                $numbers->number(MeasurementValue::decode($row));
                $values[] = $row;
            }
        }
        $rows = iterator_to_array($source->records('measurement'), false);
        $header = RecordLine::decode($rows[0]);
        $header[4] = $population->finish();
        $header[5] = $numbers->finish();
        $rows[0] = RecordLine::encode(array_values($header));
        $copy = $this->repack($source, Publication::read($source->terminal(), null), 'measurement', $rows, compact('subjects', 'values'));
        $current = $this->current();
        self::assertTrue($current->fixed($copy, $id, $build, self::limits())->summary['complete']);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage($reason);
        $current->validate($copy, $id, $build, self::limits());
    }

    #[Test]
    public function itReplaysTheWholeGraphForOtherNeighborQuestions(): void
    {
        [, $files, $id] = $this->recordSnapshot();
        $build = hash('sha256', 'test-build');
        $strict = $this->current()->fixed($files, $id, $build, self::limits());
        $source = $files->hold($id)($build);
        $session = self::createMock(ImageSessionInterface::class);
        $session->method('terminal')->willReturn($source->terminal());
        $session->method('records')->willReturnCallback($source->records(...));
        $session->expects(self::never())->method('recordRange');
        $session->expects(self::once())->method('release')->willReturnCallback($source->release(...));
        $storage = self::createStub(ProjectFilesInterface::class);
        $storage->method('projectKey')->willReturn($files->projectKey());
        $storage->method('holdForQuery')->willReturn(static fn(): ImageSessionInterface => $session);
        $this->current()->questions($storage, $id, $build, self::limits(), static function (FixedQuestions $questions) use ($strict): void {
            foreach ([['depth' => 2], ['kind' => 'extends'], ['groupBy' => 'namespace:1']] as $options) {
                $arguments = ['class' => 'A'] + $options;
                self::assertSame($strict->ask('deps', $arguments, 2), $questions->ask('deps', $arguments, 2));
            }
            $args = ['class' => 'Base'];
            self::assertSame($strict->ask('dependents', $args, 2), $questions->ask('dependents', $args, 2));
        });
    }

    #[Test]
    public function itUsesOnlyRangesForDirectQuestionsAndPreservesShortNameErrors(): void
    {
        file_put_contents($this->root . '/src/Other.php', '<?php namespace One {class Same {}} namespace Two {class Same {}}');
        [, $files, $id] = $this->recordSnapshot();
        $build = hash('sha256', 'test-build');
        $strict = $this->current()->fixed($files, $id, $build, self::limits());
        $source = $files->hold($id)($build);
        $session = self::createMock(ImageSessionInterface::class);
        $session->method('terminal')->willReturn($source->terminal());
        $session->expects(self::once())->method('records')->with('summary')->willReturnCallback($source->records(...));
        $session->method('recordRange')->willReturnCallback($source->recordRange(...));
        $session->expects(self::once())->method('release')->willReturnCallback($source->release(...));
        $storage = self::createStub(ProjectFilesInterface::class);
        $storage->method('projectKey')->willReturn($files->projectKey());
        $storage->method('holdForQuery')->willReturn(static fn(): ImageSessionInterface => $session);
        $this->current()->questions($storage, $id, $build, self::limits(), static function (FixedQuestions $questions) use ($strict): void {
            foreach (['\\a', 'Base', 'Missing', 'B', 'Same', 'Absent', 'A'] as $name) {
                $arguments = ['class' => $name, 'depth' => 1, 'kind' => null, 'groupBy' => null];
                try {
                    $expected = $strict->ask('deps', $arguments, 1);
                } catch (InvalidArgumentException $expectedError) {
                    try {
                        $questions->ask('deps', $arguments, 1);
                        self::fail('Expected class resolution failure.');
                    } catch (InvalidArgumentException $actual) {
                        self::assertSame($expectedError->getMessage(), $actual->getMessage());
                    }
                    continue;
                }
                self::assertSame($expected, $questions->ask('deps', $arguments, 1));
            }
        });
    }

    #[Test]
    #[TestWith(['counts'])]
    #[TestWith(['read'])]
    #[TestWith(['decode'])]
    public function itClosesNestedOutgoingCursorsEvenWhenTheFailureIsRetained(string $fault): void
    {
        [, $files, $id] = $this->recordSnapshot();
        $build = hash('sha256', 'test-build');
        $source = $files->hold($id)($build);
        $session = self::createStub(ImageSessionInterface::class);
        $session->method('terminal')->willReturn($source->terminal());
        $session->method('records')->willReturnCallback($source->records(...));
        $cursors = new ArrayObject(['graph' => false, 'outgoing' => false]);
        $session->method('recordRange')->willReturnCallback(static function (string $section, int $first, int $count) use ($source, $cursors, $fault): iterable {
            $cursors[$section] = true;
            try {
                foreach ($source->recordRange($section, $first, $count) as $line) {
                    $row = RecordLine::decode($line);
                    if ($fault === 'counts' && $row[0] === 'counts') {
                        ++$row[1];
                        $line = RecordLine::encode($row);
                    }
                    if ($row[0] === 'edge') {
                        self::assertTrue($cursors['outgoing']);
                        if ($fault === 'read') {
                            throw new RuntimeException('Interrupted read.');
                        }
                        $line = "invalid\n";
                    }
                    yield $line;
                }
            } finally {
                $cursors[$section] = false;
            }
        });
        $storage = self::createStub(ProjectFilesInterface::class);
        $storage->method('projectKey')->willReturn($files->projectKey());
        $storage->method('holdForQuery')->willReturn(static fn(): ImageSessionInterface => $session);
        try {
            $this->current()->questions($storage, $id, $build, self::limits(), static fn(FixedQuestions $q): array => $q->ask('deps', ['class' => 'A'], 1));
            self::fail('Accepted a failed range read.');
        } catch (SnapshotReadFailure $error) {
            self::assertSame(['graph' => false, 'outgoing' => false], $cursors->getArrayCopy());
            self::assertStringContainsString('snapshot graph', $error->getMessage());
        } finally {
            $source->release();
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itHoldsOneImageOnlyForTheDurationOfTheQuestions(bool $fail): void
    {
        [, $files, $id] = $this->recordSnapshot();
        $build = hash('sha256', 'test-build');
        $source = ($files->hold($id))($build);
        $session = self::createMock(ImageSessionInterface::class);
        $session->method('terminal')->willReturn($source->terminal());
        $session->method('records')->willReturnCallback($source->records(...));
        $session->expects(self::once())->method('release')->willReturnCallback($source->release(...));
        $storage = self::createMock(ProjectFilesInterface::class);
        $storage->method('projectKey')->willReturn($files->projectKey());
        $storage->expects(self::once())->method('holdForQuery')->with($id)->willReturn(static fn(): ImageSessionInterface => $session);
        $storage->expects(self::never())->method('hold');
        $escaped = null;
        $failure = new RuntimeException('aborted by caller');
        try {
            $result = $this->current()->questions($storage, $id, $build, self::limits(), static function (FixedQuestions $questions) use (&$escaped, $fail, $failure): string {
                $escaped = $questions;
                $first = $questions->ask('assignment', ['class' => 'A'], 1);
                self::assertSame($first, $questions->ask('assignment', ['class' => 'A'], 1));
                if ($fail) {
                    throw $failure;
                }

                return $questions->summary['id'];
            });
            self::assertFalse($fail);
            self::assertSame($id, $result);
        } catch (RuntimeException $error) {
            self::assertTrue($fail);
            self::assertSame($failure, $error);
        }
        self::assertInstanceOf(FixedQuestions::class, $escaped);
        $this->expectException(LogicException::class);
        $escaped->ask('assignment', ['class' => 'A'], 1);
    }

    #[Test]
    #[TestWith(['0', false])]
    #[TestWith(['1', false])]
    #[TestWith(['0', true])]
    #[TestWith(['1', true])]
    public function itDetachesTheLoadedImageEvenWhenAnExceptionKeepsItsArguments(string $ignore, bool $readerFailure): void
    {
        [, $files, $id] = $this->recordSnapshot();
        $previous = ini_set('zend.exception_ignore_args', $ignore);
        self::assertIsString($previous);
        $loaded = null;
        try {
            $this->current()->questions($files, $id, hash('sha256', 'test-build'), self::limits(), static function (FixedQuestions $questions) use (&$loaded, $readerFailure): void {
                $questions->ask('assignment', ['class' => 'A'], 1);
                $stored = (new ReflectionProperty($questions, 'stored'))->getValue($questions);
                self::assertInstanceOf(StoredSnapshot::class, $stored);
                $loaded = WeakReference::create($stored->graph());
                if ($readerFailure) {
                    $questions->ask('invalid', [], 1);
                }

                throw new RuntimeException('caller failed');
            });
        } catch (RuntimeException|InvalidArgumentException $error) {
            self::assertSame($readerFailure ? 'Unknown snapshot question.' : 'caller failed', $error->getMessage());
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
        self::assertInstanceOf(WeakReference::class, $loaded);
        gc_collect_cycles();
        self::assertNull($loaded->get(), 'The scope retained the loaded image.');
        self::assertNotEmpty($error->getTrace());
    }

    #[Test]
    public function itRequiresThePayloadDigestForExportableSelectionsAndValidation(): void
    {
        [, $files, $id] = $this->recordSnapshot();
        $build = hash('sha256', 'test-build');
        $paths = glob($this->root . '-cache/snapshots/*/*.qmx');
        self::assertIsArray($paths);
        self::assertCount(1, $paths);
        $bytes = (string) file_get_contents($paths[0]);
        $original = ($files->hold($id))($build);
        $terminal = $original->terminal();
        $original->release();
        $publication = Publication::read($terminal, null);
        $replacement = $publication->terminal(str_repeat('0', 64));
        self::assertNotSame('', $terminal);
        self::assertStringEndsWith($terminal, $bytes);
        file_put_contents($paths[0], substr($bytes, 0, -\strlen($terminal)) . $replacement);
        $current = $this->current();
        $limits = self::limits();
        self::assertSame($id, $current->questions($files, $id, $build, $limits, static fn(FixedQuestions $q): string => $q->summary['id']));
        foreach ([$current->fixed(...), $current->validate(...)] as $strict) {
            try {
                $strict($files, $id, $build, $limits);
                self::fail('Accepted an incorrect payload digest.');
            } catch (UnexpectedValueException $error) {
                self::assertStringContainsString('digest', $error->getMessage());
            }
        }
    }

    #[Test]
    public function itKeepsIndependentAssignmentCursorsAliveAfterSelectionRelease(): void
    {
        [, $files, $id, $live] = $this->recordSnapshot();
        $current = $this->current();
        $build = hash('sha256', 'test-build');
        $selection = $current->fixed($files, $id, $build, self::limits());
        self::assertSame($selection->summary, $current->validate($files, $id, $build, self::limits())->summary);
        $expected = iterator_to_array($live->assignments->assignments(), false);
        self::assertNotEmpty($expected);
        $first = $selection->export()['assignments'];
        $second = $selection->export()['assignments'];
        $answer = $selection->ask('assignment', ['class' => 'A'], 1);
        self::assertSame($answer, $selection->ask('assignment', ['class' => 'A'], 1));
        self::assertSame([], $current->compare($files, $id, $id, $build, self::limits(), 1)['membership']['added']);
        unset($selection);
        foreach ($first as $row) {
            self::assertSame($expected[0], $row);
            break;
        }
        self::assertSame($expected, iterator_to_array($second, false));
        self::assertSame($expected, iterator_to_array($first, false));
    }

    #[Test]
    #[TestWith(['views'])]
    #[TestWith(['graph'])]
    public function itRefusesTheFirstUseOfAnIncompleteSectionWithoutRetry(string $section): void
    {
        [, $files, $id] = $this->recordSnapshot();
        $current = $this->current();
        $build = hash('sha256', 'test-build');
        $source = ($files->hold($id))($build);
        $rows = iterator_to_array($source->records($section), false);
        self::assertNotEmpty(array_pop($rows));
        $copy = $this->repack($source, Publication::read($source->terminal(), null), $section, $rows);
        $selection = $current->fixed($copy, $id, $build, self::limits());
        self::assertSame($id, $selection->summary['id']);
        if ($section === 'views') {
            self::assertNotEmpty(iterator_to_array($selection->graphExport()['nodes'], false));
            self::assertEquals($selection->graph(), $selection->graph());
        }
        for ($i = 0; $i < 2; ++$i) {
            try {
                $selection->export();
                self::fail('Returned an incomplete export.');
            } catch (SnapshotReadFailure $failure) {
                self::assertNotSame('', $failure->getMessage());
            }
        }
        $this->expectException(UnexpectedValueException::class);
        $current->validate($copy, $id, $build, self::limits());
    }

    private function current(): CurrentSnapshot
    {
        return new CurrentSnapshot(self::createStub(Discovery::class), self::createStub(InstallObservationInterface::class), new AssignmentStream());
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itKeepsNamespaceFiltersAvailableAfterViewAdmissionFails(bool $queryFirst): void
    {
        [, $files, $id] = $this->recordSnapshot();
        $build = hash('sha256', 'test-build');
        $source = ($files->hold($id))($build);
        $rows = iterator_to_array($source->records('views'), false);
        self::assertNotEmpty(array_pop($rows));
        $copy = $this->repack($source, Publication::read($source->terminal(), null), 'views', $rows);
        $current = $this->current();
        $args = ['groupBy' => 'namespace:1', 'from' => '(global)', 'to' => '(global)'];
        $expected = $current->fixed($files, $id, $build, self::limits())->ask('edges', $args, 1);
        $selection = $current->fixed($copy, $id, $build, self::limits());
        if ($queryFirst) {
            self::assertSame($expected, $selection->ask('edges', $args, 1));
        }
        try {
            // Resolving a class filter would warm the graph names in both cases.
            $selection->ask('assignment', [], 1);
            self::fail('Accepted incomplete views.');
        } catch (SnapshotReadFailure $failure) {
            self::assertStringContainsString('views', $failure->getMessage());
        }
        self::assertSame($expected, $selection->ask('edges', $args, 1));
        $this->expectExceptionMessage('Snapshot view loading already failed.');
        $selection->ask('assignment', [], 1);
    }

    #[Test]
    public function itDropsEachInstallationBeforeAdmittingItsOwnViewAnswers(): void
    {
        [, $files, $id] = $this->recordSnapshot();
        $build = hash('sha256', 'test-build');
        $opened = 0;
        $open = function (string $version) use ($files, $id, &$opened): ImageSessionInterface {
            $source = ($files->hold($id))($version);
            $session = self::createStub(ImageSessionInterface::class);
            $session->method('terminal')->willReturn($source->terminal());
            $session->method('release')->willReturnCallback($source->release(...));
            $proof = null;
            $session->method('checkpoint')->willReturnCallback(static function () use (&$proof): void {
                if ($proof !== null) {
                    return;
                }
                foreach (debug_backtrace(0) as $frame) {
                    if (($frame['class'] ?? null) === ClosedInstall::class && $frame['function'] === '__construct') {
                        $installation = $frame['args'][0] ?? null;
                        self::assertInstanceOf(InstallEvidence::class, $installation);
                        $proof = WeakReference::create($installation);
                        break;
                    }
                }
            });
            $session->method('records')->willReturnCallback(static function (string $name) use ($source, &$proof, &$opened): iterable {
                if ($name === 'views') {
                    self::assertNotNull($proof);
                    self::assertNull($proof->get(), 'The current operand retained its private installation through view hydration.');
                    ++$opened;
                }

                return $source->records($name);
            });

            return $session;
        };
        $storage = self::createStub(ProjectFilesInterface::class);
        $storage->method('projectKey')->willReturn($files->projectKey());
        $storage->method('holdPair')->willReturn([$open, $open]);
        $this->current()->compare($storage, $id, $id, $build, self::limits(), 1);
        self::assertGreaterThanOrEqual(2, $opened);
    }

    #[Test]
    #[TestWith(['graph'])]
    #[TestWith(['views'])]
    #[TestWith(['graph', true])]
    #[TestWith(['views', true])]
    public function itKeepsMemoryAdviceWithoutPublishingInternalDiagnostics(string $section, bool $sqlite = false): void
    {
        [, $files, $id] = $this->recordSnapshot();
        $build = hash('sha256', 'test-build');
        $source = ($files->hold($id))($build);
        $session = self::createStub(ImageSessionInterface::class);
        $session->method('terminal')->willReturn($source->terminal());
        $session->method('release')->willReturnCallback($source->release(...));
        $session->method('records')->willReturnCallback(static function (string $name) use ($source, $section, $sqlite): iterable {
            if ($section === $name) {
                if ($sqlite) {
                    DatabaseFailure::checked(static fn() => throw new SQLite3Exception('private-image-name', 7));
                }
                throw new DatabaseFailure('private-image-name: Check PHP memory_limit.');
            }

            return $source->records($name);
        });
        $storage = self::createStub(ProjectFilesInterface::class);
        $storage->method('projectKey')->willReturn($files->projectKey());
        $storage->method('hold')->willReturn(static fn(): ImageSessionInterface => $session);
        $selection = $this->current()->fixed($storage, $id, $build, self::limits());
        try {
            $selection->export();
            self::fail('Expected a deferred storage refusal.');
        } catch (SnapshotReadFailure $failure) {
            self::assertStringContainsString($sqlite ? 'memory for SQLite' : 'memory_limit', $failure->getMessage());
            self::assertStringNotContainsString('private-image-name', $failure->getMessage());
        }
    }

    #[Test]
    public function itNeverAuthorizesRefreshOnContextMemoryRefusal(): void
    {
        [, $files, , $live] = $this->recordSnapshot();
        $before = $files->inventory();
        $codec = self::createMock(AssignmentRecordsInterface::class);
        $codec->expects(self::once())->method('hydrate')->willThrowException(new RuntimeException('Insufficient memory. Check PHP memory_limit.'));
        $current = new CurrentSnapshot(self::createStub(Discovery::class), self::createStub(InstallObservationInterface::class), $codec);
        $limit = (string) \ini_get('memory_limit');
        try {
            $current->select(
                $files,
                hash('sha256', 'test-build'),
                self::limits(),
                $this->fixture->prepared()->runConfiguration,
                $live->scope,
                RosterFreshness::Fast,
                static function (): void {},
            );
            self::fail('Returned a refresh reason for a valid snapshot.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('memory_limit', $error->getMessage());
        } finally {
            ini_set('memory_limit', $limit);
        }
        self::assertSame($before, $files->inventory());
    }

    #[Test]
    public function itRefusesAnotherBuildsSnapshotBeforeReadingItsBody(): void
    {
        [, $files, $id] = $this->recordSnapshot();
        $reader = new ObservationReader(new InstallLimits(100_000, 10_000_000, 1_000_000), hash('sha256', 'later-build'), new AssignmentStream());
        $this->expectExceptionObject(new UnexpectedValueException('Incompatible snapshot: another QMX build or PHP runtime created it. Create a new snapshot, or read this one with that build.'));
        $reader->fixed($files, $id);
    }

    #[Test]
    #[TestWith(['["schedule",true,false,true]', '["schedule",false,true,true]'])]
    #[TestWith(['["schedule",true,false,true]', '["schedule",true,true,true]'])]
    #[TestWith(['["question","class:B"]', '["question","class:A"]'])]
    #[TestWith(['["question","class:B"]', '["question","class:Missing"]'])]
    #[TestWith(['["question","class:B"]', '["question","B"]'])]
    #[TestWith(["[\"question\",\"class:B\"]\n", ''])]
    #[TestWith(['["observed","B",false]', '["observed","B",true]'])]
    #[TestWith(['"B"', '"Ghost"'])]
    #[TestWith(['["value","Lib\\\\Base"]', '["value","Lib\\\\Foreign"]'])]
    #[TestWith(['["context","B",true,true,0', '["context","B",true,true,1'])]
    #[TestWith(['["assignments",4,1,0,100000000]', '["assignments",0,1,0,100000000]'])]
    #[TestWith(['root', 'different'])]
    #[TestWith(['scope', 'Include'])]
    #[TestWith(['installation', 'other'])]
    #[TestWith(['project', 'other'])]
    public function itRefusesInconsistentAssignmentsEvenWithRecomputedChecksums(string $before, string $after): void
    {
        [$reader, $files, $id] = $this->recordSnapshot();
        $saved = $reader->fixed($files, $id);
        $publication = $saved->publication;
        $section = match ($before) {
            'root', 'scope' => 'scope',
            'installation', 'project' => 'install',
            default => str_contains($before, 'schedule') || str_contains($before, 'question') ? 'schedule' : 'views',
        };
        $scope = $saved->scope;
        if ($before === 'scope' || $before === 'root') {
            array_splice($scope, $before === 'scope' ? 5 : 1, 1, [$before === 'scope' ? $after : [$this->root . '/' . $after]]);
            $publication = new Publication(
                $publication->project,
                ScopeRecord::key($scope),
                $publication->build,
                $id,
                $publication->created,
                $publication->category,
                $publication->pin,
            );
            $index = $before === 'scope' ? 0 : 1;
            $before = RecordLine::encode(iterator_to_array(ScopeRecord::rows($saved->scope), false)[$index]);
            $after = RecordLine::encode(iterator_to_array(ScopeRecord::rows($scope), false)[$index]);
            $this->expectExceptionMessage('Snapshot scope contradicts the measured selection.');
        }
        $source = ($files->hold($id))($publication->build);
        $lines = $source->records($section);
        if ($section === 'install') {
            $tags = [$before === 'project' ? 'project' : 'path', 'discovery'];
            $original = $before === 'project' ? $saved->install->metadata['project'][0][0] : $scope[1][0];
            $changed = $replacement = [];
            foreach ($lines as $line) {
                $row = RecordLine::decode($line);
                if (\in_array($row[0], $tags, true) && $row[1] === $original) {
                    $changed[] = $row[0];
                    $row[1] = $this->root . '/' . $after;
                }
                $replacement[] = RecordLine::encode($row);
            }
            self::assertEqualsCanonicalizing($tags, $changed);
            $this->expectExceptionMessage('Snapshot scope contradicts the measured selection.');
        } else {
            $replacement = self::mutateBody($lines, $before, $after);
        }
        $copy = $this->repack($source, $publication, $section, $replacement);
        $this->expectException(UnexpectedValueException::class);
        $reader->fixed($copy, $id);
    }

    /**
     * @param list<string> $replacement
     * @param array{subjects?:list<array{int,string,string,?int,string}>,values?:list<array{int,int,int,int|float|null,?string,int}>} $relations
     */
    private function repack(ImageSessionInterface $source, Publication $publication, string $section, array $replacement, array $relations = []): ProjectFiles
    {
        $files = new ProjectFiles(AbsolutePath::fromString($this->root), AbsolutePath::fromString($this->root . '-cache/copy'));
        $image = $files->beginImage();
        $noop = static function (): void {};
        try {
            foreach (['sources', 'scope', 'schedule', 'roster', 'install', 'graph', 'views', 'measurement', 'summary', 'owners', 'outgoing'] as $name) {
                $image->append($name, $name === $section ? $replacement : $source->records($name));
            }
            foreach (['definitions', 'subjects', 'values'] as $relation) {
                $image->appendMeasurements($relation, $relations[$relation] ?? $source->measurements($relation));
            }
            $receipt = $image->seal($publication->suffix(), $publication->terminal(...), $noop, $noop);
            $image->publish($receipt, $noop);
        } finally {
            $image->discard();
            $source->release();
        }

        return $files;
    }

    #[Test]
    public function itTrimsOnlyAfterTheSixthAutomaticPublicationSucceeds(): void
    {
        [$reader, $files, $pin] = $this->recordSnapshot();
        // All six automatic publications must have the same configuration locator.
        file_put_contents($this->root . '/qmx.yaml', "only_rules: [architecture.layer-violation]\n");
        $build = hash('sha256', 'test-build');
        $publish = function (string $version, ?RuntimeException $cancel = null) use ($files): string {
            [$recording, $live] = $this->automatic($files, $version);
            try {
                $id = $recording->publishAutomatic($live, static function () use ($cancel): void {
                    if ($cancel !== null) {
                        throw $cancel;
                    }
                });
                self::assertNull($recording->maintenanceWarning);

                return $id;
            } finally {
                $recording->discard();
            }
        };
        $first = $publish(hash('sha256', 'old-build'));
        for ($i = 0; $i < 4; ++$i) {
            $publish($build);
        }
        $before = $files->inventory();
        self::assertCount(6, $before);
        $cancel = new RuntimeException('Cancelled before link.');
        try {
            $publish($build, $cancel);
            self::fail('Cancellation ignored');
        } catch (RuntimeException $error) {
            self::assertSame($cancel, $error);
        }
        self::assertSame($before, $files->inventory());
        $last = $publish($build);
        self::assertSame([1, 3, 4, 5, 6, 7], array_keys($files->inventory()));
        self::assertSame('before', $reader->fixed($files, $pin)->publication->pin);
        self::assertSame('Automatic', $reader->fixed($files, $last)->publication->category->name);
        $this->expectException(RuntimeException::class);
        $files->hold($first);
    }

    #[Test]
    public function itReturnsTheCommittedIdWithASeparateMaintenanceWarning(): void
    {
        [$reader, $files] = $this->recordSnapshot();
        $old = $this->root . '-cache/snapshots/' . $files->projectKey() . '/1-' . $files->inventory()[1]['suffix'];
        file_put_contents($old, "damaged\n");
        [$recording, $live] = $this->automatic($files, hash('sha256', 'test-build'));
        try {
            $id = $recording->publishAutomatic($live, static function (): void {});
        } finally {
            $recording->discard();
        }
        self::assertNotNull($recording->maintenanceWarning);
        self::assertSame($id, $reader->fixed($files, $id)->publication->id);
        self::assertSame("damaged\n", file_get_contents($old));
    }

    /** @return array{Recording, AnalysisObservation} */
    private function automatic(ProjectFiles $files, string $build): array
    {
        $this->invocation->close();
        $this->fixture->close();
        $this->prepare();
        $recording = new Recording($files, $build, new AssignmentStream(), self::limits());
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required, $recording);
        self::assertIsArray($pair);
        self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
        $this->invocation->deliver($recording, static function (): void {});

        return [$recording, $pair[1]];
    }

    /** @return array{ObservationReader, ProjectFiles, string, AnalysisObservation} */
    private function recordSnapshot(?InstallLimits $imageLimits = null): array
    {
        $this->prepare();
        $run = $this->fixture->prepared()->runConfiguration;
        $files = new ProjectFiles($run->projectRoot, AbsolutePath::fromString($this->root . '-cache'));
        $build = hash('sha256', 'test-build');
        $recording = new Recording($files, $build, new AssignmentStream(), $imageLimits ?? self::limits());
        try {
            $pair = $this->invocation->analyze($run, MetricRequirement::Required, $recording);
            self::assertIsArray($pair);
            self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
            $live = $pair[1];
            $repository = WeakReference::create($pair[0]->measured->repository);
            $this->invocation->deliver($recording, static function (): void {});
            unset($pair);
            gc_collect_cycles();
            self::assertNull($repository->get());
            $id = $recording->publish($live, 'before', static function (): void {})->summary['id'];
        } finally {
            $recording->discard();
        }
        $reader = new ObservationReader(new InstallLimits(100_000, 10_000_000, 1_000_000), $build, new AssignmentStream());

        return [$reader, $files, $id, $live];
    }

    /**
     * @param iterable<string> $lines
     *
     * @return list<string>
     */
    private static function mutateBody(iterable $lines, string $before, string $after): array
    {
        $result = [];
        $changed = $skip = false;
        foreach ($lines as $line) {
            if ($before === '["assignments",4,1,0,100000000]') {
                $skip = match (RecordLine::decode($line)[0]) {
                    'observed', 'assignment' => true,
                    'view' => false,
                    default => $skip,
                };
                if ($skip) {
                    continue;
                }
            }
            $changed = $changed || str_contains($line, $before);
            $line = str_replace($before, $after, $line);
            if ($before === '["observed","B",false]') {
                $line = str_replace('["assignment","B","default",false]', '["assignment","B","default",true]', $line);
            }
            if ($line !== '') {
                $result[] = $line;
            }
            if (str_starts_with($line, '["context","B",true,true,1')) {
                $result[] = RecordLine::encode(['value', 'GhostAttribute']);
            }
        }
        self::assertTrue($changed, 'Expected mutation target in the encoded snapshot.');

        return $result;
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itDeliversTheFinalRosterOnceBeforeRules(bool $empty): void
    {
        if ($empty) {
            unlink($this->root . '/src/A.php');
        }
        $logger = new RecordingLogger();
        $this->prepare(preparationLogger: $logger);
        $pair = $this->invocation->analyze(
            $this->fixture->prepared()->runConfiguration,
            MetricRequirement::Required,
            function (array $outcomes) use ($logger): void {
                $logger->debug('Received outcomes');
                $this->recordOutcomes($outcomes);
            },
        );
        self::assertIsArray($pair);
        self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
        self::assertSame([$pair[1]->roster->evidence['outcomes']], $this->deliveries);
        self::assertCount($empty ? 0 : 1, $this->deliveries[0]);
        $events = ['Received outcomes', 'Starting analysis phase'];
        self::assertSame($events, array_values(array_intersect(array_column($logger->records, 'message'), $events)));
    }

    #[Test]
    public function itReleasesPreparationAndPropagatesConsumerExceptions(): void
    {
        $this->prepare();
        $failure = new RuntimeException('stop capture');
        try {
            $this->invocation->analyze(
                $this->fixture->prepared()->runConfiguration,
                MetricRequirement::Required,
                static fn(array $outcomes) => throw $failure,
            );
            self::fail('Expected consumer failure.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        $policy = $this->fixture->container()->get(LayerPolicyPreparationInterface::class);
        self::assertInstanceOf(ArchitecturePolicy::class, $policy);
        self::assertNull($policy->getPreparedConfiguration());
    }

    #[Test]
    #[TestWith(['issuer'])]
    #[TestWith(['graph'])]
    #[TestWith(['policy'])]
    #[TestWith(['builder'])]
    public function itRefusesASeparateReaderEvenWithoutLookups(string $foreign): void
    {
        file_put_contents($this->root . '/src/A.php', '<?php function f() {}');
        $this->prepare($foreign);
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required, $this->recordOutcomes(...));
        if ($foreign === 'builder') {
            self::assertSame([], $this->deliveries);
            self::assertSame(CaptureRefusal::Binding, $pair);

            return;
        }
        self::assertIsArray($pair);
        self::assertSame(CaptureRefusal::Binding, $pair[1]);
    }

    #[Test]
    public function itReleasesTheAcceptedGenerationWhenLatePublicationThrows(): void
    {
        $failure = new RuntimeException('late log failure');
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with('Analysis complete', self::isArray())->willThrowException($failure);
        $this->prepare(logger: $logger);
        try {
            $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required);
            self::fail('Expected publication failure.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        $policy = $this->fixture->container()->get(LayerPolicyPreparationInterface::class);
        self::assertInstanceOf(ArchitecturePolicy::class, $policy);
        self::assertNull($policy->getPreparedConfiguration());
    }

    #[Test]
    public function itDistinguishesPreflightExhaustionFromAnUnrelatedGraphBuilder(): void
    {
        file_put_contents($this->root . '/composer.json', str_repeat(' ', 1_000_000), \FILE_APPEND);
        $this->prepare(bytes: 1_000_000);
        $outcome = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required);
        self::assertSame(CaptureRefusal::InstallationLimit, $outcome);
    }

    #[Test]
    public function itDeclinesTheDocumentFirstWhenBothPreflightAllowancesAreExhausted(): void
    {
        $this->prepare(entries: 1);
        $outcome = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required);
        self::assertSame(CaptureRefusal::Observation, $outcome);
    }

    #[Test]
    public function itKeepsTheFinalAnalysisWhenTheRosterDoesNotFit(): void
    {
        $classes = array_map(static fn(int $i): string => "class Example$i {}", range(1, 150));
        file_put_contents($this->root . '/src/A.php', '<?php ' . implode("\n", $classes));
        $this->prepare(entries: 200);
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required);
        self::assertIsArray($pair);
        self::assertSame(CaptureRefusal::Observation, $pair[1]);
        self::assertTrue($pair[0]->measured->isComplete());
        $policy = $this->fixture->container()->get(LayerPolicyPreparationInterface::class);
        self::assertInstanceOf(ArchitecturePolicy::class, $policy);
        self::assertNull($policy->getPreparedConfiguration());
    }

    #[Test]
    public function itCapturesOnlySurvivorsAfterTraitRetryWithoutClaimingReuse(): void
    {
        file_put_contents($this->root . '/src/Broken.php', '<?php trait T {} enum Broken { use T { x as y; } public function f(Absent $p) {} }');
        $this->prepare();
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required, $this->recordOutcomes(...));
        self::assertIsArray($pair);
        self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
        self::assertSame([$pair[1]->roster->evidence['outcomes']], $this->deliveries);
        self::assertFalse($pair[1]->hasReuseProof());
        self::assertSame(['src/Broken.php'], $pair[1]->roster->evidence['removedPaths']);
        self::assertArrayNotHasKey('broken', $pair[1]->graph->statusByFold);
        self::assertArrayNotHasKey('Absent', $pair[1]->install->answers);
        self::assertCount(2, $pair[1]->roster->declarationLines);
    }

    #[Test]
    public function itRetainsProvedParseFailuresAlongsideSuccessfulDeclarations(): void
    {
        file_put_contents($this->root . '/src/Invalid.php', '<?php class Invalid {');
        $this->prepare();
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required);
        self::assertIsArray($pair);
        self::assertFalse($pair[0]->measured->isComplete());
        self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
        self::assertTrue($pair[1]->hasReuseProof());
        self::assertCount(2, $pair[1]->roster->evidence['outcomes']);
        self::assertCount(2, $pair[1]->roster->declarationLines);
    }

    #[Test]
    public function itCapturesTheWorkerRosterWithCacheEnabled(): void
    {
        if (WorkerPool::unavailableCapability() !== null) {
            self::markTestSkipped('Parallel worker transport is unavailable.');
        }
        for ($i = 1; $i <= 100; ++$i) {
            file_put_contents($this->root . "/src/C$i.php", "<?php class C$i {}");
        }
        $workers = new RecordingLogger();
        $this->prepare(workers: $workers);
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Optional);
        self::assertIsArray($pair);
        self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
        self::assertCount(101, $pair[1]->roster->evidence['outcomes']);
        self::assertCount(102, $pair[1]->roster->declarationLines);
        $this->assertWorkerRun($workers, 101, []);
        self::assertTrue($pair[0]->measured->isComplete());
        self::assertCount(101, $pair[0]->measured->coverage->analyzedFiles);
        self::assertTrue($pair[1]->hasReuseProof());
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['1'])]
    public function itDetachesWorkerAndFallbackResultsTogether(string $ignore): void
    {
        if (WorkerPool::unavailableCapability() !== null) {
            self::markTestSkipped('Parallel worker transport is unavailable.');
        }
        // Xdebug develop retains stack arguments from the interrupted submission.
        if (\function_exists('xdebug_info') && \in_array('develop', xdebug_info('mode'), true)) {
            $this->runWithoutXdebug();

            return;
        }
        file_put_contents($this->root . '/src/Caller.php', '<?php class Caller extends A {}');
        $workers = new RecordingLogger();
        $this->prepareInterruptedBatch($workers);
        $previous = ini_set('zend.exception_ignore_args', $ignore);
        self::assertNotFalse($previous);
        try {
            $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Optional, $this->recordOutcomes(...));
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
        $this->assertWorkerRun($workers, 2, ['Parallel worker replacement failed; processing 1 remaining files sequentially: interrupted submission']);
        self::assertIsArray($pair);
        [$analysis, $observation] = $pair;
        self::assertInstanceOf(AnalysisObservation::class, $observation);
        self::assertSame([$observation->roster->evidence['outcomes']], $this->deliveries);
        self::assertTrue($analysis->measured->isComplete());
        $paths = [RelativePath::fromString('src/A.php'), RelativePath::fromString('src/Caller.php')];
        self::assertEquals($paths, $analysis->measured->coverage->analyzedFiles);
        $repository = WeakReference::create($analysis->measured->repository);
        unset($analysis, $pair);
        gc_collect_cycles();
        self::assertNull($repository->get());
        (new Filesystem())->remove($this->root);
        self::assertTrue($observation->hasReuseProof());
        self::assertEquals($paths, $observation->roster->coverage['analyzedFiles']);
        self::assertSame([], $observation->roster->coverage['failures']);
        self::assertCount(2, $observation->roster->evidence['outcomes']);
        foreach ($observation->roster->evidence['outcomes'] as $index => $outcome) {
            self::assertSame($index, $outcome->slot->ordinal);
            self::assertEquals($paths[$index], $outcome->slot->publishedPath);
            self::assertNotNull($outcome->proof);
        }
        self::assertCount(3, $observation->roster->declarationLines);
        self::assertSame('declared', $observation->graph->statusByFold['caller']);
        self::assertSame('external', $observation->graph->statusByFold['lib\base']);
        self::assertArrayHasKey('Lib\Ancestor', $observation->install->answers);
        self::assertNotEmpty($observation->assignments->explain('Caller', 'default', 0));
    }

    private function runWithoutXdebug(): void
    {
        self::assertFalse(getenv('QMX_OBSERVATION_CHILD'), 'Xdebug develop is still active in the lifetime test child.');
        $root = \dirname(__DIR__, 4);
        $test = self::class . '::' . $this->nameWithDataSet();
        $result = ChildProcess::run([
            \PHP_BINARY, 'vendor/bin/phpunit', '--configuration=phpunit.xml.dist',
            '--order-by=default', '--cache-directory=' . $this->root . '/phpunit-cache',
            '--fail-on-empty-test-suite', '--fail-on-skipped', '--fail-on-incomplete',
            '--filter', '/^' . preg_quote($test, '/') . '$/D',
            'tests/Analysis/Snapshot/Integration/ObservationTest.php',
        ], $root, environment: ['XDEBUG_MODE' => 'off', 'QMX_OBSERVATION_CHILD' => '1'] + getenv());
        self::assertSame(0, $result['exitCode'], $result['stdout'] . $result['stderr']);
    }

    private function prepareInterruptedBatch(RecordingLogger $workers): void
    {
        $selector = self::createStub(StrategySelectorInterface::class);
        $this->prepare(workers: $workers, selector: $selector);
        $actual = $this->fixture->container()->get(StrategySelectorInterface::class);
        self::assertInstanceOf(StrategySelectorInterface::class, $actual);
        $selector->method('select')->willReturnCallback(static function (AbsolutePath $root, CollectionMode $mode) use ($actual): ExecutionStrategyInterface {
            $parallel = $actual->select($root, $mode);
            self::assertInstanceOf(AmphpParallelStrategy::class, $parallel);
            $parallel->setMinFilesForParallel(2);
            $strategy = self::createStub(ExecutionStrategyInterface::class);
            $strategy->method('execute')->willReturnCallback(static function (array $files, callable $processor, callable $resolve) use ($parallel): array {
                self::assertIsList($files);
                self::assertContainsOnlyInstancesOf(SplFileInfo::class, $files);
                $local = [];
                $record = static function (SplFileInfo $file) use ($processor, &$local): FileProcessingResult {
                    $local[] = $file->getFilename();

                    return $processor($file);
                };
                // Interrupt submission after the first real worker task, before resolving the second slot.
                $results = $parallel->execute($files, $record, static function (string $name, RelativePath $path) use ($resolve): ?SourceRequest {
                    if ($path->value() === 'src/Caller.php') {
                        throw new WorkerStartFailure('interrupted submission');
                    }

                    return $resolve($name, $path);
                });
                self::assertSame(['Caller.php'], $local);

                return $results;
            });

            return $strategy;
        });
    }

    /** @param list<string> $warnings */
    private function assertWorkerRun(RecordingLogger $workers, int $files, array $warnings): void
    {
        $connected = false;
        $starts = [];
        $actualWarnings = [];
        foreach ($workers->records as $record) {
            if ($record['level'] === 'warning') {
                $actualWarnings[] = $record['message'];
            }
            if ($record['message'] === 'Worker process connected') {
                $pid = $record['context']['pid'];
                self::assertIsInt($pid);
                self::assertGreaterThan(0, $pid);
                self::assertNotSame(getmypid(), $pid);
                $connected = true;
            }
            if ($record['message'] === 'AmphpParallelStrategy: starting parallel processing') {
                self::assertTrue($connected);
                $starts[] = $record['context']['files_count'];
            }
        }
        self::assertSame([$files], $starts);
        self::assertSame($warnings, $actualWarnings);
    }

    private function prepare(?string $foreign = null, ?LoggerInterface $logger = null, int $entries = 100_000, ?RecordingLogger $workers = null, ?StrategySelectorInterface $selector = null, int $bytes = 10_000_000, ?LoggerInterface $preparationLogger = null): void
    {
        $this->fixture = PreparedAnalysis::start(
            AbsolutePath::fromString($this->root),
            [AbsolutePath::fromString($this->root . '/src')],
            [
                'only_rules' => ['architecture.layer-violation'],
                ...($this->computedMetrics === [] ? [] : ['computed_metrics' => $this->computedMetrics]),
                'architecture' => ['layers' => [
                    ['name' => 'api', 'extends' => ['Lib\Ancestor']],
                    ['name' => 'rest', 'patterns' => ['**']],
                ]],
            ],
            static function (ContainerBuilder $container) use ($foreign, $logger, $workers, $selector, $preparationLogger): void {
                $container->getDefinition(SnapshotAnalysis::class)->setPublic(true);
                $container->getAlias(ComputedMetricConfiguratorInterface::class)->setPublic(true);
                if ($preparationLogger !== null) {
                    $container->getDefinition(RunPreparation::class)->setArgument(10, $preparationLogger);
                }
                if ($selector !== null) {
                    $container->getAlias(StrategySelectorInterface::class)->setPublic(true);
                    $container->findDefinition(CollectionOrchestratorInterface::class)->setArgument(1, $selector);
                }
                if ($workers !== null) {
                    $container->getDefinition(AmphpParallelStrategy::class)->setArgument('$logger', $workers);
                }
                if ($logger !== null) {
                    $container->getDefinition('qmx.run.analysis_pipeline')->setArgument(5, $logger);
                }
                if ($foreign === null) {
                    return;
                }
                if (\in_array($foreign, ['unconsumed', 'copied-scope', 'copied-roster'], true)) {
                    $assembler = self::createStub(ObservationAssemblerInterface::class);
                    $assembler->method('assemble')->willReturnCallback(static function (...$arguments) use ($foreign): AnalysisObservation {
                        $live = (new ObservationAssembler())->assemble(...$arguments);
                        self::assertInstanceOf(AnalysisObservation::class, $live);
                        if ($foreign !== 'unconsumed') {
                            return new AnalysisObservation(
                                $foreign === 'copied-scope' ? clone $live->scope : $live->scope,
                                $foreign === 'copied-roster' ? clone $live->roster : $live->roster,
                                $live->graph,
                                $live->assignments,
                                $live->schedule,
                                $live->install,
                            );
                        }

                        return self::withUnusedDemand($live);
                    });
                    $container->getDefinition(SnapshotAnalysis::class)->setArgument('$assembler', $assembler);

                    return;
                }
                $container->register('other.reader', DeclaredSupertypeReader::class)->setAutowired(true);
                $reader = new Reference('other.reader');
                match ($foreign) {
                    default => self::fail('Unexpected binding'),
                    'issuer' => $container->getDefinition(InstallObservation::class)->setArgument('$reader', $reader),
                    'graph' => $container->findDefinition(ExternalClassSpellingInterface::class)->setArgument('$declarations', $reader),
                    'policy' => $container->findDefinition(LayerPolicyPreparationInterface::class)->setArgument('$install', $reader),
                    'builder' => $container->getDefinition('dependency_model.graph_builder')->setArgument(
                        '$externalClassSpelling',
                        $container->register('other.spelling', InstalledExternalClassSpelling::class)->setArgument('$declarations', $reader),
                    ),
                };
            },
            function (ContainerBuilder $container, ArrayInput $input) use ($entries, $bytes): void {
                $capture = $container->get(SnapshotAnalysis::class);
                self::assertInstanceOf(SnapshotAnalysis::class, $capture);
                $invocation = $capture->open($input, new InstallLimits($entries, $bytes, 1_000_000));
                self::assertNotNull($invocation);
                $this->invocation = $invocation;
            },
            $workers === null ? (is_file($this->root . '/qmx.yaml') ? ['--config' => $this->root . '/qmx.yaml'] : []) : ['--workers' => '2', '--no-cache' => false, '--cache-dir' => $this->root . '-cache'],
        );
    }
}
