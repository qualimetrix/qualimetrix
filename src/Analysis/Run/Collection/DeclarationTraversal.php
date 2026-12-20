<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Collection;

use PhpParser\NodeTraverser;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyTraversalParticipantInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Core\Ast\FileParserInterface;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;

final readonly class DeclarationTraversal
{
    public function __construct(
        private FileParserInterface $fileParser,
        private DependencyTraversalParticipantInterface $dependencyVisitor,
        private DeclarationRegistrarFactory $declarationRegistrarFactory,
    ) {}

    /**
     * The diagnostic file may no longer exist. Only the supplied bytes are parsed.
     *
     * @return array{declarations: list<ClassLikeDeclaration>, dependencies: list<Dependency>}
     */
    public function traverse(SplFileInfo $file, string $source, RelativePath $path): array
    {
        $ast = $this->fileParser->parseContent($file, $source);
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        // The registrar's beforeTraverse() must finalize every rank before the participant asks.
        $registrar = $this->declarationRegistrarFactory->createForFile();
        $traverser->addVisitor($registrar);
        $traverser->addVisitor($this->dependencyVisitor);
        $this->dependencyVisitor->beginFile($path, $registrar->index());
        $traverser->traverse($ast);

        return [
            'dependencies' => $this->dependencyVisitor->dependencies(),
            'declarations' => $this->dependencyVisitor->classLikeDeclarations(),
        ];
    }

}
