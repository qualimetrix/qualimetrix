<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Movement;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Core\Path\RelativePath;

interface MovementPreparationInterface
{
    /** @param array<string, RelativePath|false|null> $changed Admitted right path to rename source, boundary import or ordinary change. */
    public function compare(
        DependencyGraphInterface $base,
        DependencyGraphInterface $head,
        array $changed,
        MovementSelection $selection,
    ): MovementStatus;

    public function emptyComparison(): MovementStatus;

    public function unavailableComparison(MovementStatus $failure): MovementStatus;

    public function clearComparison(): void;
}
