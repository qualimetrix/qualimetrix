<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Cohesion\OwnReference;

use PhpParser\Node;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use Qualimetrix\Core\Ast\CallTargetName;

final class OwnProperty
{
    /**
     * `$this?->p` is `$this->p`: `$this` is never null.
     *
     * @phpstan-assert-if-true PropertyFetch|NullsafePropertyFetch $node
     */
    public static function isFetch(Node $node): bool
    {
        return ($node instanceof PropertyFetch || $node instanceof NullsafePropertyFetch)
            && $node->var instanceof Variable
            && $node->var->name === 'this';
    }

    public static function literalName(PropertyFetch|NullsafePropertyFetch $node): ?string
    {
        return CallTargetName::literalMemberSpelling($node->name);
    }
}
