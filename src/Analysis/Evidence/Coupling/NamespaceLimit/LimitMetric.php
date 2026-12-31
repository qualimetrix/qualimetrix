<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

/** A measurement and its independently selectable selector audit. */
enum LimitMetric: string
{
    case Cbo = 'coupling.cbo';
    case Efferent = 'coupling.ce';

    public const string CBO_AUDIT = 'coupling.unmatched-cbo-limit';
    public const string CE_AUDIT = 'coupling.unmatched-ce-limit';

    public function audit(): string
    {
        return match ($this) {
            self::Cbo => self::CBO_AUDIT,
            self::Efferent => self::CE_AUDIT,
        };
    }
}
