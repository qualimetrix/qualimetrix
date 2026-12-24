<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Reach;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachTree;

/**
 * One physical occurrence between two search vertices. An implementation hop
 * runs against its `extends` or `implements` occurrence, from supertype to subtype.
 *
 * @phpstan-import-type Step from ReachTree
 */
final readonly class Hop
{
    public function __construct(
        public string $from,
        public string $to,
        public Dependency $edge,
    ) {}

    /** NUL cannot occur in a class name and sorts before every byte that can. */
    public static function demanded(string $name): string
    {
        return $name . "\0";
    }

    public static function nameOf(string $vertex): string
    {
        return rtrim($vertex, "\0");
    }

    /** Whether the source itself, not an anonymous class inside it, declares the target as a parent. */
    public function inherits(): bool
    {
        return \in_array($this->edge->type, [DependencyType::Extends, DependencyType::Implements], true)
            && !$this->edge->describesNestedAnonymousClass;
    }

    /** Whether the occurrence means exactly its target, so that no subtype can take its place. */
    public function namesOneClass(): bool
    {
        return \in_array($this->edge->type, [
            DependencyType::Extends, DependencyType::Implements, DependencyType::TraitUse,
            DependencyType::New_, DependencyType::Attribute,
        ], true);
    }

    public function documents(): bool
    {
        return $this->edge->type === DependencyType::Docblock;
    }

    /** @return Step */
    public function step(): array
    {
        $from = self::nameOf($this->from);

        return [
            'from' => $from,
            'to' => self::nameOf($this->to),
            'kind' => $from === $this->edge->sourceLogical()->toString() ? $this->edge->type->value : ReachTree::IMPLEMENTATION,
            'edge' => $this->edge,
        ];
    }
}
