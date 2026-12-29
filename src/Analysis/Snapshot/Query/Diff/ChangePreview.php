<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Diff;

/**
 * Merge disjoint sets of changes arriving in encounter order. Trim at twice
 * the preview limit, even when every assignment has changed.
 *
 * @phpstan-import-type Changes from RowDiff
 */
final class ChangePreview
{
    /** @var Changes */
    private array $changes = RowDiff::EMPTY;

    public function __construct(private readonly RowDiff $diff) {}

    /** @param Changes $changes */
    public function merge(array $changes): void
    {
        foreach (['added', 'removed'] as $side) {
            $this->changes['omitted'][$side] += $changes['omitted'][$side];
            foreach ($changes[$side] as $row) {
                $this->diff->appending(\count($this->changes[$side]));
                $this->changes[$side][] = $row;
            }
            if (\count($this->changes[$side]) >= 2 * $this->diff->limit) {
                $this->trim($side);
            }
        }
    }

    /** @param 'added'|'removed' $side */
    private function trim(string $side): void
    {
        $rows = &$this->changes[$side];
        $this->diff->sort($rows, RowDiff::compare(...));
        if (\count($rows) > $this->diff->limit) {
            $this->changes['omitted'][$side] += \count($rows) - $this->diff->limit;
            $this->diff->check(32 * $this->diff->limit);
            $rows = \array_slice($rows, 0, $this->diff->limit);
        }
    }

    /** @return Changes */
    public function result(): array
    {
        $this->trim('added');
        $this->trim('removed');

        return $this->changes;
    }
}
