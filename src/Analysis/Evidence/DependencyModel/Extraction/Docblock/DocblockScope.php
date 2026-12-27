<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Docblock;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DocumentedTypeSyntaxInterface;

/** Attached blocks share a binding scope for the lifetime of their node. */
final class DocblockScope
{
    private bool $owned = false;

    /** @var array<string, true>|null Null means an unknown binder could shadow any unqualified name. */
    private ?array $bindings = [];

    /** @var array<int, array{bool, array<string, true>|null}> */
    private array $frames = [];

    public function __construct(private readonly DocumentedTypeSyntaxInterface $syntax) {}

    public function reset(): void
    {
        $this->syntax->reset();
        $this->owned = false;
        $this->bindings = [];
        $this->frames = [];
    }

    /** @return list<array{string, int}> Resolved targets and source lines in occurrence order. */
    public function enter(Node $node): array
    {
        if ($node instanceof Stmt) {
            $this->syntax->observe($node);
            $this->enterOwner($node);
        }

        if (!$this->owned || $node instanceof Stmt\Nop || $node->getComments() === []) {
            return [];
        }

        return $this->resolve($node);
    }

    private function enterOwner(Stmt $node): void
    {
        if ($node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_) {
            $this->frames[spl_object_id($node)] = [$this->owned, $this->bindings];
            $this->owned = $node instanceof Stmt\ClassLike && $node->name !== null;
            $this->bindings = [];
        }
    }

    public function leave(Node $node): void
    {
        $id = spl_object_id($node);
        if (isset($this->frames[$id])) {
            [$this->owned, $this->bindings] = $this->frames[$id];
            unset($this->frames[$id]);
        }
    }

    /** @return list<array{string, int}> */
    private function resolve(Node $node): array
    {
        // All attached blocks share one scope, including a binder after its use.
        $references = [];
        foreach (DocumentedTypes::parse($this->syntax, $node) as [$bindings, $names]) {
            $this->bind($node, $bindings);
            array_push($references, ...$names);
        }

        $sites = [];
        foreach ($references as [$name, $line]) {
            $target = DocumentedClassName::resolve($name, $this->syntax, $this->bindings);
            if ($target !== null) {
                $sites[] = [$target, $line];
            }
        }

        return $sites;
    }

    /** @param array<string, true>|null $bindings */
    private function bind(Node $node, ?array $bindings): void
    {
        if ($bindings === [] || $this->bindings === null) {
            return;
        }
        $this->frames[spl_object_id($node)] ??= [$this->owned, $this->bindings];
        if ($bindings === null) {
            $this->bindings = null;
            return;
        }
        foreach ($bindings as $name => $bound) {
            $this->bindings[$name] = $bound;
        }
    }

}
