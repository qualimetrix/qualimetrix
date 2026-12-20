<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Handler;

use PhpParser\Node;
use PhpParser\Node\Stmt\TraitUse;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyContext;

final readonly class TraitUseHandler implements NodeDependencyHandlerInterface
{
    /**
     * @return list<class-string<Node>>
     */
    public static function supportedNodeClasses(): array
    {
        return [TraitUse::class];
    }

    public function handle(Node $node, DependencyContext $context): void
    {
        \assert($node instanceof TraitUse);

        foreach ($node->traits as $trait) {
            $context->addClassLikeDependency(
                $context->getResolver()->resolve($trait),
                DependencyType::TraitUse,
                $trait->getStartLine(),
            );
        }
    }
}
