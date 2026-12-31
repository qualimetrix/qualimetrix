<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Configuration;

use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;

/** Explicit opt-in. Preserve authored activation independently of rule selection. */
interface PolicyOptionsInterface
{
    /** @return list<PolicyObligation> */
    public function policyObligations(): array;
}
