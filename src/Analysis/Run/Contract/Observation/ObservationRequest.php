<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Observation;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;

/** Expected graph adapter and limits for one non-Git invocation. */
final readonly class ObservationRequest
{
    public function __construct(
        public DeclarationAttemptsInterface $attempts,
        public ExternalClassSpellingInterface $spelling,
        public int $maxEntries,
        public int $maxBytes,
    ) {
        if (min($maxEntries, $maxBytes) < 1) {
            throw new InvalidArgumentException('Observation limits must be positive.');
        }
    }
}
