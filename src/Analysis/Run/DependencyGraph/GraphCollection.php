<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\DependencyGraph;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\DependencyGraph\DependencyGraphAnalysisResult;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;

/** Successful traversals contribute both graph inputs and coverage in discovery order. */
final class GraphCollection
{
    /** @var list<RelativePath> */
    private array $analyzed = [];
    /** @var list<AnalysisFailure> */
    private array $failures = [];
    /** @var list<Dependency> */
    private array $dependencies = [];
    /** @var list<ClassLikeDeclaration> */
    private array $declarations = [];

    /** @param array{declarations: list<ClassLikeDeclaration>, dependencies: list<Dependency>}|AnalysisFailure $facts */
    public function record(RelativePath $path, array|AnalysisFailure $facts): void
    {
        if ($facts instanceof AnalysisFailure) {
            $this->failures[] = $facts;

            return;
        }
        array_push($this->dependencies, ...$facts['dependencies']);
        array_push($this->declarations, ...$facts['declarations']);
        $this->analyzed[] = $path;
    }

    public function finish(DiscoveredProjectFiles $files, AbsolutePath $root, DependencyGraphBuilderInterface $builder): DependencyGraphAnalysisResult
    {
        $coverage = $this->coverage($files, $root);
        $build = $builder->build($this->dependencies, $this->declarations);

        return new DependencyGraphAnalysisResult($build->graph, $coverage, $build->mixedSpellings);
    }

    private function coverage(DiscoveredProjectFiles $files, AbsolutePath $root): AnalysisCoverage
    {
        $coverage = new AnalysisCoverage($this->analyzed, $files->generatedExcludedFiles, $this->failures, $files->namedExcluded);
        // A refusal before traversal also makes the graph incomplete.
        foreach ($files->skippedEntries as $skip) {
            $coverage = $coverage->withSkipped($skip->relativeTo($root), $skip->reason, $skip->detail);
        }

        return $coverage;
    }
}
