<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Symbol;

/**
 * @qmx-threshold coupling.cbo 24 -- Graph and installation records preserve the same declaration kind used by analysis.
 */
enum ClassType: string
{
    case Class_ = 'class';
    case Interface_ = 'interface';
    case Trait_ = 'trait';
    case Enum_ = 'enum';

    public function isInterface(): bool
    {
        return $this === self::Interface_;
    }
}
