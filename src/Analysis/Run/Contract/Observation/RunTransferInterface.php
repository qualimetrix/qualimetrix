<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Observation;

interface RunTransferInterface
{
    /** Borrow once, synchronously, until close. */
    public function take(): ?RunEvidence;

    /** Release even if no evidence was available or requested. */
    public function close(): void;
}
