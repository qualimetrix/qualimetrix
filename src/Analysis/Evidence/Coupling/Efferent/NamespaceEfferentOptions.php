<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Efferent;

use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\Override\StandardOverrideValidatorTrait;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdAwareOptionsInterface;

/** Limits on the outside classes the declarations of one namespace depend on. Off until a limit or a switch is written. */
final readonly class NamespaceEfferentOptions implements LevelOptionsInterface, ThresholdAwareOptionsInterface
{
    use EfferentLimit;
    use StandardOverrideValidatorTrait;

    public const int WARNING = 40;
    public const int ERROR = 60;
}
