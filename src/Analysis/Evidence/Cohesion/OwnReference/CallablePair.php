<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Cohesion\OwnReference;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Core\Ast\ResolvedName;

/**
 * The owner and method a callable array or `new ReflectionMethod(...)` names, bound
 * as PHP binds them: an array by its keys 0 and 1, written or implicit, the
 * constructor's arguments by position or by parameter name.
 */
final class CallablePair
{
    /** @return array{Node, Node}|null */
    public static function of(Node $node): ?array
    {
        $parts = match (true) {
            $node instanceof Array_ => self::arrayElements($node),
            $node instanceof New_ => self::reflectionArguments($node),
            default => [],
        };

        return \count($parts) === 2 && isset($parts[0], $parts[1]) ? [$parts[0], $parts[1]] : null;
    }

    /**
     * An integer string key counts as the integer; any other key, or an unpacked
     * element, makes the array no callable pair.
     *
     * @return array<int, Node>
     */
    private static function arrayElements(Array_ $array): array
    {
        $elements = [];
        $next = 0;
        foreach ($array->items as $item) {
            $key = match (true) {
                $item->unpack => null,
                $item->key === null => $next,
                $item->key instanceof Int_ => $item->key->value,
                $item->key instanceof String_ && preg_match('/^(?:0|[1-9]\d*)$/', $item->key->value) === 1 => (int) $item->key->value,
                default => null,
            };
            if ($key === null) {
                return [];
            }
            $elements[$key] = $item->value;
            $next = max($next, $key + 1);
        }

        return $elements;
    }

    /**
     * `ReflectionMethod::__construct($objectOrMethod, $method)`'s arguments, when
     * the class resolves to the built-in one.
     *
     * @return array<int, Node>
     */
    private static function reflectionArguments(New_ $new): array
    {
        if (!$new->class instanceof Name || !ResolvedName::sameClass(ResolvedName::className($new->class) ?? '', 'ReflectionMethod')) {
            return [];
        }
        $parameters = ['objectOrMethod' => 0, 'method' => 1];
        $bound = [];
        foreach ($new->getRawArgs() as $position => $argument) {
            if (!$argument instanceof Arg || $argument->unpack) {
                return [];
            }
            $bound[$argument->name === null ? $position : $parameters[$argument->name->toString()] ?? -1] = $argument->value;
        }

        return $bound;
    }
}
