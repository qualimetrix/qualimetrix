<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Handler;

use PhpParser\Node;
use PhpParser\Node\Stmt\Property;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\AttributeSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyContext;

final readonly class PropertyHandler implements NodeDependencyHandlerInterface
{
    /**
     * @return list<class-string<Node>>
     */
    public static function supportedNodeClasses(): array
    {
        return [Property::class];
    }

    public function handle(Node $node, DependencyContext $context): void
    {
        \assert($node instanceof Property);

        TypeDependencyHelper::registerHooks($node, $context);
        if ($node->type !== null) {
            TypeDependencyHelper::processType($node->type, DependencyType::PropertyType, $context, !$node->isPrivate());
        }

        TypeDependencyHelper::processAttributes($node->attrGroups, $node->getStartLine(), AttributeSite::Property, $context);
    }
}
