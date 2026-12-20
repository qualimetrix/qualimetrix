<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Pipeline;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyTraversalParticipantInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Run\Collection\DeclarationTraversal;
use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Analysis\Run\Collection\UnreadableSource;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Contract\DependencyGraph\DependencyGraphAnalysisResult;
use Qualimetrix\Analysis\Run\Contract\DependencyGraph\DependencyGraphAnalyzerInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Core\Ast\FileParserInterface;
use Qualimetrix\Core\Ast\ParseException;
use Qualimetrix\Core\Path\PathFactory;
use Throwable;

/**
 * Owns discovery, parsing, AST traversal and graph construction as one analysis.
 *
 * Keeping file terminal states beside graph construction prevents artifact
 * consumers from mistaking a partial graph for a complete one.
 */
final readonly class DependencyGraphAnalyzer implements DependencyGraphAnalyzerInterface
{
    private SourceReader $sourceReader;
    private DeclarationTraversal $traversal;

    public function __construct(
        private ProjectFilesInterface $projectFiles,
        FileParserInterface $fileParser,
        DependencyTraversalParticipantInterface $dependencyVisitor,
        private DependencyGraphBuilderInterface $graphBuilder,
        DeclarationRegistrarFactory $declarationRegistrarFactory,
    ) {
        $this->sourceReader = new SourceReader();
        $this->traversal = new DeclarationTraversal($fileParser, $dependencyVisitor, $declarationRegistrarFactory);
    }

    public function analyze(RunConfiguration $configuration): DependencyGraphAnalysisResult
    {
        $projectRoot = $configuration->projectRoot->canonicalize();
        $discovery = $this->projectFiles->discover($configuration)->withoutReplay();
        $files = $discovery->eligibleFiles;
        $analyzedFiles = [];
        $failures = [];
        /** @var list<Dependency> $dependencies */
        $dependencies = [];
        /** @var list<ClassLikeDeclaration> $classLikeDeclarations */
        $classLikeDeclarations = [];

        foreach ($files as $file) {
            $path = PathFactory::published(PathFactory::fromCliArgument($file->getPathname(), $projectRoot), $projectRoot);

            $source = $this->sourceReader->read($file);
            if ($source instanceof UnreadableSource) {
                $failures[] = new AnalysisFailure($path, AnalysisFailureKind::UnreadableFile, $source->reason);

                continue;
            }

            try {
                $facts = $this->traversal->traverse($file, $source, $path);
                array_push($dependencies, ...$facts['dependencies']);
                array_push($classLikeDeclarations, ...$facts['declarations']);
                $analyzedFiles[] = $path;
            } catch (ParseException $e) {
                $failures[] = new AnalysisFailure($path, AnalysisFailureKind::Parse, $e->getMessage());
            } catch (Throwable $e) {
                $failures[] = new AnalysisFailure($path, AnalysisFailureKind::Processing, $e->getMessage());
            }
        }

        $coverage = new AnalysisCoverage($analyzedFiles, $discovery->generatedExcludedFiles, $failures, $discovery->namedExcluded);

        // The graph export answers the same question about its own input as a
        // check run does: an entry discovery refused is a hole in the graph,
        // and `graph:export` already refuses to publish an incomplete one.
        foreach ($discovery->skippedEntries as $skip) {
            $coverage = $coverage->withSkipped(
                $skip->relativeTo($projectRoot),
                $skip->reason,
                $skip->detail,
            );
        }

        $build = $this->graphBuilder->build($dependencies, $classLikeDeclarations);

        return new DependencyGraphAnalysisResult(
            $build->graph,
            $coverage,
            $build->mixedSpellings,
        );
    }
}
