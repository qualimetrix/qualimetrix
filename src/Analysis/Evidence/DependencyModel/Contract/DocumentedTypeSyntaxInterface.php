<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract;

use PhpParser\Comment\Doc;
use PhpParser\Node\Stmt;

/** One participant owns the lexical state for its current file. */
interface DocumentedTypeSyntaxInterface
{
    public function reset(): void;

    public function observe(Stmt $statement): void;

    public function resolve(string $name): ?string;

    /**
     * Return bindings and ordered raw names with physical tag lines.
     * Malformed blocks publish no names; null means recovery lost a binder.
     *
     * @param list<string> $admittedTags
     * @param list<string> $binderTags
     *
     * @return array{array<string, true>|null, list<array{string, int}>}
     */
    public function parse(Doc $comment, array $admittedTags, array $binderTags): array;
}
