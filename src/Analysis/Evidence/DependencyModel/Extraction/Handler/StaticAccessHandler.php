<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Handler;

use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyContext;

final readonly class StaticAccessHandler implements NodeDependencyHandlerInterface
{
    /**
     * @return list<class-string<Node>>
     */
    public static function supportedNodeClasses(): array
    {
        return [StaticCall::class, StaticPropertyFetch::class, ClassConstFetch::class];
    }

    public function handle(Node $node, DependencyContext $context): void
    {
        if ($node instanceof StaticCall) {
            $this->processStaticAccess($node->class, DependencyType::StaticCall, $node->getStartLine(), $context);

            return;
        }

        if ($node instanceof StaticPropertyFetch) {
            $this->processStaticAccess($node->class, DependencyType::StaticPropertyFetch, $node->getStartLine(), $context);

            return;
        }

        if ($node instanceof ClassConstFetch) {
            $this->processStaticAccess($node->class, DependencyType::ClassConstFetch, $node->getStartLine(), $context);
        }
    }

    private function processStaticAccess(Node $class, DependencyType $type, int $line, DependencyContext $context): void
    {
        $target = $context->getResolver()->operand($class);
        if ($target !== null) {
            $context->addDependency($target, $type, $line);
        }
    }
}
