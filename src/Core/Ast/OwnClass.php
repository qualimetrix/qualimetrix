<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Scalar\MagicConst;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\UnionType;

/**
 * Whether code denotes the class it is written in, given that class's fully qualified
 * name: a name or a string naming it (`self`, `static`, the fully qualified name), an
 * object of it (`$this`, `new self`, a variable the caller knows to hold one) or a value
 * naming it (`'App\Own'`, `self::class`, `$this::class`, `__CLASS__`, `get_class($this)`,
 * `get_called_class()`, called directly, through the pipe or as an immediate call), in
 * any branch of a conditional. A short name in a namespace denotes another class.
 *
 * Any branch is enough: a caller asking whether a member is referenced keeps it.
 */
final class OwnClass
{
    /**
     * A class position or a value: a name, a string, an object or a class name value.
     *
     * @param array<string, true> $ownObjectVariables variables known to hold an object of the class
     */
    public static function denotes(Node $node, string $ownClass, array $ownObjectVariables = []): bool
    {
        if ($node instanceof Name) {
            $resolved = $node->getAttribute('resolvedName');

            return self::isOwnName(($resolved instanceof Name ? $resolved : $node)->toString(), $ownClass);
        }

        return $node instanceof Expr && array_any(
            ConditionalValue::alternatives($node),
            static fn(Expr $value): bool => self::isObject($value, $ownClass, $ownObjectVariables)
                || self::namesClass($value, $ownClass, $ownObjectVariables),
        );
    }

    /**
     * An expression whose value is an object of the class.
     *
     * @param array<string, true> $ownObjectVariables
     */
    public static function holdsObject(Expr $expr, string $ownClass, array $ownObjectVariables = []): bool
    {
        return array_any(
            ConditionalValue::alternatives($expr),
            static fn(Expr $value): bool => self::isObject($value, $ownClass, $ownObjectVariables),
        );
    }

    /**
     * An expression whose value is the name of the class.
     *
     * @param array<string, true> $ownObjectVariables
     */
    public static function isNameValue(Expr $expr, string $ownClass, array $ownObjectVariables = []): bool
    {
        return array_any(
            ConditionalValue::alternatives($expr),
            static fn(Expr $value): bool => self::namesClass($value, $ownClass, $ownObjectVariables),
        );
    }

    /** A declared type that admits only objects of the class, and null: `self`, the own name, `?self`, `self|null`. */
    public static function isOwnType(?Node $type, string $ownClass): bool
    {
        if ($type instanceof NullableType) {
            return self::isOwnType($type->type, $ownClass);
        }
        if ($type instanceof UnionType) {
            $others = array_values(array_filter(
                $type->types,
                static fn(Node $member): bool => !($member instanceof Identifier && $member->toLowerString() === 'null'),
            ));

            return \count($others) === 1 && \count($type->types) === 2 && self::isOwnType($others[0], $ownClass);
        }

        return $type instanceof Name && self::denotes($type, $ownClass);
    }

    public static function isThis(Node $node): bool
    {
        return $node instanceof Variable && $node->name === 'this';
    }

    /** A written class name, `self`, `static` or the own name, with or without a leading backslash. */
    public static function isOwnName(string $name, string $ownClass): bool
    {
        $lower = strtolower(ltrim($name, '\\'));

        return $lower === 'self' || $lower === 'static' || $lower === strtolower($ownClass);
    }

    /** @param array<string, true> $ownObjectVariables */
    private static function isObject(Expr $value, string $ownClass, array $ownObjectVariables): bool
    {
        return match (true) {
            $value instanceof Variable => \is_string($value->name) && ($value->name === 'this' || isset($ownObjectVariables[$value->name])),
            $value instanceof New_ => $value->class instanceof Name
                ? self::denotes($value->class, $ownClass)
                : $value->class instanceof Expr && self::holdsObject($value->class, $ownClass, $ownObjectVariables),
            default => false,
        };
    }

    /** @param array<string, true> $ownObjectVariables */
    private static function namesClass(Expr $value, string $ownClass, array $ownObjectVariables): bool
    {
        if ($value instanceof ClassConstFetch) {
            return $value->name instanceof Identifier && $value->name->toLowerString() === 'class'
                && self::denotes($value->class, $ownClass, $ownObjectVariables);
        }

        return $value instanceof MagicConst\Class_
            || ($value instanceof String_ && self::isOwnName($value->value, $ownClass))
            || ClassNameCall::namesClass(
                $value,
                static fn(Expr $object): bool => self::holdsObject($object, $ownClass, $ownObjectVariables),
            );
    }
}
