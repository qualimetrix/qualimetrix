<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Integration;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\AssignmentStream;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\Recording;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotReadFailure;
use Qualimetrix\Analysis\Snapshot\Format\MeasurementReader;
use Qualimetrix\Analysis\Snapshot\Format\ObservationReader;
use Qualimetrix\Analysis\Snapshot\Format\RecordLine;
use Qualimetrix\Analysis\Snapshot\Format\StoredSnapshot;
use Qualimetrix\Analysis\Snapshot\Query\MetricQuestions;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
use Qualimetrix\Infrastructure\Console\Snapshot\CaptureInvocation;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use UnexpectedValueException;

#[CoversClass(MeasurementReader::class)]
final class MetricLookupTest extends TestCase
{
    private const string LAST = 'declaration:class:E@src/A.php';
    private string $root;
    private InstallLimits $limits;
    private CaptureInvocation $invocation;
    private ImageSessionInterface $source;
    /** @var list<int> */
    private array $bags = [];
    private int $viewPasses = 0;
    /** @var list<int> */
    private array $definitions = [];

    protected function setUp(): void
    {
        $this->limits = new InstallLimits(100_000, 10_000_000, 1_000_000);
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-lookup-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src', 0o700, true);
        file_put_contents($this->root . '/src/A.php', <<<'PHP'
            <?php
            class A { function work() {} }
            class B {} class C {} class D {} class E {}
            function run() {}
            PHP);
    }

    protected function tearDown(): void
    {
        if (isset($this->source)) {
            $this->source->release();
        }
        if (isset($this->invocation)) {
            $this->invocation->close();
        }
        (new Filesystem())->remove([$this->root, $this->root . '-cache']);
    }

    #[Test]
    public function itKeepsTheRenderBudgetRefusalOperational(): void
    {
        [$files, $build, $id] = $this->capture();
        $original = (new ObservationReader($this->limits, $build, new AssignmentStream()))
            ->stored($this->source, $files->projectKey(), $id);
        $session = $this->createMock(ImageSessionInterface::class);
        $session->expects(self::once())->method('checkpoint')->with(1024)
            ->willThrowException(new RuntimeException('Insufficient memory. Check PHP memory_limit.'));
        $stored = new StoredSnapshot($original->summary, $session, static fn() => self::fail('Unexpected graph load.'));
        try {
            $stored->reserveMetricAnswer(StoredSnapshot::MAX_METRIC_ANSWER_BYTES + 1);
            self::fail('Oversized answer accepted.');
        } catch (SnapshotReadFailure $error) {
            self::assertStringContainsString('--limit', $error->getMessage());
        }
        $this->expectException(SnapshotReadFailure::class);
        $this->expectExceptionMessage('--limit');
        $stored->reserveMetricAnswer(1024);
    }

    #[Test]
    public function itLooksUpExactBagsAndOnePopulationWithoutGraphOrUnrelatedValues(): void
    {
        $this->capture();
        $reader = $this->reader();
        $rows = $reader->rank('complexity.wmc', 'class', 1, $this->limits, null)['rows'];
        self::assertCount(5, $rows);
        self::assertCount(1, $this->definitions);
        self::assertSame([], $this->bags);
        $show = $reader->show(self::LAST, 500, $this->limits);
        self::assertCount(2, $this->bags);
        self::assertSame('available', $show['measurement']['status']);
        self::assertSame(3, $show['line']);
        $metrics = array_column($show['metrics']['items'], null, 'key');
        self::assertSame('logical', $metrics['coupling.cbo']['storage']);
        self::assertSame(0, $metrics['complexity.wmc']['value']);
        self::assertSame('unknown', $metrics['complexity.wmc']['quality']);
        self::assertSame('missing', $metrics['computed.cost']['status']);
        self::assertSame(4, $metrics['computed.cost']['absenceGroup']['noValueCount']);
        self::assertSame(3, $metrics['computed.cost']['absenceGroup']['samples']['total']);
        $logical = $reader->show('class:E', 1, $this->limits);
        self::assertSame(self::LAST, $logical['declarations']['items'][0]['subject']);
        self::assertSame('logical', $logical['metrics']['items'][0]['storage']);
        self::assertGreaterThan(0, $logical['metrics']['omitted']);
        self::assertCount(3, $this->bags);
        $classes = $reader->rank('coupling.cbo', 'class', 1, $this->limits, null);
        self::assertSame('logical', $classes['storage']);
        self::assertCount(5, $classes['rows']);
        self::assertSame(1, $classes['rows'][0]['declarations']['total']);
        foreach (['method', 'function'] as $level) {
            $paths = $reader->rank('complexity.npath', $level, 1, $this->limits, null);
            self::assertSame([$level], array_column($paths['rows'], 'kind'));
        }
        $reader->rank('design.dit-unresolved', 'class', 1, $this->limits, null);
        self::assertCount(6, $this->definitions);
    }

    #[Test]
    public function itUsesTheLoadedRosterAndGraphForAJoin(): void
    {
        [$files, $build, $id] = $this->capture();
        $loaded = (new ObservationReader($this->limits, $build, new AssignmentStream()))->fixed($files, $id);
        $answer = $this->reader('join')->rank('complexity.wmc', 'class', 2, $this->limits, $loaded);
        self::assertCount(5, $answer['rows']);
    }

    #[Test]
    #[TestWith(['consumers', 'B'])]
    #[TestWith(['marked', 'A'])]
    public function itReadsEveryViewOncePerJoinIncludingFirstAdmission(string $mode, string $class): void
    {
        $stored = $this->joinSnapshot();
        $first = $this->join($stored, $mode, 'split');
        self::assertSame(1, $this->viewPasses);
        self::assertSame('declaration:class:' . $class . '@src/A.php', $first['rows']['items'][0]['subject']);
        self::assertSame(0, $this->join($stored, $mode, 'together')['rows']['total']);
        self::assertSame(2, $this->viewPasses);
        self::assertSame($first, $this->join($stored, $mode, 'split'));
        self::assertSame(3, $this->viewPasses);
    }

    #[Test]
    public function itDiscardsTheJoinWhenTheLastUnrelatedAssignmentIsInvalid(): void
    {
        $stored = $this->joinSnapshot(true);
        try {
            $this->join($stored, 'consumers', 'split');
            self::fail('Accepted a corrupt second view.');
        } catch (SnapshotReadFailure $failure) {
            self::assertStringContainsString('Invalid stored evidence', $failure->getMessage());
            self::assertSame(1, $this->viewPasses);
        }
        $this->expectException(SnapshotReadFailure::class);
        $this->expectExceptionMessage('already failed');
        $stored->graph()->assignments->viewNames();
    }

    #[Test]
    public function itChargesTheRequestedViewDuringAdmission(): void
    {
        $stored = $this->joinSnapshot(false, true);
        $this->expectException(SnapshotReadFailure::class);
        $this->expectExceptionMessage('memory_limit');
        $this->join($stored, 'marked', 'split', static function (int $bytes): void {
            if ($bytes === 2048 + 4 * 96) {
                throw new RuntimeException('memory_limit');
            }
        });
    }

    private function joinSnapshot(bool $damage = false, bool $budget = false): StoredSnapshot
    {
        file_put_contents($this->root . '/src/A.php', '<?php class A { function work() { new B(); } } class B {} class C {} class D {} class E {}');
        [$files, $build, $id] = $this->capture(views: true);
        $session = $this->createMock(ImageSessionInterface::class);
        $session->expects($damage || $budget ? self::once() : self::never())->method('release');
        $session->method('terminal')->willReturn($this->source->terminal());
        $session->method('checkpoint')->willReturnCallback($this->source->checkpoint(...));
        $session->method('records')->willReturnCallback(function (string $section) use ($damage): iterable {
            if ($section === 'views') {
                ++$this->viewPasses;
            }
            foreach ($this->source->records($section) as $line) {
                if ($damage && $section === 'views' && RecordLine::decode($line) === ['assignment', 'E', 'together', false]) {
                    $line = RecordLine::encode(['assignment', 'E', 'split', false]);
                }
                yield $line;
            }
        });

        return (new ObservationReader($this->limits, $build, new AssignmentStream()))->stored($session, $files->projectKey(), $id);
    }

    /**
     * @param (Closure(int):void)|null $checkpoint
     *
     * @return array<string,mixed>
     */
    private function join(StoredSnapshot $stored, string $mode, string $view, ?Closure $checkpoint = null): array
    {
        $question = MetricQuestions::rank(['key' => 'complexity.wmc', 'level' => 'class', $mode => $view], 1);
        $reader = $this->reader('join');

        return $question->answer(
            static fn() => self::fail('Unexpected subject lookup.'),
            fn($key, $level, $limit, $loaded) => $reader->rank($key, $level, $limit, $this->limits, $loaded),
            $stored,
            $checkpoint ?? $this->source->checkpoint(...),
        );
    }

    #[Test]
    public function itReportsUnavailableWithoutLookingForNumbersOrInventingRows(): void
    {
        $this->capture(MetricRequirement::Optional);
        $reader = $this->reader();
        $answer = $reader->rank('unknown', 'class', 1, $this->limits, null);
        self::assertSame(['measurement'], array_keys($answer));
        self::assertSame('unavailable', $answer['measurement']['status']);
        self::assertSame('none', $answer['measurement']['mode']);
        self::assertNotEmpty($answer['measurement']['reason']);
        self::assertSame($answer, $reader->show('missing', 1, $this->limits));
        self::assertSame([], $this->bags);
        self::assertSame([], $this->definitions);
    }

    #[Test]
    public function itSuggestsAnExactDeclarationWithoutSelectingIt(): void
    {
        $this->capture();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'" . self::LAST . "' (line 3)");
        $this->reader()->show('E', 1, $this->limits);
    }

    #[Test]
    public function itRejectsDamagedConsumedEvidenceEvenBeyondThePreview(): void
    {
        $this->capture();
        foreach (['subjects', 'definitions', 'scope', 'samples', 'exhausted', 'missing', 'inflated'] as $fault) {
            try {
                $this->reader($fault)->show(self::LAST, 1, $this->limits);
                self::fail('Accepted ' . $fault);
            } catch (UnexpectedValueException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    #[Test]
    public function itReconcilesAllFormulaValuesBeforeTruncation(): void
    {
        $this->capture();
        $rows = $this->reader()->rank('computed.cost', 'class', 1, $this->limits, null)['rows'];
        self::assertSame(4, array_count_values(array_column($rows, 'status'))['missing']);
        foreach (['exhausted', 'missing', 'inflated', 'dangling', 'duplicate'] as $fault) {
            try {
                $this->reader($fault)->rank('computed.cost', 'class', 1, $this->limits, null);
                self::fail('Accepted ' . $fault);
            } catch (UnexpectedValueException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    #[Test]
    public function itChecksPairedDepthEvidenceInBothDirectionsAndTheOtherCallableKind(): void
    {
        $this->capture();
        foreach (['design.dit' => 'class', 'design.dit-unresolved' => 'class', 'complexity.npath' => 'method'] as $key => $level) {
            $this->definitions = [];
            try {
                $this->reader($key)->rank($key, $level, 1, $this->limits, null);
                self::fail('Accepted inconsistent ' . $key);
            } catch (UnexpectedValueException $error) {
                self::assertSame('Invalid measurement quality.', $error->getMessage());
            }
        }
    }

    private function reader(string $fault = ''): MeasurementReader
    {
        $session = self::createStub(ImageSessionInterface::class);
        $session->method('terminal')->willReturn($this->source->terminal());
        $session->method('checkpoint')->willReturnCallback($this->source->checkpoint(...));
        $session->method('records')->willReturnCallback(function (string $section) use ($fault): iterable {
            self::assertContains($section, $fault === 'join' ? ['measurement'] : ['measurement', 'summary', 'sources', 'scope', 'roster']);
            foreach ($this->source->records($section) as $line) {
                $row = RecordLine::decode($line);
                if ($section === 'scope' && $fault === 'scope' && $row[0] === 'scope') {
                    $row[1] .= '-changed';
                }
                if ($row[0] === 'measurements' && \in_array($fault, ['definitions', 'subjects'], true)) {
                    ++$row[$fault === 'definitions' ? 3 : 4][0];
                }
                if ($row[0] === 'absence') {
                    if ($fault === 'missing') {
                        return;
                    }
                    $row[4] = match ($fault) {
                        'exhausted' => 3,
                        'inflated' => 6,
                        default => $row[4],
                    };
                }
                if ($row[0] === 'sample' && $fault === 'samples') {
                    $row[1] .= 'x';
                }
                yield RecordLine::encode(array_values($row));
            }
        });
        $session->method('measurements')->willReturnCallback(function (string $relation): iterable {
            self::assertContains($relation, ['definitions', 'subjects']);

            return $this->source->measurements($relation);
        });
        $session->method('valuesForSubject')->willReturnCallback(function (int $id): iterable {
            $this->bags[] = $id;

            return $this->source->valuesForSubject($id);
        });
        $session->method('valuesForDefinition')->willReturnCallback(function (int $id) use ($fault): iterable {
            $this->definitions[] = $id;
            if (str_starts_with($fault, 'design.dit') && \count($this->definitions) === 2) {
                return;
            }
            foreach ($this->source->valuesForDefinition($id) as $row) {
                if ($fault === 'complexity.npath') {
                    foreach ($this->source->measurements('subjects') as [$subject, , $kind]) {
                        if ($subject === $row[0] && $kind === 'function') {
                            $row[5] = 0;
                        }
                    }
                }
                yield $row;
                if ($fault === 'duplicate') {
                    yield $row;
                } elseif ($fault === 'dangling') {
                    $row[0] = 9999;
                    yield $row;
                }
            }
        });

        return new MeasurementReader($session);
    }

    /** @return array{ProjectFiles,string,string} */
    private function capture(MetricRequirement $requirement = MetricRequirement::Required, bool $views = false): array
    {
        $fixture = PreparedAnalysis::start(
            AbsolutePath::fromString($this->root),
            [AbsolutePath::fromString($this->root . '/src')],
            [
                'only_rules' => ['architecture.layer-violation'],
                'architecture' => $views ? ['views' => [
                    'split' => [
                        'layers' => [['name' => 'caller', 'patterns' => ['class(A)']], ['name' => 'rest', 'patterns' => ['**']]],
                        'allow' => ['caller' => [['target' => 'rest', 'allow_cycle' => true]], 'rest' => ['caller']],
                    ],
                    'together' => ['layers' => [['name' => 'all', 'patterns' => ['**']]]],
                ]] : ['layers' => [['name' => 'all', 'patterns' => ['**']]]],
                'computed_metrics' => $requirement === MetricRequirement::Optional ? [] : [
                    'computed.cost' => ['levels' => ['class'], 'formula' => 'm["complexity.wmc"] > 0 ? 1 : null'],
                ],
            ],
            static function (ContainerBuilder $container): void {
                $container->getDefinition(SnapshotAnalysis::class)->setPublic(true);
            },
            function (ContainerBuilder $container, ArrayInput $input): void {
                $analysis = $container->get(SnapshotAnalysis::class);
                self::assertInstanceOf(SnapshotAnalysis::class, $analysis);
                $capture = $analysis->open($input, $this->limits);
                self::assertNotNull($capture);
                $this->invocation = $capture;
            },
        );
        $run = $fixture->prepared()->runConfiguration;
        $files = new ProjectFiles($run->projectRoot, AbsolutePath::fromString($this->root . '-cache'));
        $build = hash('sha256', 'metric-lookup');
        $recording = new Recording($files, $build, new AssignmentStream(), $this->limits);
        try {
            $pair = $this->invocation->analyze($run, $requirement, $recording);
            self::assertIsArray($pair);
            self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
            $this->invocation->deliver($recording, static function (): void {});
            $id = $recording->publish($pair[1], null, static function (): void {})->summary['id'];
            $this->source = ($files->hold($id))($build);

            return [$files, $build, $id];
        } finally {
            $recording->discard();
            $fixture->close();
        }
    }
}
