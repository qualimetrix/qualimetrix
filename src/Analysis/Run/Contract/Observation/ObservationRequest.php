<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Observation;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;

/** Expected graph adapter and limits for one non-Git invocation. */
final readonly class ObservationRequest
{
    /** @param (Closure(list<SourceOutcome>): void)|null $onOutcomes */
    public function __construct(
        public DeclarationAttemptsInterface $attempts,
        public ExternalClassSpellingInterface $spelling,
        public int $maxEntries,
        public int $maxBytes,
        public ?Closure $onOutcomes = null,
    ) {
        if (min($maxEntries, $maxBytes) < 1) {
            throw new InvalidArgumentException('Observation limits must be positive.');
        }
    }
}
