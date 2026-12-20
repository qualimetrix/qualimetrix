<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Handler;

use PhpParser\Node;
use PhpParser\Node\Expr\Instanceof_;
use PhpParser\Node\Stmt\Catch_;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyContext;

final readonly class CatchInstanceofHandler implements NodeDependencyHandlerInterface
{
    /**
     * @return list<class-string<Node>>
     */
    public static function supportedNodeClasses(): array
    {
        return [Catch_::class, Instanceof_::class];
    }

    public function handle(Node $node, DependencyContext $context): void
    {
        if ($node instanceof Catch_) {
            foreach ($node->types as $type) {
                $context->addDependency(
                    $context->getResolver()->resolve($type),
                    DependencyType::Catch_,
                    $type->getStartLine(),
                );
            }

            return;
        }

        if ($node instanceof Instanceof_) {
            $target = $context->getResolver()->operand($node->class);
            if ($target !== null) {
                $context->addDependency($target, DependencyType::Instanceof_, $node->getStartLine());
            }
        }
    }
}
