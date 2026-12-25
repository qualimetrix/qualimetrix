<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

/** Tells the project's own class names from the names installed packages own. */
interface ClassOriginInterface
{
    /**
     * A real file inside the analysed paths makes the class one of the project.
     * Any other class of an installed package belongs to the package, linked or
     * unreadable ones included; without a file the longest PSR-4 prefix decides,
     * and the project wins a tie. No file is opened.
     */
    public function belongsToProject(string $fqcn): bool;

    /** Neither this nor {@see self::belongsToProject()} holds for a name nobody claims. */
    public function belongsToPackage(string $fqcn): bool;

    /** False when no installed package could be consulted. */
    public function knowsPackages(): bool;
}
