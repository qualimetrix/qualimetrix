<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration\Observation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Infrastructure\Composer\Observation\InstallBudget;

/** The same declaration parser serves live and independently placed questions. */
interface ObservedDeclarationReaderInterface extends ExternalSupertypeSourceInterface
{
    public function additional(string $fqcn, string $path, string $bytes, InstallBudget $budget): DeclarationRead;
}
