<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Docblock;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DocumentedTypeSyntaxInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyContext;

/** Attached blocks share a binding scope for the lifetime of their node. */
final class DocblockScope
{
    private bool $owned = false;

    /** @var array<string, true>|null Null means an unknown binder could shadow any unqualified name. */
    private ?array $bindings = [];

    /** @var array<int, array{bool, array<string, true>|null}> */
    private array $frames = [];

    /** @var array<int, true> */
    private array $seen = [];

    public function __construct(private readonly DocumentedTypeSyntaxInterface $syntax) {}

    public function reset(): void
    {
        $this->syntax->reset();
        $this->owned = false;
        $this->bindings = [];
        $this->frames = [];
        $this->seen = [];
    }

    public function enter(Node $node, ?DependencyContext $context): void
    {
        if ($node instanceof Stmt) {
            $this->syntax->observe($node);
            $this->enterOwner($node);
        }

        if ($this->owned && $context !== null && $node->getComments() !== []) {
            $this->record($node, $context);
        }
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

    private function record(Node $node, DependencyContext $context): void
    {
        // All attached blocks share one scope, including a binder after its use.
        $references = [];
        foreach ($node->getComments() as $comment) {
            if (!$comment instanceof Doc || !$this->claim($comment)) {
                continue;
            }

            [$bindings, $names] = DocumentedTypes::parse($this->syntax, $comment);
            $this->bind($node, $bindings);
            array_push($references, ...$names);
        }

        $this->emit($context, $references);
    }

    /** @param array<string, true>|null $bindings */
    private function bind(Node $node, ?array $bindings): void
    {
        if ($bindings === [] || $this->bindings === null) {
            return;
        }
        $this->frames[spl_object_id($node)] ??= [$this->owned, $this->bindings];
        $this->bindings = $bindings === null ? null : $bindings + $this->bindings;
    }

    /** @param list<array{string, int}> $references */
    private function emit(DependencyContext $context, array $references): void
    {
        foreach ($references as [$name, $line]) {
            $target = DocumentedClassName::resolve($name, $this->syntax, $this->bindings);
            if ($target !== null) {
                $context->addDependency($target, DependencyType::Docblock, $line);
            }
        }
    }

    private function claim(Doc $comment): bool
    {
        $offset = $comment->getStartFilePos();
        if ($offset < 0 || $comment->getStartLine() < 1 || isset($this->seen[$offset])) {
            return false;
        }
        $this->seen[$offset] = true;

        return true;
    }
}
