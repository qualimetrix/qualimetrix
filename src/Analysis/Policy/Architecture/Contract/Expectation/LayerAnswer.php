<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

/** What one view answers about one class. */
final readonly class LayerAnswer
{
    /**
     * @param non-empty-list<string|null> $possible the layers that could own the class; null is "no layer"
     * @param list<string> $unstated classes whose unstated facts keep the answer open
     * @param list<string> $unread types whose declaration could not be read
     */
    public function __construct(
        public ?string $layer,
        public array $possible,
        public array $unstated = [],
        public array $unread = [],
    ) {}

    /** Attributes of a package class stay unknown to every run, so they alone do not open an answer. */
    public function isOpen(): bool
    {
        return \count($this->possible) > 1 && ($this->unstated !== [] || $this->unread !== []);
    }

    public function ignoresUnknownAttributes(): bool
    {
        return \count($this->possible) > 1 && !$this->isOpen();
    }

    public function describe(): string
    {
        return implode(' or ', array_map(
            static fn(?string $layer): string => $layer ?? 'no layer',
            $this->isOpen() ? $this->possible : [$this->layer],
        ));
    }
}
