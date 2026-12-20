<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Handler;

use PhpParser\Node;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyContext;

interface NodeDependencyHandlerInterface
{
    /**
     * @return list<class-string<Node>>
     */
    public static function supportedNodeClasses(): array;

    public function handle(Node $node, DependencyContext $context): void;
}
