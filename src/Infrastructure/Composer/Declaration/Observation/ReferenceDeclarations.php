<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration\Observation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use WeakReference;

/** A completed binding may outlive its install and must never reach the next attempt. */
final readonly class ReferenceDeclarations implements ExternalSupertypeSourceInterface
{
    /** @param WeakReference<DeclarationJournal> $interval */
    public function __construct(private WeakReference $interval)
    {
        $this->journal()->requireAvailable();
    }

    public function isConfigured(): bool
    {
        return $this->journal()->referenceConfigured();
    }

    public function supertypesOf(string $fqcn): ExternalSupertypes
    {
        return $this->journal()->referenceRead($fqcn)->answer;
    }

    private function journal(): DeclarationJournal
    {
        return $this->interval->get() ?? throw new DeclarationObservationUnavailable();
    }
}
