<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

/** One way a hypothetical project was judged differently from what its case expects. */
final readonly class Mismatch
{
    /**
     * @param string|null $view null when every view contributes to the mismatch
     * @param array<string, string> $layers class => layer in that view
     * @param list<string> $objections what the rules said, in their own words
     */
    public function __construct(
        public ?string $view,
        public string $expected,
        public string $actual,
        public array $layers = [],
        public ?string $note = null,
        public array $objections = [],
    ) {}
}
