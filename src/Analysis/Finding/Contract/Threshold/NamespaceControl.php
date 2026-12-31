<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Threshold;

/** No name asks for the already selected options used by a comparison. */
interface NamespaceControl
{
    public function decisionBand(?string $namespace = null): DecisionBand;
}
