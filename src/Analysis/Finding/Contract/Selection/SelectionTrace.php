<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Selection;

use Qualimetrix\Analysis\Finding\Contract\Finding;

/** Selection removals are accounted separately from per-rule exclusions. */
final readonly class SelectionTrace
{
    /**
     * @param list<array{finding: Finding, suppressor: string}> $removed
     * @param array<string, \Qualimetrix\Analysis\Finding\Contract\Threshold\NamespaceDecision> $decisions
     * @param list<SelectionRecord> $notRun
     */
    public function __construct(public array $removed = [], public array $notRun = [], public array $decisions = []) {}

    public function merge(self $other): self
    {
        // A combined population has no single execution's comparison or selected band.
        return new self([...$this->removed, ...$other->removed], [...$this->notRun, ...$other->notRun]);
    }
}
