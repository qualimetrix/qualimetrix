<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Integration;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Capture\ClosedInstall;
use Qualimetrix\Analysis\Snapshot\Capture\ObservationAssembler;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\InstalledExternalClassSpelling;
use Qualimetrix\Infrastructure\Composer\Observation\InstallObservation;
use Qualimetrix\Infrastructure\Console\Snapshot\CaptureInvocation;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy;
use Qualimetrix\Infrastructure\Parallel\WorkerPool;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Qualimetrix\Tests\TestSupport\Logging\Support\RecordingLogger;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use WeakReference;

#[CoversClass(ObservationAssembler::class)]
#[CoversClass(ClosedInstall::class)]
#[CoversClass(CaptureInvocation::class)]
final class ObservationTest extends TestCase
{
    private string $root;
    private CaptureInvocation $invocation;
    private PreparedAnalysis $fixture;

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
    #[TestWith(['issuer'])]
    #[TestWith(['graph'])]
    #[TestWith(['policy'])]
    #[TestWith(['builder'])]
    public function itRefusesASeparateReaderEvenWithoutLookups(string $foreign): void
    {
        file_put_contents($this->root . '/src/A.php', '<?php function f() {}');
        $this->prepare($foreign);
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required);
        if ($foreign === 'builder') {
            self::assertSame(CaptureRefusal::Installation, $pair);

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
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required);
        self::assertIsArray($pair);
        self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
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
        self::assertContains('Worker process connected', array_column($workers->records, 'message'));
        self::assertTrue($pair[1]->hasReuseProof());
    }

    private function prepare(?string $foreign = null, ?LoggerInterface $logger = null, int $entries = 100_000, ?RecordingLogger $workers = null): void
    {
        $this->fixture = PreparedAnalysis::start(
            AbsolutePath::fromString($this->root),
            [AbsolutePath::fromString($this->root . '/src')],
            [
                'only_rules' => ['architecture.layer-violation'],
                'architecture' => ['layers' => [
                    ['name' => 'api', 'extends' => ['Lib\Ancestor']],
                    ['name' => 'rest', 'patterns' => ['**']],
                ]],
            ],
            static function (ContainerBuilder $container) use ($foreign, $logger, $workers): void {
                $container->getDefinition(SnapshotAnalysis::class)->setPublic(true);
                if ($workers !== null) {
                    $container->getDefinition(AmphpParallelStrategy::class)->setArgument('$logger', $workers);
                }
                if ($logger !== null) {
                    $container->getDefinition('qmx.run.analysis_pipeline')->setArgument(5, $logger);
                }
                if ($foreign === null) {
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
            function (ContainerBuilder $container, ArrayInput $input) use ($entries): void {
                $capture = $container->get(SnapshotAnalysis::class);
                self::assertInstanceOf(SnapshotAnalysis::class, $capture);
                $invocation = $capture->open($input, new InstallLimits($entries, 10_000_000, 1_000_000));
                self::assertNotNull($invocation);
                $this->invocation = $invocation;
            },
            $workers === null ? [] : ['--workers' => '2', '--no-cache' => false, '--cache-dir' => $this->root . '-cache'],
        );
    }
}
