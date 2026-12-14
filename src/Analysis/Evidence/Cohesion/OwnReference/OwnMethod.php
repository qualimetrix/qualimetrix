<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Cohesion\OwnReference;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use Qualimetrix\Core\Ast\CallTargetName;
use Qualimetrix\Core\Ast\CaptureInvocation;
use Qualimetrix\Core\Ast\OwnCallable;
use Qualimetrix\Core\Ast\OwnClass;

/**
 * The own method a node calls through an LCOM4 call edge ({@see self::callEdge()}), or names
 * without one ({@see self::referenced()}): a call through the own class name or `$this::`, a
 * dynamically named own call, or a callable value naming an own method ({@see OwnCallable}).
 * A non-literal method name gives {@see self::UNNAMED}. Over-matching only keeps helpers.
 */
final class OwnMethod
{
    /** An own method the reference names only dynamically: no method is named ''. */
    public const string UNNAMED = OwnCallable::UNNAMED;

    public static function referenced(Node $node, string $ownClass): ?string
    {
        // Cohesion measures one object: another instance (`(new self)->m()`,
        // `[new static, 'm']`) names no method of it.
        if ((new NodeFinder())->findFirstInstanceOf($node instanceof New_ ? $node->args : [$node], New_::class) !== null) {
            return null;
        }
        $call = match (true) {
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall => [$node->var, $node->name],
            $node instanceof StaticCall => [$node->class, $node->name],
            default => null,
        };
        if ($call === null) {
            return OwnCallable::method($node, $ownClass);
        }

        return OwnClass::denotes($call[0], $ownClass) ? CallTargetName::literalMember($call[1]) ?? self::UNNAMED : null;
    }

    /**
     * The callee of an LCOM4 call edge — `$this->m()`, `$this?->m()`, `self::m()` or
     * `static::m()` with a literal name, `$this->{'m'}()` included — and whether it is a
     * capture nobody calls at once, which only names the method.
     *
     * @return array{string, bool}|null
     */
    public static function callEdge(Node $node): ?array
    {
        $call = self::ownCall($node);
        $name = $call === null ? null : CallTargetName::literalMember($call->name);

        return $call === null || $name === null ? null : [$name, !CaptureInvocation::invokes($call)];
    }

    private static function ownCall(Node $node): MethodCall|NullsafeMethodCall|StaticCall|null
    {
        $own = match (true) {
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall => OwnClass::isThis($node->var),
            $node instanceof StaticCall => $node->class instanceof Name && \in_array($node->class->toLowerString(), ['self', 'static'], true),
            default => false,
        };

        return $own && ($node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall) ? $node : null;
    }
}
