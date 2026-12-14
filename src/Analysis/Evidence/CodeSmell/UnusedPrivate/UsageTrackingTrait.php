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

/**
 * Shared logic for classifying AST nodes as member usages.
 *
 * Recognises member references through:
 * - $this->method() / $sameClass->method() → usedMethods (lowercase: method names are case-insensitive)
 * - self::method() / static:: → usedMethods
 * - a literal callable [$this, 'method'] / [self::class, 'method'] / [static::class, …] → usedMethods
 * - a literal callable string such as 'self::method' or 'App\Subject::method' → usedMethods
 * - $this?->member and $this->{'member'} (a literal name), `$this::` as a class position,
 *   `$other->member` for a parameter typed with this class → same sets
 * - $this->property           → usedProperties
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

        $property = $this->referencedProperty($node, $data, $sameClassReceiverVariables);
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
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall => OwnClassReference::receiver($node->var, $data, $sameClassReceiverVariables)
                ? $this->lowerLiteral($node->name)
                : null,
            $node instanceof StaticCall => $this->isOwnClassNode($node->class, $data, $sameClassReceiverVariables)
                ? $this->lowerLiteral($node->name)
                : null,
            default => LiteralCallableUse::method($node, $data, $sameClassReceiverVariables),
        };
    }

    /** @param array<string, true> $sameClassReceiverVariables */
    private function referencedProperty(Node $node, UnusedPrivateClassData $data, array $sameClassReceiverVariables): ?string
    {
        return match (true) {
            $node instanceof PropertyFetch, $node instanceof NullsafePropertyFetch => OwnClassReference::receiver($node->var, $data, $sameClassReceiverVariables)
                ? OwnClassReference::memberName($node->name)
                : null,
            $node instanceof StaticPropertyFetch => $this->isOwnClassNode($node->class, $data, $sameClassReceiverVariables)
                ? OwnClassReference::memberName($node->name)
                : null,
            default => null,
        };
    }

    /** @param array<string, true> $sameClassReceiverVariables */
    private function referencedConstant(Node $node, UnusedPrivateClassData $data, array $sameClassReceiverVariables): ?string
    {
        $named = OwnMemberText::constantNamedByText($node, $data, $sameClassReceiverVariables);
        if ($named !== null) {
            return $named;
        }

        $name = $node instanceof ClassConstFetch && $this->isOwnClassNode($node->class, $data, $sameClassReceiverVariables)
            ? OwnClassReference::memberName($node->name)
            : null;

        return $name === 'class' ? null : $name;
    }

    private function lowerLiteral(Node $name): ?string
    {
        $literal = OwnClassReference::memberName($name);

        return $literal === null ? null : strtolower($literal);
    }

    /** @param array<string, true> $sameClassReceiverVariables */
    private function isOwnClassNode(Node $class, UnusedPrivateClassData $data, array $sameClassReceiverVariables = []): bool
    {
        return OwnClassReference::node($class, $data, $sameClassReceiverVariables);
    }
}
