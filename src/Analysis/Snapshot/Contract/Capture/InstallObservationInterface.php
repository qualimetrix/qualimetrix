<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

interface InstallObservationInterface
{
    /** After invocation reset and before configuration reads any manifest. */
    public function open(InstallLimits $limits): ?InstallSessionInterface;
}
