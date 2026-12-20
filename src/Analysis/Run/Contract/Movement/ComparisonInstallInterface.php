<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Movement;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;

/** One current install shared by the two movement graphs and their layer assignments. */
interface ComparisonInstallInterface
{
    public function begin(): void;

    /** @param list<RelativePath> $paths Published sources and both sides of changed project PHP paths. */
    public function mask(AbsolutePath $projectRoot, array $paths): void;

    /** Judge a non-empty comparison only after both sides have finished all assignments. */
    public function comparable(): bool;

    public function end(): void;
}
