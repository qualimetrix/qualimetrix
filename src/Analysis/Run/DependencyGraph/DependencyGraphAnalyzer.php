<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\DependencyGraph;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyTraversalParticipantInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Run\Collection\DeclarationTraversal;
use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Analysis\Run\Collection\UnreadableSource;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Contract\DependencyGraph\DependencyGraphAnalysisResult;
use Qualimetrix\Analysis\Run\Contract\DependencyGraph\DependencyGraphAnalyzerInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Core\Ast\FileParserInterface;
use Qualimetrix\Core\Ast\ParseException;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;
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
        $collection = new GraphCollection();
        foreach ($discovery->eligibleFiles as $file) {
            $path = PathFactory::published(PathFactory::fromCliArgument($file->getPathname(), $projectRoot), $projectRoot);
            $collection->record($path, $this->fileFacts($file, $path));
        }

        return $collection->finish($discovery, $projectRoot, $this->graphBuilder);
    }

    /** @return array{declarations: list<ClassLikeDeclaration>, dependencies: list<Dependency>}|AnalysisFailure */
    private function fileFacts(SplFileInfo $file, RelativePath $path): array|AnalysisFailure
    {
        $source = $this->sourceReader->read($file);
        if ($source instanceof UnreadableSource) {
            return new AnalysisFailure($path, AnalysisFailureKind::UnreadableFile, $source->reason);
        }

        try {
            return $this->traversal->traverse($file, $source, $path);
        } catch (ParseException $e) {
            return new AnalysisFailure($path, AnalysisFailureKind::Parse, $e->getMessage());
        } catch (Throwable $e) {
            return new AnalysisFailure($path, AnalysisFailureKind::Processing, $e->getMessage());
        }
    }
}
