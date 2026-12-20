<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Handler;

use PhpParser\Node;
use PhpParser\Node\Expr\New_;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyContext;

final readonly class InstantiationHandler implements NodeDependencyHandlerInterface
{
    /**
     * @return list<class-string<Node>>
     */
    public static function supportedNodeClasses(): array
    {
        return [New_::class];
    }

    public function handle(Node $node, DependencyContext $context): void
    {
        \assert($node instanceof New_);

        $target = $context->getResolver()->operand($node->class);
        if ($target !== null) {
            $context->addDependency($target, DependencyType::New_, $node->getStartLine());
        }
    }
}
