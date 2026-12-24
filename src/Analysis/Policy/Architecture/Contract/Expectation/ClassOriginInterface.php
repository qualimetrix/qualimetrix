<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

/** Tells the project's own class names from the names installed packages own. */
interface ClassOriginInterface
{
    /**
     * Decided by name alone: the longest matching PSR-4 prefix wins, and the
     * project wins a tie. No class file is looked for.
     */
    public function belongsToProject(string $fqcn): bool;

    /** False when no installed package could be consulted. */
    public function knowsPackages(): bool;
}
