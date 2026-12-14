<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Core\Ast\ResolvedName;

/** Identifies methods of this class referenced by literal callable values. */
final class LiteralCallableUse
{
    /**
     * @param array<string, true> $sameClassReceiverVariables
     */
    public static function method(Node $node, UnusedPrivateClassData $data, array $sameClassReceiverVariables): ?string
    {
        $method = match (true) {
            $node instanceof Array_ => self::arrayMethod($node, $data, $sameClassReceiverVariables),
            $node instanceof Arg && $node->value instanceof String_ => OwnMemberText::member($node->value, $data),
            $node instanceof Concat => OwnMemberText::member($node, $data, $sameClassReceiverVariables),
            $node instanceof New_ => self::reflectedMethod($node, $data, $sameClassReceiverVariables),
            default => null,
        };

        return $method === null ? null : strtolower($method);
    }

    /**
     * @param array<string, true> $sameClassReceiverVariables
     */
    private static function arrayMethod(Array_ $node, UnusedPrivateClassData $data, array $sameClassReceiverVariables): ?string
    {
        $elements = self::elementsByIndex($node);
        if ($elements === null || \count($elements) !== 2 || !isset($elements[0], $elements[1]) || !$elements[1] instanceof String_) {
            return null;
        }

        return self::sameClassReceiver($elements[0], $data, $sameClassReceiverVariables) ? $elements[1]->value : null;
    }

    /**
     * The elements of an array written with positional and integer-literal keys, by the index PHP
     * gives them; null when any key or element is not statically known.
     *
     * @return array<int, Expr>|null
     */
    private static function elementsByIndex(Array_ $node): ?array
    {
        $elements = [];
        $next = 0;
        foreach ($node->items as $item) {
            if (!$item instanceof ArrayItem || $item->unpack || $item->byRef) {
                return null;
            }
            if ($item->key === null) {
                $index = $next;
            } elseif ($item->key instanceof Int_) {
                $index = $item->key->value;
            } else {
                return null;
            }
            $elements[$index] = $item->value;
            $next = max($next, $index + 1);
        }

        return $elements;
    }

    /**
     * `new ReflectionMethod($this, 'h')` and `new ReflectionMethod(self::class, 'h')`; the one-argument
     * `Class::h` form is a text and is read as one.
     *
     * @param array<string, true> $sameClassReceiverVariables
     */
    private static function reflectedMethod(New_ $node, UnusedPrivateClassData $data, array $sameClassReceiverVariables): ?string
    {
        if (!$node->class instanceof Name || ResolvedName::className($node->class) !== 'ReflectionMethod') {
            return null;
        }

        $arguments = self::plainArguments($node);
        if (\count($arguments) !== 2 || !$arguments[1]->value instanceof String_) {
            return null;
        }

        return self::sameClassReceiver($arguments[0]->value, $data, $sameClassReceiverVariables) ? $arguments[1]->value->value : null;
    }

    /**
     * The arguments of a call written with positional, non-spread arguments only; empty otherwise.
     *
     * @return list<Arg>
     */
    private static function plainArguments(New_ $node): array
    {
        $arguments = array_values($node->getArgs());
        foreach ($arguments as $argument) {
            if ($argument->unpack || $argument->name !== null) {
                return [];
            }
        }

        return \count($arguments) === \count($node->args) ? $arguments : [];
    }

    /**
     * @param array<string, true> $sameClassReceiverVariables
     */
    private static function sameClassReceiver(Expr $receiver, UnusedPrivateClassData $data, array $sameClassReceiverVariables): bool
    {
        return OwnClassReference::nameValue($receiver, $data, $sameClassReceiverVariables)
            || OwnClassReference::receiver($receiver, $data, $sameClassReceiverVariables);
    }
}
