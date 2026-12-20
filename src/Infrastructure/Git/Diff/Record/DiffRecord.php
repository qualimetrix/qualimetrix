<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Diff\Record;

final readonly class DiffRecord
{
    /**
     * @param list<array{int, int}>|null $addedLines Inclusive right-side intervals, null when unavailable.
     */
    public function __construct(
        public string $status,
        public ?int $score,
        public ?DiffSide $left,
        public ?DiffSide $right,
        public ?array $addedLines = null,
    ) {}

    public function unchangedMode(): ?string
    {
        $mode = $this->left?->mode;

        return $mode === $this->right?->mode ? $mode : null;
    }
}
