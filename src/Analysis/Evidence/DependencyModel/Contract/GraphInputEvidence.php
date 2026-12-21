<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract;

/** Resolved occurrences before spelling rewrites and projection filters. */
final readonly class GraphInputEvidence
{
    /**
     * @param list<Dependency> $dependencies
     * @param list<ClassLikeDeclaration> $declarations
     * @param array<string, string> $canonicalByFold Derived cross-check only; replay must recompute it.
     * @param list<array{string, ?string}> $lookups Ordered spelling requests and responses, including misses.
     */
    public function __construct(
        public array $dependencies,
        public array $declarations,
        public array $canonicalByFold,
        public array $lookups,
    ) {}
}
