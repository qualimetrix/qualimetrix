<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Core\Ast\OwnClass;

/**
 * Recognizes references to the class whose private members are being inspected, as
 * {@see OwnClass} reads them, with the variables proven to hold an object of the class.
 */
final class OwnClassReference
{
    /**
     * A class position: a name, or an expression whose value is an object or the name of the class
     * (`$this::C`, `$other::h()`).
     *
     * @param array<string, true> $sameClassReceiverVariables
     */
    public static function node(Node $class, UnusedPrivateClassData $data, array $sameClassReceiverVariables = []): bool
    {
        return OwnClass::denotes($class, $data->qualifiedName(), $sameClassReceiverVariables);
    }

    /**
     * An expression whose value is an object of this class: `$this`, `new self`, `clone` of such
     * an object, or a variable proven to hold one.
     *
     * @param array<string, true> $sameClassReceiverVariables
     */
    public static function receiver(Expr $receiver, UnusedPrivateClassData $data, array $sameClassReceiverVariables): bool
    {
        return OwnClass::holdsObject($receiver, $data->qualifiedName(), $sameClassReceiverVariables);
    }

    /** A member name written as an identifier or as a string literal (`$this->{'p'}`). */
    public static function memberName(Node $name): ?string
    {
        return match (true) {
            $name instanceof Identifier => $name->toString(),
            $name instanceof String_ => $name->value,
            default => null,
        };
    }
}
