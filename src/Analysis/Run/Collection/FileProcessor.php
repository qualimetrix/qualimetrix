<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Collection;

use LogicException;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableMetricsProviderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassMetricsProviderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CollectionOutput;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileMeasurementCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceMetricProviderInterface;
use Qualimetrix\Analysis\Policy\Inline\Contract\SourceControlExtractorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SuccessfulFileProcessing;
use Qualimetrix\Core\Ast\FileParserInterface;
use Qualimetrix\Core\Ast\ParseException;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolPath;
use SplFileInfo;

/**
 * Processes a source file while keeping parsing, collection, and
 * collection-wire assembly. Declaration binding and source
 * control extraction are immutable downstream results: they receive the AST,
 * the source it was parsed from and collected metrics but do not invoke collectors or alter
 * the FileProcessingResult transport. Parse failures remain terminal
 * results, so sequential and parallel callers preserve the contract.
 */
final class FileProcessor implements FileProcessorInterface
{
    private ?AbsolutePath $projectRoot = null;
    private readonly SourceReader $sourceReader;
    private readonly FileMeasurementCollectorInterface $fullCollector;
    private CollectionMode $mode = CollectionMode::Full;

    public function __construct(
        private readonly FileParserInterface $parser,
        private FileMeasurementCollectorInterface $collector,
        private readonly SourceControlExtractorInterface $sourceControlExtractor,
    ) {
        $this->sourceReader = new SourceReader();
        $this->fullCollector = $collector;
    }

    /**
     * Sets the project root used to relativize file paths. The orchestrator
     * (sequential side) and {@see WorkerBootstrap} (parallel side) both call
     * this before invoking {@see process()} so projectRoot isn't carried as a
     * cross-namespace constructor dependency.
     */
    public function setProjectRoot(AbsolutePath $projectRoot, CollectionMode $mode = CollectionMode::Full): void
    {
        $this->collector = match ($mode) {
            CollectionMode::Full => $this->fullCollector,
            CollectionMode::Declarations => $this->fullCollector->forDeclarations($this->sourceControlExtractor->needsCallableBindings(...)),
        };
        $this->mode = $mode;
        $this->projectRoot = $projectRoot;
    }

    public function process(SplFileInfo $file): FileProcessingResult
    {
        if ($this->projectRoot === null) {
            throw new LogicException('projectRoot must be set via setProjectRoot() before process()');
        }

        $relativePath = PathFactory::published(
            PathFactory::fromCliArgument($file->getPathname(), $this->projectRoot),
            $this->projectRoot,
        );

        $source = $this->sourceReader->read($file);
        if ($source instanceof UnreadableSource) {
            return FileProcessingResult::failure($relativePath, $source->reason, FileProcessingFailureKind::UnreadableFile);
        }

        try {
            $payload = $this->measure($file, $relativePath, $source);
        } catch (ParseException $e) {
            return self::parseFailure($relativePath, $e->getMessage());
        }

        return FileProcessingResult::success(filePath: $relativePath, payload: $payload, mode: $this->mode);
    }

    private static function parseFailure(RelativePath $filePath, string $error): FileProcessingResult
    {
        return FileProcessingResult::failure(
            filePath: $filePath,
            error: $error,
            kind: FileProcessingFailureKind::Parse,
        );
    }

    /** The AST and source are released before cycle collection. */
    private function measure(SplFileInfo $file, RelativePath $relativePath, string $source): SuccessfulFileProcessing
    {
        $ast = $this->parser->parseContent($file, $source);
        $this->collector->reset();
        $this->collector->measureSource($source);
        $output = $this->collectMeasurements($file, $ast, $relativePath);

        $callableMetrics = $this->extractCallableMetrics($relativePath);
        $classMetrics = $this->extractClassMetrics($relativePath);
        $namespaceMetrics = $this->extractNamespaceMetrics();
        $full = $this->mode === CollectionMode::Full;
        $controls = $full || $this->sourceControlExtractor->needsCallableBindings($source)
            ? $this->sourceControlExtractor->extract($ast, $source, $relativePath, $callableMetrics, $classMetrics)
            : null;

        unset($ast, $source);
        if ($full && gc_enabled()) {
            gc_collect_cycles();
        }

        return new SuccessfulFileProcessing(
            fileBag: $output->metrics,
            classLikeDeclarations: $output->classLikeDeclarations,
            callableMetrics: $full ? $callableMetrics : [],
            classMetrics: $classMetrics,
            namespaceMetrics: $namespaceMetrics,
            dependencies: $output->dependencies,
            suppressions: $controls->suppressions ?? [],
            thresholdOverrides: $controls->thresholdOverrides ?? [],
            thresholdDiagnostics: $controls->thresholdDiagnostics ?? [],
        );
    }

    /** @param array<\PhpParser\Node> $ast */
    private function collectMeasurements(SplFileInfo $file, array $ast, RelativePath $filePath): CollectionOutput
    {
        return $this->collector->collect($file, $ast, $filePath);
    }

    /**
     * Extracts callable-level metrics from collectors without collapsing
     * distinct declarations that share a logical FQN.
     *
     * @return list<\Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics>
     */
    private function extractCallableMetrics(RelativePath $file): array
    {
        /** @var array<string, \Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics> $callables */
        $callables = [];

        foreach ($this->collector->getCollectors() as $collector) {
            if (!$collector instanceof CallableMetricsProviderInterface) {
                continue;
            }

            foreach ($collector->getCallablesWithMetrics($file) as $callable) {
                $key = $callable->declarationPath->toCanonical();
                $callables[$key] = isset($callables[$key])
                    ? $this->mergeCallableMetrics($callables[$key], $callable, $key)
                    : $callable;
            }
        }

        return array_values($callables);
    }

    /**
     * Merging by canonical key assumes one key means one declaration. The
     * assumption is checked here rather than assumed: two producers that
     * disagreed about a declaration number would report two different
     * declarations under one key, and their file positions would differ.
     */
    private function mergeCallableMetrics(
        \Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics $existing,
        \Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics $callable,
        string $key,
    ): \Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics {
        self::assertCompatibleCallables($existing, $callable, $key);

        return new \Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics(
            $existing->declarationPath,
            $existing->startFilePos,
            $existing->kind,
            $existing->anonymousSyntax,
            $existing->lexicalClassContext,
            $existing->classAggregationOwner,
            $existing->metrics->merge($callable->metrics),
            $existing->sourceLine ?? $callable->sourceLine,
            $existing->anonymousClassContext,
        );
    }

    private static function assertCompatibleCallables(
        \Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics $existing,
        \Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics $callable,
        string $key,
    ): void {
        if ($existing->startFilePos !== $callable->startFilePos) {
            throw new LogicException(\sprintf(
                'Callable declaration %s was collected at file positions %d and %d',
                $key,
                $existing->startFilePos,
                $callable->startFilePos,
            ));
        }

        if ($existing->sourceLine !== null
            && $callable->sourceLine !== null
            && $existing->sourceLine !== $callable->sourceLine
        ) {
            throw new LogicException(\sprintf(
                'Callable collectors disagree on source line for %s',
                $key,
            ));
        }

        if (!self::sameClassOwner($existing, $callable)) {
            throw new LogicException(\sprintf('Callable collectors disagree on class owner for %s', $key));
        }
    }

    private static function sameClassOwner(
        \Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics $first,
        \Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics $second,
    ): bool {
        return [
            $first->kind,
            $first->anonymousSyntax,
            $first->lexicalClassContext?->toCanonical(),
            $first->classAggregationOwner?->toCanonical(),
            $first->anonymousClassContext,
        ] === [
            $second->kind,
            $second->anonymousSyntax,
            $second->lexicalClassContext?->toCanonical(),
            $second->classAggregationOwner?->toCanonical(),
            $second->anonymousClassContext,
        ];
    }

    /**
     * @return array<string, array{subject: \Qualimetrix\Core\Symbol\MetricSubject, metrics: MetricBag, line: int, start: int}>
     */
    private function extractClassMetrics(RelativePath $file): array
    {
        $classMetrics = [];

        foreach ($this->collector->getCollectors() as $collector) {
            if ($collector instanceof ClassMetricsProviderInterface) {
                foreach ($collector->getClassesWithMetrics($file) as $classWithMetrics) {
                    $key = $classWithMetrics->subject->toCanonical();
                    if (isset($classMetrics[$key])) {
                        self::assertOneClassDeclarationPerKey($key, $classMetrics[$key]['start'], $classWithMetrics->startFilePos);
                        $classMetrics[$key]['metrics'] = $classMetrics[$key]['metrics']->merge($classWithMetrics->metrics);
                    } else {
                        $classMetrics[$key] = [
                            'subject' => $classWithMetrics->subject,
                            'metrics' => $classWithMetrics->metrics,
                            'line' => $classWithMetrics->line,
                            'start' => $classWithMetrics->startFilePos,
                        ];
                    }
                }
            }
        }

        return $classMetrics;
    }

    /**
     * Merging by canonical key assumes one key means one declaration; two
     * producers that disagreed about a class declaration number would report
     * two different declarations under one key, at two file positions.
     */
    private static function assertOneClassDeclarationPerKey(string $key, int $existing, int $collected): void
    {
        if ($existing !== $collected) {
            throw new LogicException(\sprintf(
                'Class declaration %s was collected at file positions %d and %d',
                $key,
                $existing,
                $collected,
            ));
        }
    }

    /**
     * @return array<string, array{symbolPath: SymbolPath, metrics: MetricBag, line: int}>
     */
    private function extractNamespaceMetrics(): array
    {
        $namespaceMetrics = [];

        foreach ($this->collector->getCollectors() as $collector) {
            if (!$collector instanceof NamespaceMetricProviderInterface) {
                continue;
            }

            foreach ($collector->getNamespacesWithMetrics() as $namespaceWithMetrics) {
                $symbolPath = $namespaceWithMetrics->getSymbolPath();
                $key = $symbolPath->toCanonical();
                if (isset($namespaceMetrics[$key])) {
                    $namespaceMetrics[$key]['metrics'] = $namespaceMetrics[$key]['metrics']->merge($namespaceWithMetrics->metrics);
                } else {
                    $namespaceMetrics[$key] = [
                        'symbolPath' => $symbolPath,
                        'metrics' => $namespaceWithMetrics->metrics,
                        'line' => $namespaceWithMetrics->line,
                    ];
                }
            }
        }

        return $namespaceMetrics;
    }
}
