<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Configuration\Contract\Document\ConfiguredValueWriters;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdPair;
use Qualimetrix\Core\Pattern\NamespacePattern;

final readonly class NamespaceLimit
{
    public function __construct(
        public NamespacePattern $pattern,
        public ThresholdPair $band,
        public ConfiguredValueWriters $writers,
    ) {}
}
