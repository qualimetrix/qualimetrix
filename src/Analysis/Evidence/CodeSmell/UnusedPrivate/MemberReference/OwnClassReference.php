<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\MemberReference;

use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Core\Ast\OwnClass;

/** Reads the class and the member a reference in the inspected class names. */
final class OwnClassReference
{
    /** A class position that names the class, or holds a value whose class is not written there. */
    public static function mayBe(Node $class, string $ownClass): bool
    {
        return !$class instanceof Name || OwnClass::denotes($class, $ownClass);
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
