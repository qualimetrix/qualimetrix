<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\ExcludeBinding;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;

/** Selector findings and the population measured under this exact publication. */
final readonly class ExcludeAuditResult
{
    /** @param list<Finding> $findings */
    public function __construct(
        public array $findings,
        public JudgedPopulation $population,
        public ChannelPublication $publication,
    ) {}
}
