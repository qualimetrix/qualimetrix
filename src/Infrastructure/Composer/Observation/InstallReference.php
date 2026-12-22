<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\ExternalAnswerUnavailable;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\ReferenceDeclarations;

final readonly class InstallReference implements ExternalSupertypeSourceInterface
{
    public function __construct(private ReferenceDeclarations $source) {}

    public function isConfigured(): bool
    {
        try {
            return $this->source->isConfigured();
        } catch (DeclarationObservationUnavailable) {
            throw new ExternalAnswerUnavailable();
        }
    }

    public function supertypesOf(string $fqcn): ExternalSupertypes
    {
        try {
            return $this->source->supertypesOf($fqcn);
        } catch (DeclarationObservationUnavailable) {
            throw new ExternalAnswerUnavailable();
        }
    }
}
