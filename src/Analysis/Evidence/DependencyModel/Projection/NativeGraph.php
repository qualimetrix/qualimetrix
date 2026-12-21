<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Projection;

use Qualimetrix\Analysis\Evidence\DependencyModel\ClassCouplings;
use Qualimetrix\Analysis\Evidence\DependencyModel\LogicalGraphInventory;
use Qualimetrix\Analysis\Evidence\DependencyModel\NamespaceCouplings;

/** Coupling indexes and logical inventory independent of documented references. */
final readonly class NativeGraph
{
    public function __construct(
        public ClassCouplings $classCouplings,
        public NamespaceCouplings $namespaceCouplings,
        public LogicalGraphInventory $inventory,
    ) {}
}
