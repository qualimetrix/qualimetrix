<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Parallel\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceRequest;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\Strategy\ExecutionStrategyInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\Strategy\StrategySelectorInterface;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Movement\BaseSourceInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Analysis\Run\Contract\Progress\ProgressReporterInterface;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy;
use Qualimetrix\Infrastructure\Parallel\Strategy\SequentialStrategy;
use Qualimetrix\Infrastructure\Parallel\WorkerContextFactory;
use Qualimetrix\Infrastructure\Parallel\WorkerNotes;
use Qualimetrix\Infrastructure\Parallel\WorkerPool;
use Qualimetrix\Infrastructure\Parallel\WorkerRequest;
use Qualimetrix\Infrastructure\Parallel\WorkerStartFailure;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use ReflectionMethod;
use SplFileInfo;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(AmphpParallelStrategy::class)]
#[CoversClass(RunPreparation::class)]
final class WorkerFallbackTraitRetryTest extends TestCase
{
    /** @var list<int|string> */
    private array $events = [];

    #[Test]
    #[TestWith([CollectionMode::Full])]
    #[TestWith([CollectionMode::Declarations])]
    public function itRotatesOnlyForTraitRejectionAfterUnversionedBatchFallback(CollectionMode $mode): void
    {
        $directory = realpath(sys_get_temp_dir()) . '/qmx-external-fallback-' . bin2hex(random_bytes(8));
        mkdir($directory);
        try {
            file_put_contents($directory . '/A.php', '<?php enum A { use T { x as y; } }');
            file_put_contents($directory . '/B.php', '<?php trait T {} enum B { use T { x as y; } }');
            file_put_contents($directory . '/Caller.php', '<?php class Caller extends ExternalBase {}');
            $root = AbsolutePath::fromString($directory);
            $selector = self::createStub(StrategySelectorInterface::class);
            $fixture = PreparedAnalysis::start($root, [$root], [
                'only_rules' => ['architecture.circular-dependency'],
            ], static function (ContainerBuilder $container) use ($selector): void {
                $container->getDefinition(AmphpParallelStrategy::class)->setPublic(true);
                $container->getDefinition(SequentialStrategy::class)->setPublic(true);
                $container->findDefinition(CollectionOrchestratorInterface::class)->setArgument(1, $selector);
            });
            $parallel = $fixture->container()->get(AmphpParallelStrategy::class);
            $sequential = $fixture->container()->get(SequentialStrategy::class);
            self::assertInstanceOf(AmphpParallelStrategy::class, $parallel);
            self::assertInstanceOf(SequentialStrategy::class, $sequential);
            $strategy = $this->createMock(ExecutionStrategyInterface::class);
            $strategy->expects(self::exactly(3))->method('execute')->willReturnCallback(
                function (array $files, callable $processor, ?callable $resolve = null) use ($parallel, $sequential): array {
                    self::assertNotNull($resolve);
                    self::assertIsList($files);
                    self::assertContainsOnlyInstancesOf(SplFileInfo::class, $files);

                    return \count($files) === 3
                        ? $this->interruptBatch($parallel, $files, $processor, $resolve, false)
                        : $sequential->execute($files, $processor, $resolve);
                },
            );
            $selector->method('select')->willReturn($strategy);
            $reader = $fixture->container()->get(ExternalSupertypeSourceInterface::class);
            $preparation = $fixture->container()->get(RunPreparation::class);
            self::assertInstanceOf(DeclaredSupertypeReader::class, $reader);
            self::assertInstanceOf(RunPreparation::class, $preparation);
            $attempts = $reader->declarationAttempts(20);
            $pair = $preparation->prepareObserved($fixture->prepared()->runConfiguration, $mode, new ObservedPreparation($attempts, 1000));
            self::assertNotNull($pair);
            self::assertSame(['A.php', 'B.php'], $pair[0]->observations?->collection?->removedPaths);
            self::assertNotNull($pair[0]->observations->assignment);
            self::assertTrue($pair[0]->observations->assignment['prepared']);
            self::assertNull($pair[0]->observations->assignment['paths']);
            self::assertSame(2, $attempts->retries);
            self::assertSame(['ExternalBase'], array_column($attempts->finish()['events'] ?? [], 'request'));
        } finally {
            if (isset($fixture)) {
                $fixture->close();
            }
            (new Filesystem())->remove($directory);
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itPreservesTraitRefusalOrderAndProgressAcrossWorkerFallbackAndRecollection(bool $editCaller): void
    {
        $directory = sys_get_temp_dir() . '/qmx-trait-retry-' . bin2hex(random_bytes(8));
        mkdir($directory);
        try {
            // Removing B first would also remove T and hide A's invalid alias.
            file_put_contents($directory . '/A.php', '<?php enum A { use T { x as y; } }');
            file_put_contents($directory . '/B.php', '<?php trait T {} enum B { use T { x as y; } }');
            file_put_contents($directory . '/Caller.php', '<?php class Caller { function f() { B::ping(); } }');
            $path = realpath($directory);
            self::assertNotFalse($path);
            $root = AbsolutePath::fromString($path);
            $config = ['only_rules' => ['architecture.circular-dependency']];
            $reference = $this->coverage(PreparedAnalysis::start($root, [$root], $config));
            self::assertSame(['A: Unknown trait alias method x', 'B: Unknown trait alias method x'], array_column($reference->failures, 'message'));
            self::assertSame(['Caller.php'], array_map(static fn(RelativePath $path): string => $path->value(), $reference->analyzedFiles));

            $selector = self::createStub(StrategySelectorInterface::class);
            $progress = $this->recordProgress();
            $fixture = PreparedAnalysis::start($root, [$root], $config, static function (ContainerBuilder $container) use ($selector, $progress): void {
                $container->getDefinition(AmphpParallelStrategy::class)->setPublic(true);
                $container->getDefinition(SequentialStrategy::class)->setPublic(true);
                $container->findDefinition(CollectionOrchestratorInterface::class)
                    ->setArgument(1, $selector)
                    ->setArgument(3, $progress);
            });
            $parallel = $fixture->container()->get(AmphpParallelStrategy::class);
            $sequential = $fixture->container()->get(SequentialStrategy::class);
            self::assertInstanceOf(AmphpParallelStrategy::class, $parallel);
            self::assertInstanceOf(SequentialStrategy::class, $sequential);
            $processed = [];
            $strategy = $this->createMock(ExecutionStrategyInterface::class);
            $strategy->expects($this->exactly(3))->method('execute')->willReturnCallback(
                function (array $files, callable $processor, ?callable $resolve = null) use ($parallel, $sequential, &$processed, $editCaller, $directory): array {
                    self::assertNotNull($resolve);
                    self::assertIsList($files);
                    self::assertContainsOnlyInstancesOf(SplFileInfo::class, $files);
                    $attempt = \count($processed);
                    if ($editCaller && $attempt === 2) {
                        file_put_contents($directory . '/Caller.php', "\n// changed before the final retry\n", \FILE_APPEND);
                    }
                    $processed[] = [];
                    $record = static function (SplFileInfo $file) use ($processor, &$processed, $attempt): FileProcessingResult {
                        $processed[$attempt][] = $file->getFilename();
                        return $processor($file);
                    };
                    return $attempt === 0
                        ? $this->interruptBatch($parallel, $files, $record, $resolve)
                        : $sequential->execute($files, $record, $resolve);
                },
            );
            $selector->method('select')->willReturn($strategy);
            $versions = [];
            $observed = [];
            foreach (['A.php' => 1, 'B.php' => 2, 'Caller.php' => 3] as $name => $count) {
                $version = $this->createMock(SourceVersionInterface::class);
                $version->method('key')->willReturn($name);
                $original = file_get_contents($directory . '/' . $name);
                self::assertNotFalse($original);
                $version->expects(self::exactly($count))->method('matches')
                    ->willReturnCallback(static function (string $bytes) use ($original, $name, &$observed): bool {
                        $observed[$name][] = $bytes === $original;
                        return $bytes === $original;
                    });
                $versions[$name] = $version;
            }
            $actual = $this->coverage($fixture, CollectionMode::Declarations, $versions, $editCaller ? [] : ['Caller.php' => 'Caller.php']);
            self::assertSame([true], $observed['A.php']);
            self::assertSame([true, true], $observed['B.php']);
            self::assertSame([true, true, !$editCaller], $observed['Caller.php']);
            self::assertEquals($reference->failures, $actual->failures);
            self::assertEquals($reference->analyzedFiles, $actual->analyzedFiles);
            self::assertSame([['B.php', 'A.php', 'Caller.php'], ['B.php', 'Caller.php'], ['Caller.php']], $processed);
            self::assertSame([
                3, 'Registering A.php', 1, 'Registering B.php', 1, 'Registering Caller.php', 1, 'finish',
                2, 'Registering B.php', 1, 'Registering Caller.php', 1, 'finish',
                1, 'Registering Caller.php', 1, 'finish',
            ], $this->events);
        } finally {
            foreach (['A.php', 'B.php', 'Caller.php'] as $name) {
                unlink($directory . '/' . $name);
            }
            rmdir($directory);
        }
    }

    /**
     * @param array<string, SourceVersionInterface> $versions
     * @param array<string, string> $expectedMatches
     */
    private function coverage(PreparedAnalysis $fixture, CollectionMode $mode = CollectionMode::Full, array $versions = [], array $expectedMatches = []): AnalysisCoverage
    {
        try {
            $preparation = $fixture->container()->get(RunPreparation::class);
            self::assertInstanceOf(RunPreparation::class, $preparation);
            $request = $versions === [] ? null : new MovementRequest(MovementSelection::Both, self::createStub(BaseSourceInterface::class), []);
            [$run] = $preparation->prepare($fixture->prepared()->runConfiguration->withSourceVersions($versions), $mode, $request, shouldObserveSources: $versions !== []);
            if ($versions !== []) {
                self::assertNotNull($run->observations);
                self::assertNull($run->observations->assignment);
                $input = $run->observations->graphInput;
                self::assertNotNull($input);
                self::assertCount(1, $input->declarations);
                self::assertSame('Caller', $input->declarations[0]->logical->symbolPath->toString());
                self::assertSame([['B', null]], $input->lookups);
                self::assertSame($expectedMatches === [] ? 'changed-candidate' : 'incomplete-collection', $run->observations->selection?->problem);
                $evidence = $run->observations->collection;
                self::assertNotNull($evidence);
                self::assertSame(['A.php', 'B.php'], $evidence->removedPaths);
                self::assertFalse($evidence->hasCompleteProof());
                self::assertCount(3, $evidence->outcomes);
                self::assertNotNull($evidence->outcomes[0]->proof);
                self::assertNotNull($evidence->outcomes[1]->proof);
                self::assertSame($expectedMatches !== [], $evidence->outcomes[2]->proof !== null);
            }
            self::assertSame($request === null ? null : ['incomplete-head' => 2], $run->sourceEvidence['movement']?->status->reasons);
            self::assertSame($expectedMatches, $run->sourceEvidence['versions']);
            return $run->coverage;
        } finally {
            $fixture->close();
        }
    }

    private function recordProgress(): ProgressReporterInterface
    {
        $progress = self::createStub(ProgressReporterInterface::class);
        foreach (['start', 'setMessage', 'advance', 'finish'] as $method) {
            $progress->method($method)->willReturnCallback(function (int|string $value = 1) use ($method): void {
                $this->events[] = $method === 'finish' ? 'finish' : $value;
            });
        }
        return $progress;
    }

    /**
     * @param list<SplFileInfo> $files
     * @param callable(SplFileInfo): FileProcessingResult $processor
     * @param callable(string, RelativePath): ?SourceRequest $resolve
     *
     * @return list<FileProcessingResult>
     */
    private function interruptBatch(AmphpParallelStrategy $parallel, array $files, callable $processor, callable $resolve, bool $versioned = true): array
    {
        $notes = new WorkerNotes(new ErrorStream());
        $pool = WorkerPool::open(2, new NullLogger(), new WorkerContextFactory(new WorkerRequest(2), $notes, new \Psr\Log\NullLogger()), $notes);
        try {
            $executions = [];
            foreach (['A.php', 'B.php'] as $index => $file) {
                $name = $files[$index]->getPathname();
                $expected = RelativePath::fromString($file);
                $request = $resolve($name, $expected);
                self::assertNotNull($request);
                self::assertSame($versioned ? $file : null, $request->version?->key());
                self::assertSame($index, $request->slot?->ordinal);
                self::assertSame($name, $request->slot->lexicalPath->value());
                $executions[] = [
                    'path' => AbsolutePath::fromString($name),
                    'expected' => $expected,
                    'request' => $request,
                    'await' => $index === 0
                        ? static fn(): never => throw new WorkerStartFailure('await failed')
                        : static fn(): FileProcessingResult => $processor($files[$index]),
                ];
            }
            [$collected, $failure] = (new ReflectionMethod($parallel, 'collectBatch'))->invoke(
                $parallel,
                $pool,
                $executions,
                new WorkerStartFailure('submit failed'),
            );
        } finally {
            $pool->abort();
        }
        return (new ReflectionMethod($parallel, 'finishSequentially'))->invoke($parallel, $files, $collected, $processor, $failure);
    }
}
