<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Duplication\Matching;

use Qualimetrix\Core\Path\RelativePath;

/**
 * Represents a single location of a duplicated code block.
 */
final readonly class DuplicateLocation
{
    /**
     * @param bool $covered whether a copy of a longer block in the same file holds this copy whole
     * @param array{first: list<self>, more: bool} $partialCopies places outside the block that hold part of
     *                                                            this copy: those that fit in the
     *                                                            {@see DuplicateBlock::NAMED_PLACE_LIMIT} beside
     *                                                            the block's other copies, and whether there
     *                                                            are more
     */
    public function __construct(
        public RelativePath $file,
        public int $startLine,
        public int $endLine,
        public int $codeLines,
        public ?string $hint,
        public bool $covered = false,
        public array $partialCopies = ['first' => [], 'more' => false],
    ) {}

    /** @param array{first: list<self>, more: bool} $partialCopies */
    public function withPartialCopies(array $partialCopies): self
    {
        return new self($this->file, $this->startLine, $this->endLine, $this->codeLines, $this->hint, $this->covered, $partialCopies);
    }

    public function lineCount(): int
    {
        return $this->endLine - $this->startLine + 1;
    }

    /**
     * Wire-surface string of the file path (ADR 0015 bridge for comparator/array-key sites).
     */
    public function pathString(): string
    {
        return $this->file->value();
    }

    public function toString(): string
    {
        return \sprintf('%s:%d-%d', $this->file->value(), $this->startLine, $this->endLine);
    }
}
