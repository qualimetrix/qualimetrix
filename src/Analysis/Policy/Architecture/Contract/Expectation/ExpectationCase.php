<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

/** One question about one hypothetical project, with the answers its author expects. */
final readonly class ExpectationCase
{
    /**
     * @param array<string, string> $bindings the values substituted for the placeholders of the entry
     * @param non-empty-list<string> $classes one class, or the classes of a pair or route in order
     * @param string|null $kind the dependency kind of every asked link; null when the entry asks about a class
     * @param array<string, string> $expected view => answer; views left out must not object
     * @param list<int> $asked the links of the project this case asks about, numbered from 1
     */
    public function __construct(
        public int $entry,
        public array $bindings,
        public array $classes,
        public ?string $kind,
        public array $expected,
        public array $asked,
        public HypotheticalProject $project,
    ) {}
}
