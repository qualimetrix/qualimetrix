<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Parallel\Unit\Strategy;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomCollector;
use Qualimetrix\Analysis\Evidence\Cohesion\Runtime\LcomCollectionConfigurationStore;
use Qualimetrix\Analysis\Evidence\Coupling\Rfc\RfcCollector;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms\RuleOptionDocumentForms;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Profiler\Contract\ProfilerInterface;
use Qualimetrix\Infrastructure\Cache\CacheConfigurationStore;
use Qualimetrix\Infrastructure\Cache\Contract\CacheConfiguration;
use Qualimetrix\Infrastructure\Cache\Contract\CacheOpener;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfiguration;
use Qualimetrix\Infrastructure\Parallel\FileProcessingTaskFactory;
use Qualimetrix\Infrastructure\Parallel\Runtime\ParallelConfigurationStore;
use Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy;
use Qualimetrix\Infrastructure\Parallel\Strategy\SequentialStrategy;
use Qualimetrix\Infrastructure\Parallel\Strategy\StrategySelector;
use Qualimetrix\Infrastructure\Parallel\Strategy\WorkerCountDetector;
use ReflectionProperty;

#[CoversClass(StrategySelector::class)]
final class StrategySelectorTest extends TestCase
{
    #[Test]
    public function itKeepsAutomaticDeclarationCollectionInProcessOnlyForThatInvocation(): void
    {
        $root = AbsolutePath::fromString(__DIR__);
        $opener = $this->createMock(CacheOpener::class);
        $opener->expects(self::exactly(3))->method('open')->willReturn(null);
        [$selector, $parallel, $sequential] = $this->selector(null, opener: $opener);

        self::assertSame($parallel, $selector->select($root));
        self::assertSame($sequential, $selector->select($root, CollectionMode::Declarations));
        self::assertSame($parallel, $selector->select($root));
        self::assertSame(4, $parallel->getWorkerCount());
    }

    #[Test]
    public function itValidatesAutomaticCpuInputAndHonoursExplicitDeclarationWorkers(): void
    {
        $root = AbsolutePath::fromString(__DIR__);
        foreach ([0, 1, 4] as $workers) {
            [$selector, $parallel, $sequential] = $this->selector($workers, processors: 'invalid');
            self::assertSame($workers === 4 ? $parallel : $sequential, $selector->select($root, CollectionMode::Declarations));
        }

        [$automatic] = $this->selector(null, processors: 'invalid');
        $this->expectException(ConfigurationRefusal::class);
        $automatic->select($root, CollectionMode::Declarations);
    }

    #[Test]
    public function itSelectsSequentialForZeroWorkers(): void
    {
        [$selector, , $sequential] = $this->selector(0);

        self::assertSame($sequential, $selector->select(AbsolutePath::fromString(__DIR__)));
    }

    #[Test]
    public function itSelectsSequentialForOneWorker(): void
    {
        [$selector, , $sequential] = $this->selector(1);

        self::assertSame($sequential, $selector->select(AbsolutePath::fromString(__DIR__)));
    }

    #[Test]
    public function itSelectsAndConfiguresParallelForAnExplicitWorkerCount(): void
    {
        [$selector, $parallel] = $this->selector(4);

        self::assertSame($parallel, $selector->select(AbsolutePath::fromString(__DIR__)));
        self::assertSame(4, $parallel->getWorkerCount());
    }

    #[Test]
    public function itFallsBackToSequentialForAMissingProjectRoot(): void
    {
        [$selector, , $sequential] = $this->selector(4);

        self::assertSame($sequential, $selector->select(AbsolutePath::fromString('/non/existent/qmx-root')));
    }

    #[Test]
    public function itPassesTheOwnerCacheConfigurationToParallelWorkers(): void
    {
        $cacheDir = AbsolutePath::fromString('/tmp/qmx-parallel-cache');
        [$selector, $parallel] = $this->selector(4, new CacheConfiguration($cacheDir, true));

        self::assertSame($parallel, $selector->select(AbsolutePath::fromString(__DIR__)));

        $property = new ReflectionProperty(AmphpParallelStrategy::class, 'cacheDir');
        $configured = $property->getValue($parallel);
        self::assertInstanceOf(AbsolutePath::class, $configured);
        self::assertSame($cacheDir->value(), $configured->value());
    }

    #[Test]
    public function itDisablesWorkerCacheWhenTheOwnerConfigurationDisablesIt(): void
    {
        [$selector, $parallel] = $this->selector(
            4,
            new CacheConfiguration(AbsolutePath::fromString('/tmp/qmx-parallel-cache'), false),
        );

        self::assertSame($parallel, $selector->select(AbsolutePath::fromString(__DIR__)));
        self::assertNull((new ReflectionProperty(AmphpParallelStrategy::class, 'cacheDir'))->getValue($parallel));
    }

    #[Test]
    public function itOpensTheCacheBeforeReturningTheSequentialStrategy(): void
    {
        $opener = $this->createMock(CacheOpener::class);
        $opener->expects(self::once())->method('open')->willReturn(null);
        [$selector, , $sequential] = $this->selector(0, opener: $opener);
        self::assertSame($sequential, $selector->select(AbsolutePath::fromString(__DIR__)));
    }

    /**
     * @return array{StrategySelector, AmphpParallelStrategy, SequentialStrategy}
     */
    private function selector(
        ?int $workers,
        ?CacheConfiguration $cache = null,
        ?CacheOpener $opener = null,
        string $processors = '4',
    ): array {
        $profiler = self::createStub(ProfilerInterface::class);
        $parallel = new AmphpParallelStrategy(new FileProcessingTaskFactory(
            new LcomCollectionConfigurationStore(),
            new RuleOptionDocumentForms(),
            DependencyVisitor::class,
            compositionSources: [LcomCollector::class, RfcCollector::class],
        ), new \Qualimetrix\Infrastructure\Parallel\Strategy\SequentialStrategy(new \Qualimetrix\Infrastructure\Profiler\ProfileSession()), new \Qualimetrix\Infrastructure\Profiler\ProfileSession(), new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream(), new \Psr\Log\NullLogger());
        $sequential = new SequentialStrategy($profiler);

        $parallelStore = new ParallelConfigurationStore();
        $parallelStore->replace(new ParallelConfiguration($workers));
        $cacheStore = new CacheConfigurationStore();
        $cacheStore->replace($cache ?? new CacheConfiguration(
            AbsolutePath::fromString(__DIR__ . '/.qmx-cache'),
        ));

        if ($opener === null) {
            $opener = self::createStub(CacheOpener::class);
            $configuration = $cacheStore->current();
            $opener->method('open')->willReturn($configuration->enabled ? $configuration->directory : null);
        }

        return [
            new StrategySelector(
                $parallel,
                $sequential,
                $parallelStore,
                $opener,
                new WorkerCountDetector(__DIR__, 'Windows', ['NUMBER_OF_PROCESSORS' => $processors]),
                new NullLogger(),
            ),
            $parallel,
            $sequential,
        ];
    }
}
