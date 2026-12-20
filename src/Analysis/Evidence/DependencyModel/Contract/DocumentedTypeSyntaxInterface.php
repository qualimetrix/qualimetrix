<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract;

use PhpParser\Node;
use PhpParser\Node\Stmt;

/** One participant owns the lexical state for its current file. */
interface DocumentedTypeSyntaxInterface
{
    public function reset(): void;

    public function observe(Stmt $statement): void;

    public function resolve(string $name): ?string;

    public function hasClassImport(string $name): bool;

    /**
     * Yield each positioned block once per file, in attachment order.
     * Malformed blocks publish no names; null means recovery lost a binder.
     *
     * @param list<string> $admittedTags
     * @param list<string> $binderTags
     *
     * @return iterable<array{array<string, true>|null, list<array{string, int}>}>
     */
    public function parseAttached(Node $node, array $admittedTags, array $binderTags): iterable;
}
