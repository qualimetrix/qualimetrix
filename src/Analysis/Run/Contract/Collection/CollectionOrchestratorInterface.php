<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use SplFileInfo;

/**
 * Interface for orchestrating the collection phase.
 *
 * Coordinates processing of multiple files, either sequentially or in parallel,
 * and registers collected metrics in the repository. Metrics and dependencies
 * are collected in a single AST traversal per file.
 */
interface CollectionOrchestratorInterface
{
    /**
     * Collects metrics and dependencies from all files.
     *
     * Both metrics and dependencies are collected in a single AST traversal per file.
     *
     * @param list<SplFileInfo> $files Files to process
     * @param MetricRepositoryInterface $repository Repository to store metrics
     * @param AbsolutePath $projectRoot Project root used to relativize result file paths
     * @param array<string, SourceVersionInterface> $sourceVersions
     * @param array<string, true> $requestedSources Pre-admitted original SplFileInfo::getPathname() keys, independent of roster observation
     *
     * @return CollectionPhaseOutput Result summary + dependencies (separated by lifecycle)
     */
    public function collect(
        array $files,
        MetricRepositoryInterface $repository,
        AbsolutePath $projectRoot,
        CollectionMode $mode = CollectionMode::Full,
        array $sourceVersions = [],
        bool $shouldObserveSources = false,
        array $requestedSources = [],
    ): CollectionPhaseOutput;
}
