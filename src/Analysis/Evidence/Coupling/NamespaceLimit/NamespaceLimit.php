<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Configuration\Contract\Document\ConfiguredValueWriters;
use Qualimetrix\Analysis\Evidence\Coupling\Configuration\ThresholdSources;
use Qualimetrix\Core\Pattern\NamespacePattern;

final readonly class NamespaceLimit
{
    public function __construct(
        public NamespacePattern $pattern,
        public int $warning,
        public int $error,
        public ConfiguredValueWriters $writers,
        public ThresholdSources $sources = new ThresholdSources('unknown', 'unknown'),
    ) {}
}
