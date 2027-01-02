<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Owners;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ViewName;
use UnexpectedValueException;

/** Bind the ordered views advertised in the summary to contiguous owner blocks. */
final class ViewDirectory
{
    private int $first;
    private readonly int $minimum;
    /** @var array{int,int}|null */
    private ?array $selected = null;

    /** @param list<string> $views */
    public function __construct(
        private readonly array $views,
        private readonly int $names,
        private readonly string $requested,
        private readonly int $maxEntries,
    ) {
        $this->first = 2 + \count($views) + $names;
        $this->minimum = 1 + (int) ceil($names / OwnerIndex::CHUNK);
    }

    /**
     * @param list<mixed> $row
     * @param array<array-key,string> $views
     */
    public static function summaryName(array $row, array $views, ?string $previousFailure): string
    {
        if ($previousFailure !== null || \count($row) !== 2 || $row[0] !== 'view'
            || !\is_string($row[1]) || !ViewName::valid($row[1]) || isset($views[$row[1]])) {
            throw new UnexpectedValueException('Invalid snapshot view.');
        }

        return $row[1];
    }

    /** @param list<mixed> $row */
    public function accept(array $row, int $position): void
    {
        if ($position === 0) {
            if ($row !== ['owners', \count($this->views), $this->names]) {
                throw new UnexpectedValueException('Invalid owner index header.');
            }

            return;
        }
        $count = $this->blockSize($row, $this->views[$position - 1] ?? '');
        if ($row[1] === $this->requested) {
            $this->selected = [$this->first, $count];
        }
        $this->first += $count;
    }

    /** @param list<mixed> $row */
    private function blockSize(array $row, string $view): int
    {
        $count = $row[3] ?? null;
        if (!\is_int($count) || $count < $this->minimum || $count > $this->maxEntries || $count > \PHP_INT_MAX - $this->first
            || $row !== ['directory', $view, $this->first, $count]) {
            throw new UnexpectedValueException('Invalid owner directory.');
        }

        return $count;
    }

    /** @return array{int,int} */
    public function selected(): array
    {
        return $this->selected ?? throw new UnexpectedValueException('Missing owner block.');
    }
}
