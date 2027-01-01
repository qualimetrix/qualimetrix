<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use LogicException;

use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names\NameSpellingIndex;

/** Point-in-time answers for one binding, independent of subsequent lookups. */
final readonly class ContextCoverage
{
    /** @param array<string, ClassContext> $contexts */
    public function __construct(
        private ?NameSpellingIndex $spellings,
        private array $contexts,
    ) {}

    public function isComplete(): bool
    {
        if ($this->spellings === null || \count($this->contexts) !== \count($this->spellings->observedNames())) {
            return false;
        }
        foreach ($this->spellings->observedKeys() as $key) {
            if (!($this->contexts[$key]->graphBacked ?? false)) {
                return false;
            }
        }

        return true;
    }

    public function requireComplete(): void
    {
        if ($this->isComplete()) {
            return;
        }
        if ($this->spellings?->isBudgeted() === true) {
            throw new AssignmentLimit();
        }
        throw new LogicException('Assignment contexts do not cover exactly the observed names.');
    }

    public function covers(self $accepted): bool
    {
        if (!$this->isComplete() || $this->spellings?->observedNames() !== $accepted->spellings?->observedNames()) {
            return false;
        }
        foreach ($accepted->contexts as $key => $context) {
            // Strict field equality also checks list ordering and scalar types.
            if (!isset($this->contexts[$key]) || (array) $this->contexts[$key] !== (array) $context) {
                return false;
            }
        }

        return true;
    }
}
