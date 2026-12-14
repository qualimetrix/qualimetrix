<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Cohesion\OwnReference;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name;
use Qualimetrix\Core\Ast\CallTargetName;
use Qualimetrix\Core\Ast\CaptureInvocation;
use Qualimetrix\Core\Ast\OwnCallable;
use Qualimetrix\Core\Ast\OwnClass;

/**
 * The own method a node calls through an LCOM4 call edge ({@see self::callEdge()}), or names
 * without one ({@see self::referenced()}): a dynamically named own call, a call on another object
 * of the class (`(new self)->m()`, a parameter typed `self`, `$self = $this`), or a callable value
 * naming an own method ({@see OwnCallable}). A non-literal method name gives {@see self::UNNAMED}.
 * Over-matching only keeps helpers.
 */
final class OwnMethod
{
    /** An own method the reference names only dynamically: no method is named ''. */
    public const string UNNAMED = OwnCallable::UNNAMED;

    /** @param array<string, true> $ownObjectVariables variables known to hold an object of the class */
    public static function referenced(Node $node, string $ownClass, array $ownObjectVariables = []): ?string
    {
        $call = match (true) {
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall => [$node->var, $node->name],
            $node instanceof StaticCall => [$node->class, $node->name],
            default => null,
        };
        if ($call === null) {
            return OwnCallable::method($node, $ownClass, $ownObjectVariables);
        }

        return OwnClass::denotes($call[0], $ownClass, $ownObjectVariables) ? CallTargetName::literalMember($call[1]) ?? self::UNNAMED : null;
    }

    /**
     * The callee of an LCOM4 call edge — `$this->m()`, `$this?->m()`, `self::m()`, `static::m()`,
     * `Own::m()` or `$this::m()` with a literal name, `$this->{'m'}()` included — and whether it is
     * a capture nobody calls at once, which only names the method. A non-static call through the
     * own class name forwards `$this` exactly as `self::` does.
     *
     * @return array{string, bool}|null
     */
    public static function callEdge(Node $node, string $ownClass): ?array
    {
        $call = self::ownCall($node, $ownClass);
        $name = $call === null ? null : CallTargetName::literalMember($call->name);

        return $call === null || $name === null ? null : [$name, !CaptureInvocation::invokes($call)];
    }

    private static function ownCall(Node $node, string $ownClass): MethodCall|NullsafeMethodCall|StaticCall|null
    {
        return match (true) {
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall => OwnClass::isThis($node->var) ? $node : null,
            $node instanceof StaticCall => self::forwardsThis($node->class, $ownClass) ? $node : null,
            default => null,
        };
    }

    /** `self`, `static`, the own name or `$this` as the class of a static call. */
    private static function forwardsThis(Node $class, string $ownClass): bool
    {
        return OwnClass::isThis($class) || ($class instanceof Name && OwnClass::denotes($class, $ownClass));
    }
}
