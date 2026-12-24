<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

/** What one view answers about one class. */
final readonly class LayerAnswer
{
    /**
     * @param non-empty-list<string|null> $possible the layers that could own the class; null is "no layer"
     * @param list<string> $undecided the layers in front of the owner that could not be answered
     * @param list<string> $unknown the classes above it, itself included, whose facts nobody states or declares
     * @param bool $hasUnknownAttributes whether a package declares the class and nobody states its attributes
     */
    public function __construct(
        public ?string $layer,
        public array $possible,
        public array $undecided = [],
        public array $unknown = [],
        public bool $hasUnknownAttributes = false,
    ) {}

    /** Closed only when proved: one possible owner, and no layer in front of it left without an answer. */
    public function isOpen(): bool
    {
        return \count($this->possible) > 1 || $this->undecided !== [];
    }

    /** @param list<string> $unknown */
    public function lacking(array $unknown, bool $hasUnknownAttributes): self
    {
        return new self($this->layer, $this->possible, $this->undecided, $unknown, $hasUnknownAttributes);
    }

    public function describe(): string
    {
        return implode(' or ', array_map(
            static fn(?string $layer): string => $layer ?? 'no layer',
            array_values(array_unique([...$this->undecided, ...$this->possible], \SORT_REGULAR)),
        ));
    }
}
