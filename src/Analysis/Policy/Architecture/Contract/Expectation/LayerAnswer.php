<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

/** What one view answers about one class. */
final readonly class LayerAnswer
{
    /**
     * @param string|null $layer the layer `check` assigns; null is "no layer"
     * @param list<string|null> $possible the layers that could own the class once the facts below are known
     * @param list<string> $unstated classes of the project whose missing facts the answer hangs on
     * @param list<string> $unread the same for classes of packages whose declaration was not read
     */
    public function __construct(
        public ?string $layer,
        public array $possible = [],
        public array $unstated = [],
        public array $unread = [],
        public bool $checksSignaturesOnly = false,
    ) {}

    public function isOpen(): bool
    {
        return $this->unstated !== [] || $this->unread !== [];
    }

    public function describe(): string
    {
        return implode(' or ', array_map(
            static fn(?string $layer): string => $layer ?? 'no layer',
            array_values(array_unique($this->isOpen() ? $this->possible : [$this->layer], \SORT_REGULAR)),
        ));
    }
}
