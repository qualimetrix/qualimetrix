<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Security\Credential;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Analysis\Evidence\Security\SensitiveNameMatcher;

/**
 * Classifies the node shapes that store a string literal under a name; the
 * literal itself is judged by {@see CredentialValue}.
 */
final class CredentialLiterals
{
    private readonly CredentialValue $value;
    private readonly CredentialDeclarations $declarations;

    public function __construct(private readonly SensitiveNameMatcher $matcher, int $minValueLength)
    {
        $this->value = new CredentialValue($minValueLength);
        $this->declarations = new CredentialDeclarations($matcher, $this->value);
    }

    /** @return list<CredentialLocation> */
    public function locations(Node $node, string $subjectId): array
    {
        return match (true) {
            $node instanceof Assign, $node instanceof AssignOp\Coalesce => $this->assignment($node, $subjectId),
            $node instanceof Node\ArrayItem => $this->arrayItem($node, $subjectId),
            $node instanceof Node\Arg => $this->namedArgument($node, $subjectId),
            default => $this->declarations->locations($node, $subjectId),
        };
    }

    /**
     * The name judged is the one the literal is stored under: the variable,
     * the property of `$object->name`/`Class::$name`, or the string key of
     * `$array['key']`.
     *
     * @return list<CredentialLocation>
     */
    private function assignment(Assign|AssignOp\Coalesce $node, string $subject): array
    {
        $value = self::literal($node->expr);
        $named = $value !== null ? $this->assignedName($node->var) : null;

        return $named !== null && $value !== null ? $this->match($named[0], $value, $node->getStartLine(), $named[1], $subject) : [];
    }

    /** @return array{string, string}|null the name and the pattern it is reported under */
    private function assignedName(Node\Expr $target): ?array
    {
        return match (true) {
            $target instanceof Variable => $this->named(\is_string($target->name) ? $target->name : self::literal($target->name), 'variable'),
            $target instanceof PropertyFetch, $target instanceof StaticPropertyFetch => $this->named($target->name instanceof Node\Expr ? self::literal($target->name) : $target->name->toString(), 'property_assignment'),
            $target instanceof ArrayDimFetch => $this->named($target->dim !== null ? self::literal($target->dim) : null, 'array_key'),
            default => null,
        };
    }

    /** @return array{string, string}|null */
    private function named(?string $name, string $pattern): ?array
    {
        return $name !== null ? [$name, $pattern] : null;
    }

    /** The string a literal or a concatenation of literals evaluates to. */
    private static function literal(Node\Expr $expression): ?string
    {
        if ($expression instanceof String_) {
            return $expression->value;
        }

        if ($expression instanceof Concat) {
            $left = self::literal($expression->left);
            $right = self::literal($expression->right);

            return $left !== null && $right !== null ? $left . $right : null;
        }

        return null;
    }
    /** @return list<CredentialLocation> */ private function arrayItem(Node\ArrayItem $node, string $subject): array
    {
        $key = $node->key !== null ? self::literal($node->key) : null;
        $value = self::literal($node->value);

        return $key !== null && $value !== null ? $this->match($key, $value, $node->getStartLine(), 'array_key', $subject) : [];
    }
    /**
     * A named argument binds its literal to a parameter name as a key binds it in `['password' => ...]`.
     *
     * @return list<CredentialLocation>
     */
    private function namedArgument(Node\Arg $node, string $subject): array
    {
        $value = $node->name !== null && !$node->unpack ? self::literal($node->value) : null;

        return $node->name !== null && $value !== null ? $this->match($node->name->toString(), $value, $node->getStartLine(), 'named_argument', $subject) : [];
    }
    /** @return list<CredentialLocation> */ private function match(string $name, string $value, int $line, string $pattern, string $subject): array
    {
        return $this->matcher->isSensitive($name) && $this->value->isCredential($value) ? [new CredentialLocation($line, $pattern, $subject)] : [];
    }
}
