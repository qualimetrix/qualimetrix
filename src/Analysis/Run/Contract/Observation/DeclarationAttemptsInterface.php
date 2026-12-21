<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Observation;

/** Correlates external declarations with the collection attempt Run accepts. */
interface DeclarationAttemptsInterface
{
    /** False declines observation before discovery. Ownership errors must propagate. */
    public function begin(): bool;

    /** Drop all rejected declaration evidence before collecting survivors. */
    public function retryAfterTraitFailure(): void;

    /** Release only this observation, without masking the original failure. */
    public function abort(): void;
}
