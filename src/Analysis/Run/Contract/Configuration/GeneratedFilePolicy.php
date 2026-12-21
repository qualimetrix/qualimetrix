<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Configuration;

enum GeneratedFilePolicy
{
    case Include;
    case Exclude;

    /** @qmx-ignore code-smell.boolean-argument -- The header classification is an observed input to the policy. */
    public function accepts(bool $generated): bool
    {
        return $this === self::Include || !$generated;
    }
}
