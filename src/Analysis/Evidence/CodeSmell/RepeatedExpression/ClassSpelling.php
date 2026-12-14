<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\RepeatedExpression;

use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;

/**
 * Class names written in two places, read as the language reads them: a class is looked up by its
 * resolved name case-insensitively, but `Foo::class` yields the name as written, so two `::class`
 * fetches name one string only when their resolved names are spelled alike. `self`, `static` and
 * `parent` are one class in any letter case.
 */
final class ClassSpelling
{
    /** The one pair that never matches. */
    private const UNEQUAL = [[0, 1]];

    public static function sameClass(Name $left, Name $right): bool
    {
        $leftResolved = $left->getAttribute('resolvedName');
        $rightResolved = $right->getAttribute('resolvedName');
        if ($leftResolved instanceof Name && $rightResolved instanceof Name) {
            return strtolower($leftResolved->toString()) === strtolower($rightResolved->toString());
        }

        return $leftResolved === $rightResolved && $left::class === $right::class
            && strtolower($left->toString()) === strtolower($right->toString());
    }

    /**
     * The pairs to compare in place of two class constant fetches' children.
     *
     * @return list<array{mixed, mixed}>
     */
    public static function fetchPairs(ClassConstFetch $left, ClassConstFetch $right): array
    {
        $leftName = self::constantName($left->name);
        $rightName = self::constantName($right->name);
        if ($leftName !== 'class' || $rightName !== 'class' || !$left->class instanceof Name || !$right->class instanceof Name) {
            return [[$left->class, $right->class], [$leftName, $rightName]];
        }

        return self::writtenName($left->class) === self::writtenName($right->class) ? [] : self::UNEQUAL;
    }

    /** The string `::class` yields for a class name, a special name in one letter case. */
    private static function writtenName(Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');

        return $name->isSpecialClassName() ? $name->toLowerString() : ($resolved instanceof Name ? $resolved : $name)->toString();
    }

    private static function constantName(Node $name): mixed
    {
        if ($name instanceof Identifier) {
            return $name->toLowerString() === 'class' ? 'class' : $name->name;
        }

        return $name;
    }
}
