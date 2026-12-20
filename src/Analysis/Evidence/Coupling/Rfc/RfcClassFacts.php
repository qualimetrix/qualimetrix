<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Rfc;

use PhpParser\Node;

/** File-owned rows contain no AST references and survive metric-bag transport. */
final readonly class RfcClassFacts
{
    /** @param list<array<string, scalar>> $rows */
    public function __construct(public string $namespace, public string $className, public int $line, public int $startFilePos, public array $rows, private ?string $compositionKind = null) {}

    public static function forComposition(Node\Stmt\ClassLike $node, string $namespace, int $anonymousDepth): self
    {
        $rows = [];
        foreach ($node->getTraitUses() as $use) {
            RfcTraitUseRows::append($rows, $use);
        }
        // Full collection assigns no callable aggregation owner below an anonymous class.
        if ($anonymousDepth === 0 && ($rows !== [] || $node instanceof Node\Stmt\Trait_)) {
            foreach ($node->getMethods() as $method) {
                $rows[] = self::methodHeader(strtolower($method->name->toString()), $method);
            }
        }

        return new self($namespace, $node->name?->toString() ?? '', $node->getStartLine(), $node->getStartFilePos(), $rows, $node->getType());
    }

    /** @return iterable<array<string, scalar>> */
    public function wireRows(string $key): iterable
    {
        if ($this->compositionKind !== null) {
            yield [
                'tag' => 'composition',
                'key' => $key,
                'kind' => $this->compositionKind,
                'rowCount' => \count($this->rows),
            ];
        }
        yield from $this->rows;
    }

    public static function fromNode(Node\Stmt\ClassLike $node, string $namespace): self
    {
        $rows = [[
            'tag' => 'declaration',
            'kind' => $node->getType(),
            'backed' => self::isBackedEnum($node),
        ]];
        foreach ($node->stmts as $statement) {
            if ($statement instanceof Node\Stmt\ClassMethod) {
                self::method($rows, strtolower($statement->name->toString()), $statement);
                self::promoted($rows, $statement);
            } elseif ($statement instanceof Node\Stmt\Property) {
                foreach ($statement->props as $property) {
                    self::property($rows, $property->name->toString(), $statement->type, $statement->hooks);
                }
            } elseif ($statement instanceof Node\Stmt\TraitUse) {
                RfcTraitUseRows::append($rows, $statement);
            }
        }

        return new self($namespace, $node->name?->toString() ?? '', $node->getStartLine(), $node->getStartFilePos(), $rows);
    }

    private static function isBackedEnum(Node\Stmt\ClassLike $node): bool
    {
        return $node instanceof Node\Stmt\Enum_ && $node->scalarType !== null;
    }

    /** @param list<array<string, scalar>> $rows */
    private static function promoted(array &$rows, Node\Stmt\ClassMethod $statement): void
    {
        foreach ($statement->params as $parameter) {
            if ($parameter->flags !== 0 && $parameter->var instanceof Node\Expr\Variable && \is_string($parameter->var->name)) {
                self::property($rows, $parameter->var->name, $parameter->type, $parameter->hooks);
            }
        }
    }

    /** @param list<array<string, scalar>> $rows */
    private static function method(array &$rows, string $member, Node\Stmt\ClassMethod|Node\PropertyHook $method): void
    {
        $rows[] = self::methodHeader($member, $method);
        $body = self::body($method);
        $scanner = new RfcBodyResponses();
        $variables = [];
        RfcReceiverTypes::parameters($method->params, $variables);
        foreach ($scanner->collect($body, $variables) as $response) {
            $rows[] = ['tag' => 'response', 'caller' => $member, ...$response];
        }
    }

    /** @return array<string, scalar> */
    private static function methodHeader(string $member, Node\Stmt\ClassMethod|Node\PropertyHook $method): array
    {
        return ['tag' => 'method', 'member' => $member, 'hook' => $method instanceof Node\PropertyHook, 'visibility' => self::visibility($method), 'abstract' => $method instanceof Node\Stmt\ClassMethod ? $method->isAbstract() : $method->body === null];
    }

    private static function visibility(Node\Stmt\ClassMethod|Node\PropertyHook $method): string
    {
        if (!$method instanceof Node\Stmt\ClassMethod) {
            return 'public';
        }

        return $method->isPrivate() ? 'private' : ($method->isProtected() ? 'protected' : 'public');
    }

    /** @return array<Node> */
    private static function body(Node\Stmt\ClassMethod|Node\PropertyHook $method): array
    {
        if ($method instanceof Node\Stmt\ClassMethod) {
            return $method->stmts ?? [];
        }

        return $method->body instanceof Node\Expr ? [$method->body] : ($method->body ?? []);
    }

    /** @param list<array<string, scalar>> $rows
     * @param array<Node\PropertyHook> $hooks
     */
    private static function property(array &$rows, string $name, ?Node $type, array $hooks): void
    {
        $resolved = RfcReceiverTypes::typeName($type);
        $row = ['tag' => 'property', 'name' => $name];
        if ($resolved !== null) {
            $row['type'] = $resolved;
        }
        $rows[] = $row;
        foreach ($hooks as $hook) {
            self::method($rows, $name . '::' . strtolower($hook->name->toString()), $hook);
        }
    }
}
