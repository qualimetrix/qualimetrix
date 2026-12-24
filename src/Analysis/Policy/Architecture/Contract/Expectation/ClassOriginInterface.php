<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

/** Tells the project's own class names from the names installed packages own. */
interface ClassOriginInterface
{
    /**
     * The longest matching PSR-4 prefix decides, and the project wins a tie. A
     * name no prefix covers belongs to whoever its autoloaded file lies with.
     * No file is opened, and a class nobody wrote yet still has an owner.
     */
    public function belongsToProject(string $fqcn): bool;

    /** Neither this nor {@see self::belongsToProject()} holds for a name nobody claims. */
    public function belongsToPackage(string $fqcn): bool;

    /** False when no installed package could be consulted. */
    public function knowsPackages(): bool;
}
