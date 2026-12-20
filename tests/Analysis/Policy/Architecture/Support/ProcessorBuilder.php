<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Support;

use Qualimetrix\Analysis\Configuration\Pipeline\ConfigurationPipeline;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureFactoryResult;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;

/**
 * Helper for unit tests that exercise rules consuming
 * {@see \Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy}.
 *
 * Wires a concrete {@see ArchitecturePolicy} through the same lifecycle
 * the pipeline uses in production: {@code replace} → {@code prepare}. The
 * graph and metric repository are optional — pass them when the rule needs
 * them, otherwise empty stand-ins are used.
 */
final class ProcessorBuilder
{
    /**
     * Returns a processor in the {@code prepared} state with the supplied
     * configuration bound. Pass {@code null} to leave the processor in the
     * empty state (matching the production "no architecture: section" case
     * where ConfigurationPipeline still hands an empty configuration to the
     * processor).
     */
    public static function prepared(
        ?ViewDefinition $configuration,
        ?DependencyGraphInterface $graph = null,
        ?MetricRepositoryInterface $repository = null,
        ?ArchitecturePolicy $processor = null,
    ): ArchitecturePolicy {
        $processor ??= new ArchitecturePolicy();
        $processor->reset();

        if ($configuration === null) {
            return $processor;
        }

        $processor->replace(new ArchitectureFactoryResult(new \Qualimetrix\Analysis\Policy\Architecture\View\ViewSet($configuration->isEmpty() ? [] : [$configuration])));
        $processor->prepare(
            $graph ?? AdjacencyGraphBuilder::empty(),
            self::classPathsFromRepository($repository),
        );

        return $processor;
    }

    public static function empty(): ViewDefinition
    {
        return new ViewDefinition(
            new LayerRegistry([]),
            new LayerPolicy([]),
            CoverageMode::Ignore,
        );
    }

    /**
     * @return list<SymbolPath>
     */
    private static function classPathsFromRepository(?MetricRepositoryInterface $repository): array
    {
        if ($repository === null) {
            return [];
        }

        /** @var list<SymbolPath> $paths */
        $paths = [];
        foreach ($repository->allClassDeclarations() as $symbol) {
            $paths[] = $symbol->symbolPath;
        }

        return $paths;
    }

    /**
     * Shared lightweight repository factory for callers that just need a
     * fresh InMemoryMetricRepository instance.
     */
    public static function emptyRepository(): InMemoryMetricRepository
    {
        return new InMemoryMetricRepository();
    }
}
