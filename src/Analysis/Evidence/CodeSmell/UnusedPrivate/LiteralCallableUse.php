<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Core\Ast\OwnCallable;

/**
 * Identifies methods of this class referenced by literal callable values ({@see OwnCallable}).
 * A callable text counts only as an argument, and a value naming no literal method is no use.
 */
final class LiteralCallableUse
{
    /**
     * @param array<string, true> $sameClassReceiverVariables
     *
     * @return ?string Lowercase method name
     */
    public static function method(Node $node, UnusedPrivateClassData $data, array $sameClassReceiverVariables): ?string
    {
        $value = match (true) {
            $node instanceof Arg => $node->value instanceof String_ ? $node->value : null,
            $node instanceof String_ => null,
            default => $node,
        };
        $method = $value === null ? null : OwnCallable::method($value, $data->qualifiedName(), $sameClassReceiverVariables);

        return $method === null || $method === OwnCallable::UNNAMED ? null : strtolower($method);
    }
}
