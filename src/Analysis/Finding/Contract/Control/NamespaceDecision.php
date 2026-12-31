<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Control;

use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;

final readonly class NamespaceDecision
{
    public string $metric;
    public int|float|null $value;
    /**
     * @param array{string, int|float|null} $measurement
     * @param array{state: 'selected'|'disabled'|'filtered'|'outside', cause: ?string} $selection
     * @param array{gate: string, reason: string, dataGap: bool}|null $failure
     * @param 'below'|'warning'|'error'|null $evaluation
     */
    public function __construct(
        public string $subject,
        public FindingChannel $channel,
        public array $selection,
        array $measurement,
        public DecisionBand $band,
        public ?array $failure,
        public ?string $evaluation,
    ) {
        [$this->metric, $this->value] = $measurement;
    }
}
