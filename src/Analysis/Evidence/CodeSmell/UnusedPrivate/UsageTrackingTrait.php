<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\MemberReference\LiteralCallableUse;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\MemberReference\OwnClassReference;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\MemberReference\OwnMemberText;

/**
 * Shared logic for classifying AST nodes as member usages.
 *
 * Recognises member references through:
 * - `->name` on any receiver → usedMethods (lowercase: method names are case-insensitive) or usedProperties.
 *   PHP lets a class read the private members of any object of its own type, and that type is often known
 *   only from a value (`instanceof self`, a documented `list<self>`, the result of a call). Deleting a used
 *   member is a fatal error, so the name alone counts
 * - self::method() / static:: → usedMethods
 * - a literal callable [$this, 'method'] / [self::class, 'method'] / [static::class, …] → usedMethods
 * - a literal callable string such as 'self::method' or 'App\Subject::method' → usedMethods
 * - $this?->member and $this->{'member'} (a literal name), `$object::` as a class position → same sets
 * - self::$prop / static::    → usedProperties
 * - self::CONST / static::    → usedConstants
 *
  * @qmx-threshold coupling.instability 0.857144 -- This subject implements an owner-declared outward protocol with intentionally few incoming readers; the finite boundary preserves visibility of additional dependencies.
 */
trait UsageTrackingTrait
{
    /**
     * Classify a single AST node and record the referenced member in $data.
     *
     * @param array<string, true> $sameClassReceiverVariables
     * @param string|null $callingMethod Lowercase name of the enclosing method; a call to it is recursion, not a usage
     */
    private function trackUsage(
        Node $node,
        UnusedPrivateClassData $data,
        array $sameClassReceiverVariables = [],
        ?string $callingMethod = null,
    ): void {
        $method = $this->referencedMethod($node, $data, $sameClassReceiverVariables);
        if ($method !== null) {
            if ($method !== $callingMethod) {
                $data->usedMethods[$method] = true;
            }

            return;
        }

        $property = $this->referencedProperty($node, $data);
        if ($property !== null) {
            $data->usedProperties[$property] = true;

            return;
        }

        $constant = $this->referencedConstant($node, $data, $sameClassReceiverVariables);
        if ($constant !== null) {
            $data->usedConstants[$constant] = true;
        }
    }

    /**
     * @param array<string, true> $sameClassReceiverVariables
     *
     * @return ?string Lowercase method name
     */
    private function referencedMethod(Node $node, UnusedPrivateClassData $data, array $sameClassReceiverVariables): ?string
    {
        return match (true) {
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall => $this->lowerLiteral($node->name),
            $node instanceof StaticCall => OwnClassReference::mayBe($node->class, $data->qualifiedName())
                ? $this->lowerLiteral($node->name)
                : null,
            default => LiteralCallableUse::method($node, $data->qualifiedName(), $sameClassReceiverVariables),
        };
    }

    private function referencedProperty(Node $node, UnusedPrivateClassData $data): ?string
    {
        return match (true) {
            $node instanceof PropertyFetch, $node instanceof NullsafePropertyFetch => OwnClassReference::memberName($node->name),
            $node instanceof StaticPropertyFetch => OwnClassReference::mayBe($node->class, $data->qualifiedName())
                ? OwnClassReference::memberName($node->name)
                : null,
            default => null,
        };
    }

    /** @param array<string, true> $sameClassReceiverVariables */
    private function referencedConstant(Node $node, UnusedPrivateClassData $data, array $sameClassReceiverVariables): ?string
    {
        $named = OwnMemberText::constantNamedByText($node, $data->qualifiedName(), $sameClassReceiverVariables);
        if ($named !== null) {
            return $named;
        }

        $name = $node instanceof ClassConstFetch && OwnClassReference::mayBe($node->class, $data->qualifiedName())
            ? OwnClassReference::memberName($node->name)
            : null;

        return $name === 'class' ? null : $name;
    }

    private function lowerLiteral(Node $name): ?string
    {
        $literal = OwnClassReference::memberName($name);

        return $literal === null ? null : strtolower($literal);
    }
}
