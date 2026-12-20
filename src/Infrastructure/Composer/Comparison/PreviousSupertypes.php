<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Comparison;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;

/** The factory supplies a fresh reader bound to the same comparison as head. */
final readonly class PreviousSupertypes implements ExternalSupertypeSourceInterface
{
    /** @param Closure(): DeclaredSupertypeReader $factory */
    public function __construct(
        private ComparedInstall $comparison,
        private Closure $factory,
    ) {}

    public function isConfigured(): bool
    {
        return $this->comparison->previousReader($this->factory)->isConfigured();
    }

    public function supertypesOf(string $fqcn): ExternalSupertypes
    {
        return $this->comparison->previousReader($this->factory)->supertypesOf($fqcn);
    }
}
