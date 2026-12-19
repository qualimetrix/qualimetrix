<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Rule;

use Qualimetrix\Core\Symbol\SymbolLevel;

/** A producer option can mute every channel at one level. */
interface LevelGatedOptionsInterface extends RuleOptionsInterface
{
    /**
     * The producer-level option key and its resolved value, or null for an ungated level.
     *
     * @return array{key: string, enabled: bool}|null
     */
    public function levelSwitch(SymbolLevel $level): ?array;
}
