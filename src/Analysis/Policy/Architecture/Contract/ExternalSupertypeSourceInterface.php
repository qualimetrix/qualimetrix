<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract;

/**
 * Reads class-like declaration facts from the analysed project's Composer install.
 *
 * Implementations parse source files as data and never load them.
 *
 * @qmx-threshold coupling.cbo 21 -- Live and offline assignment verification must ask the same external ancestry questions.
 */
interface ExternalSupertypeSourceInterface
{
    public function isConfigured(): bool;

    public function supertypesOf(string $fqcn): ExternalSupertypes;
}
