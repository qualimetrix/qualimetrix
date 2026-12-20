<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Parallel;

use Qualimetrix\Analysis\Evidence\Cohesion\Contract\LcomCollectionConfigurableInterface;
use Qualimetrix\Analysis\Evidence\Cohesion\Contract\LcomCollectionConfiguration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyTraversalParticipantInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DerivedCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileMeasurementCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricCollectorInterface;
use Qualimetrix\Analysis\Policy\Inline\Contract\SourceControlExtractorInterface;
use Qualimetrix\Analysis\Policy\Inline\Threshold\RuleValidatorMapFactory;
use Qualimetrix\Analysis\Policy\Inline\Threshold\ThresholdOverrideExtractor;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessorInterface;
use Qualimetrix\Infrastructure\Ast\WorkerParserFactory;
use RuntimeException;

/**
 * Bootstrap for worker processes.
 *
 * Creates and caches a FileProcessor for use in parallel workers.
 * Uses static properties to persist the processor between task executions
 * in the same worker, avoiding repeated initialization overhead.
 *
 * The bootstrap creates a minimal set of services without the full DI container:
 * - PhpFileParser (with optional caching)
 * - CompositeCollector with collectors from passed class names
 * - FileProcessor to orchestrate parsing and collection
 *
 * Collector classes are passed from the main process to ensure workers
 * use the same set of collectors as configured in the DI container.
 *
 * @qmx-threshold coupling.instability 0.882354 -- The worker-side composition rebuilds the registered collector, parser and source-control services for its few task consumers; moving the assembly only transfers those required dependencies.
 */
final class WorkerBootstrap
{
    private const string FILE_MEASUREMENT_COLLECTOR_CLASS = 'Qualimetrix\\Analysis\\Evidence\\Measurement\\FileMeasurement\\CompositeCollector';
    private const string FILE_PROCESSOR_CLASS = 'Qualimetrix\\Analysis\\Run\\Collection\\FileProcessor';
    private const string SOURCE_CONTROL_EXTRACTOR_CLASS = 'Qualimetrix\\Analysis\\Policy\\Inline\\Extraction\\SourceControlExtractor';

    /**
     * Cached FileProcessor instance (static for persistence across tasks).
     */
    private static ?FileProcessorInterface $processor = null;

    /**
     * Cache key based on configuration (to detect changes).
     */
    private static ?string $cacheKey = null;

    public static function getFileProcessor(WorkerSettings $settings): FileProcessorInterface
    {
        self::initializeWorker();
        WorkerComposition::validateDependencyTraversalParticipantClass(
            $settings->composition->dependencyTraversalParticipantClass,
        );
        $newCacheKey = $settings->cacheKey();
        if (self::$processor === null || self::$cacheKey !== $newCacheKey) {
            self::$processor = self::createFileProcessor($settings);
            self::$cacheKey = $newCacheKey;
        }

        return self::$processor;
    }

    public static function initializeWorker(): void
    {
        $nonce = getenv('QMX_WORKER_NOTE_NONCE');
        if (\defined('AMP_WORKER') && \is_string($nonce) && $nonce !== '') {
            WorkerFatalNotes::forWorker($nonce);
        }
    }

    /**
     * Resets the cached processor (useful for testing).
     */
    public static function reset(): void
    {
        self::$processor = null;
        self::$cacheKey = null;
    }

    private static function createFileProcessor(WorkerSettings $settings): FileProcessorInterface
    {
        $composition = $settings->composition;
        $lcomConfiguration = $settings->lcomConfiguration;
        $parser = WorkerParserFactory::create($settings->cacheDir);

        // Create collectors from class names
        $collectors = self::instantiateCollectors($composition->collectorClasses, $lcomConfiguration);
        $derivedCollectors = self::instantiateDerivedCollectors($composition->derivedCollectorClasses, $lcomConfiguration);

        $dependencyTraversalParticipantClass = $composition->dependencyTraversalParticipantClass;
        /** @var DependencyTraversalParticipantInterface $dependencyTraversalParticipant */
        $dependencyTraversalParticipant = new $dependencyTraversalParticipantClass();
        $fileMeasurementCollectorClass = self::validatedImplementationClass(
            self::FILE_MEASUREMENT_COLLECTOR_CLASS,
            FileMeasurementCollectorInterface::class,
        );
        $compositeCollector = new $fileMeasurementCollectorClass(
            $collectors,
            new DeclarationRegistrarFactory(),
            $derivedCollectors,
            $dependencyTraversalParticipant,
        );

        // Build per-rule threshold-override validator map (static lookup, no DI)
        $validators = RuleValidatorMapFactory::build($settings->documentForms, $composition->ruleClasses, \Qualimetrix\Analysis\Evidence\ComputedMetrics\Finding\HealthThresholdOverrideValidator::forBuiltinHealthProducers());
        $thresholdOverrideExtractor = new ThresholdOverrideExtractor($validators);
        $sourceControlExtractorClass = self::validatedImplementationClass(
            self::SOURCE_CONTROL_EXTRACTOR_CLASS,
            SourceControlExtractorInterface::class,
        );
        $sourceControlExtractor = new $sourceControlExtractorClass(thresholdOverrideExtractor: $thresholdOverrideExtractor);

        $fileProcessorClass = self::validatedImplementationClass(
            self::FILE_PROCESSOR_CLASS,
            FileProcessorInterface::class,
        );
        $processor = new $fileProcessorClass(
            parser: $parser,
            collector: $compositeCollector,
            sourceControlExtractor: $sourceControlExtractor,
        );
        $processor->setProjectRoot($settings->projectRoot, $composition->mode);

        return $processor;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $contract
     *
     * @return class-string<T>
     */
    private static function validatedImplementationClass(string $implementation, string $contract): string
    {
        if (!is_a($implementation, $contract, true)) {
            throw new RuntimeException(\sprintf('%s must implement %s', $implementation, $contract));
        }

        return $implementation;
    }

    /**
     * Instantiates collectors from class names.
     *
     * Validates existence and the parallel-safe marker. Constructor arity is
     * not checked; the marker promises construction without container injection.
     *
     * @param list<class-string<MetricCollectorInterface>> $classNames
     *
     * @return list<MetricCollectorInterface>
     */
    private static function instantiateCollectors(
        array $classNames,
        LcomCollectionConfiguration $lcomConfiguration,
    ): array {
        $collectors = [];

        foreach ($classNames as $className) {
            WorkerComposition::assertCollectorInstantiable($className);

            /** @var MetricCollectorInterface $collector */
            $collector = new $className();
            self::applyRuntimeConfiguration($collector, $lcomConfiguration);
            $collectors[] = $collector;
        }

        return $collectors;
    }

    /**
     * Instantiates derived collectors from class names.
     *
     * Validates existence and the parallel-safe marker. Constructor arity is
     * not checked; the marker promises construction without container injection.
     *
     * @param list<class-string<DerivedCollectorInterface>> $classNames
     *
     * @return list<DerivedCollectorInterface>
     */
    private static function instantiateDerivedCollectors(
        array $classNames,
        LcomCollectionConfiguration $lcomConfiguration,
    ): array {
        $collectors = [];

        foreach ($classNames as $className) {
            WorkerComposition::assertCollectorInstantiable($className);

            /** @var DerivedCollectorInterface $collector */
            $collector = new $className();
            self::applyRuntimeConfiguration($collector, $lcomConfiguration);
            $collectors[] = $collector;
        }

        return $collectors;
    }

    private static function applyRuntimeConfiguration(
        object $collector,
        LcomCollectionConfiguration $configuration,
    ): void {
        if ($collector instanceof LcomCollectionConfigurableInterface) {
            $collector->applyLcomCollectionConfiguration($configuration);
        }
    }
}
