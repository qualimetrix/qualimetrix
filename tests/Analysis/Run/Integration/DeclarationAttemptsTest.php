<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentBinding;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Progress\ProgressReporterInterface;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationAttempts;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservation;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfiguration;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfigurationStoreInterface;
use Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy;
use Qualimetrix\Infrastructure\Parallel\WorkerPool;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Qualimetrix\Tests\TestSupport\Logging\Support\RecordingLogger;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use WeakReference;

#[CoversClass(DeclarationAttempts::class)]
#[CoversClass(DeclarationObservation::class)]
#[CoversClass(RunPreparation::class)]
final class DeclarationAttemptsTest extends TestCase
{
    private string $root;
    private PreparedAnalysis $fixture;
    private RunPreparation $preparation;
    private DeclaredSupertypeReader $reader;
    private RecordingLogger $logger;
    private ?Closure $before = null;
    private int $starts = 0;
    private LogicException $interruption;

    /** @var WeakReference<object> */
    private WeakReference $interruptedAnswer;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-external-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src', 0o700, true);
        mkdir($this->root . '/lib');
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"Lib\\\\":"lib/"}}}');
        file_put_contents($this->root . '/src/Valid.php', '<?php class Valid extends Lib\Base {}');
        $this->parent('First');
        $progress = self::createStub(ProgressReporterInterface::class);
        $progress->method('start')->willReturnCallback(function (int $count): void {
            ++$this->starts;
            if ($this->before !== null) {
                ($this->before)($count);
            }
        });
        $logger = $this->logger = new RecordingLogger();
        $this->fixture = PreparedAnalysis::start(AbsolutePath::fromString($this->root), [AbsolutePath::fromString($this->root . '/src')], [
            'only_rules' => ['architecture.layer-violation'],
            'architecture' => ['layers' => [['name' => 'all', 'patterns' => ['**']]], 'required_roots' => ['src' => ['all']]],
        ], static function (ContainerBuilder $container) use ($progress, $logger): void {
            $container->findDefinition(CollectionOrchestratorInterface::class)->setArgument(3, $progress);
            $container->getAlias(ParallelConfigurationStoreInterface::class)->setPublic(true);
            $container->getDefinition(AmphpParallelStrategy::class)->setArgument('$logger', $logger);
        });
        $preparation = $this->fixture->container()->get(RunPreparation::class);
        $reader = $this->fixture->container()->get(ExternalSupertypeSourceInterface::class);
        self::assertInstanceOf(RunPreparation::class, $preparation);
        self::assertInstanceOf(DeclaredSupertypeReader::class, $reader);
        $this->preparation = $preparation;
        $this->reader = $reader;
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->close();
        }
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    #[TestWith([CollectionMode::Full, 0, '0'])]
    #[TestWith([CollectionMode::Declarations, 0, '1'])]
    #[TestWith([CollectionMode::Full, 2, '1'])]
    #[TestWith([CollectionMode::Declarations, 2, '0'])]
    public function itKeepsOnlyTheAcceptedInstallAnswers(CollectionMode $mode, int $workers, string $ignore): void
    {
        if ($workers > 0) {
            if (WorkerPool::unavailableCapability() !== null) {
                self::markTestSkipped('Parallel worker transport is unavailable.');
            }
            for ($i = 1; $i < 100; ++$i) {
                file_put_contents($this->root . "/src/C{$i}.php", '<?php');
            }
            $parallel = $this->fixture->container()->get(ParallelConfigurationStoreInterface::class);
            self::assertInstanceOf(ParallelConfigurationStoreInterface::class, $parallel);
            $parallel->replace(new ParallelConfiguration($workers));
        }
        $this->breakTrait();
        $attempts = $this->reader->declarationAttempts(100);
        $calls = [];
        $oldSource = null;
        $answer = null;
        $this->before = function (int $count) use ($attempts, &$calls, &$oldSource, &$answer): void {
            $calls[] = $count;
            if (\count($calls) === 1) {
                $oldSource = $attempts->referenceSource();
                $answer = WeakReference::create($this->reader->supertypesOf('Lib\Base'));
                self::assertSame('Lib\First', $answer->get()?->parent);

                return;
            }
            self::assertNotNull($answer);
            self::assertNull($answer->get());
            self::assertNotNull($oldSource);
            try {
                $oldSource->isConfigured();
                self::fail('Rejected reference source was still active.');
            } catch (DeclarationObservationUnavailable) {
                $this->parent('Second');
            }
        };
        $previous = ini_set('zend.exception_ignore_args', $ignore);
        self::assertNotFalse($previous);
        try {
            $pair = $this->preparation->prepareObserved($this->fixture->prepared()->runConfiguration, $mode, new ObservedPreparation($attempts, 1000));
            self::assertNotNull($pair);
            [$run] = $pair;
            self::assertSame($workers === 0 ? [2, 1] : [101, 100], $calls);
            self::assertSame(1, $attempts->retries);
            self::assertSame(['src/Broken.php'], $run->observations?->collection?->removedPaths);
            self::assertFalse($run->observations->collection->hasCompleteProof());
            self::assertSame([['Lib\Base', 'Lib\Base']], $run->observations->graphInput?->lookups);
            $facts = $run->observations->assignment;
            self::assertNotNull($facts);
            self::assertTrue($facts['prepared']);
            self::assertFalse($facts['queried']);
            self::assertNotNull($facts['paths']);
            self::assertCount(1, $facts['paths']);
            self::assertSame('Valid', $facts['paths'][0]->toString());
            $this->parent('Third');
            $reference = $attempts->referenceSource();
            self::assertSame('Lib\Second', $reference->supertypesOf('Lib\Base')->parent);
            $policy = $this->fixture->container()->get(LayerPolicyPreparationInterface::class);
            self::assertInstanceOf(ArchitecturePolicy::class, $policy);
            $graph = $run->context->dependencyGraph;
            self::assertNotNull($graph);
            $roots = $policy->requiredRootEvidence($graph);
            self::assertNotNull($roots);
            self::assertSame('analyzed', $roots->files['src/Valid.php'] ?? null);
            self::assertArrayNotHasKey('src/Broken.php', $roots->files);
            self::assertArrayHasKey('src/Broken.php', $roots->gaps);
            $classes = [SymbolPath::fromClassFqn('Valid')];
            $binding = AssignmentBinding::forReference($policy->configuredViews())->reference($graph, $classes, $reference, null, $classes);
            $views = $policy->getPreparedConfiguration();
            self::assertNotNull($views);
            self::assertTrue($binding->coversResolved($views->get('default')->registry()->contextFactory));
            self::assertContains('Lib\Second', $binding->context('Valid')->parentClasses);
            $sealed = $attempts->finish();
            self::assertNotNull($sealed);
            self::assertSame(['Lib\Base', true, 'Lib\Base', true, 'Lib\Second'], $sealed['referenceDemands']);
            $names = array_column($sealed['events'], 'request');
            self::assertContains('Lib\Base', $names);
            self::assertNotContains('Lib\First', $names);
            self::assertNotContains('Absent', $names);
            self::assertSame('Lib\Third', $this->reader->supertypesOf('Lib\Base')->parent);
        } finally {
            $attempts->abort();
            ini_set('zend.exception_ignore_args', $previous);
        }
        if ($workers > 0) {
            $starts = [];
            $connected = false;
            foreach ($this->logger->records as $record) {
                self::assertNotSame('warning', $record['level'], $record['message']);
                if ($record['message'] === 'Worker process connected') {
                    self::assertGreaterThan(0, $record['context']['pid']);
                    $connected = true;
                }
                if ($record['message'] === 'AmphpParallelStrategy: starting parallel processing') {
                    self::assertTrue($connected);
                    $starts[] = $record['context']['files_count'];
                    $connected = false;
                }
            }
            self::assertSame([101, 100], $starts);
        }
    }

    #[Test]
    public function itDeclinesBeforeCollectionWithoutChangingOrdinaryPreparation(): void
    {
        $configuration = $this->fixture->prepared()->runConfiguration;
        foreach ([-1, 0] as $limit) {
            self::assertNull($this->preparation->prepareObserved($configuration, CollectionMode::Full, new ObservedPreparation($this->reader->declarationAttempts($limit), 1000)));
        }
        $active = $this->reader->declarationAttempts(1);
        self::assertTrue($active->begin());
        $configured = $this->reader->isConfigured();
        $versioned = $configuration->withSourceVersions(['src/Valid.php' => new BlobVersion(str_repeat('a', 40))]);
        foreach ([[$versioned, 1], [$configuration, 1], [$configuration, 0], [$configuration, -1]] as [$input, $limit]) {
            try {
                $this->preparation->prepareObserved($input, CollectionMode::Full, new ObservedPreparation($this->reader->declarationAttempts($limit), 1000));
                self::fail('Expected a preflight refusal.');
            } catch (LogicException $error) {
                self::assertStringContainsString($input === $versioned ? 'versioned' : 'idle reader', $error->getMessage());
            }
        }
        self::assertSame(0, $this->starts);
        self::assertSame([$configured], $active->finish()['events'] ?? null);
        [$ordinary] = $this->preparation->prepare($configuration);
        self::assertNull($ordinary->observations);
        self::assertSame(1, $this->starts);
        $attempts = $this->reader->declarationAttempts(1);
        $pair = $this->preparation->prepareObserved($configuration, CollectionMode::Full, new ObservedPreparation($attempts, 1000));
        self::assertNotNull($pair);
        self::assertEquals($ordinary->ruleExecution->published, $pair[0]->ruleExecution->published);
        self::assertNull($attempts->finish());
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['1'])]
    public function itAbortsTheFailingAttemptAndPreservesTheException(string $ignore): void
    {
        $this->breakTrait();
        $attempts = $this->reader->declarationAttempts(20);
        $this->before = function (int $count): void {
            if ($count === 1) {
                $this->interruptedAnswer = WeakReference::create($this->reader->supertypesOf('Lib\Base'));
                $this->interruption = new LogicException('Retry interrupted');
                throw $this->interruption;
            }
        };
        $old = ini_set('zend.exception_ignore_args', $ignore);
        self::assertNotFalse($old);
        try {
            $this->preparation->prepareObserved($this->fixture->prepared()->runConfiguration, CollectionMode::Full, new ObservedPreparation($attempts, 1000));
            self::fail('The exception must propagate.');
        } catch (LogicException $held) {
            self::assertSame($this->interruption, $held);
            self::assertNull($this->interruptedAnswer->get());
            self::assertNull($attempts->finish());
            $next = $this->reader->declarationAttempts(1);
            self::assertTrue($next->begin());
            self::assertNotNull($next->finish());
        } finally {
            ini_set('zend.exception_ignore_args', $old);
        }
    }

    #[Test]
    public function itRejectsControllerReuseAndCloning(): void
    {
        $attempts = $this->reader->declarationAttempts(1);
        self::assertFalse((new ReflectionClass($attempts))->isCloneable());
        self::assertFalse((new ReflectionClass(DeclarationObservation::class))->isCloneable());
        self::assertTrue($attempts->begin());
        $attempts->abort();
        $this->expectException(LogicException::class);
        $attempts->begin();
    }

    private function breakTrait(): void
    {
        file_put_contents($this->root . '/src/Broken.php', '<?php trait T {} enum Broken { use T { x as y; } public function f(Absent $p) {} }');
    }

    private function parent(string $name): void
    {
        file_put_contents($this->root . '/lib/Base.php', '<?php namespace Lib; class Base extends ' . $name . ' {}');
    }
}
