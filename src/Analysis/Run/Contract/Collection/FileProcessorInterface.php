<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

use Qualimetrix\Analysis\Run\Collection\CollectionOrchestrator;
use Qualimetrix\Core\Path\AbsolutePath;
use SplFileInfo;

/**
 * Interface for processing a single file.
 *
 * Responsible for parsing, collecting metrics, and dependencies from a single PHP file
 * in a single AST traversal. Implementations should handle memory cleanup after processing.
 */
interface FileProcessorInterface
{
    /**
     * Sets the project root used to resolve relative inputs and relativize
     * result paths. Must be called
     * before {@see process()}; called from {@see CollectionOrchestrator::collect()}
     * (sequential side) and from {@see \Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerBootstrap}
     * (parallel side).
     */
    public function setProjectRoot(AbsolutePath $projectRoot, CollectionMode $mode = CollectionMode::Full): void;

    /**
     * Processes a single file: parse -> collect metrics + dependencies -> cleanup.
     *
     * Both metrics and dependencies are collected in a single AST traversal.
     *
     * @param SplFileInfo $file Absolute or relative to the configured project root, including during fallback
     *
     * @return FileProcessingResult Result containing metrics, dependencies, or error
     */
    public function process(SplFileInfo $file, ?SourceRequest $request = null): FileProcessingResult;
}
