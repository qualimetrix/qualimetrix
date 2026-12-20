<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Movement;

use InvalidArgumentException;

/** Availability of the selected assertions, independent of file coverage. */
final readonly class MovementStatus
{
    /** @var list<string> */
    public array $samples;

    /**
     * @param 'complete'|'partial'|'unavailable' $status
     * @param array<string, int> $reasons
     * @param list<string> $samples
     */
    public function __construct(
        public string $status,
        public array $reasons = [],
        array $samples = [],
    ) {
        if (!\in_array($status, ['complete', 'partial', 'unavailable'], true)
            || ($status === 'complete') !== ($reasons === [])
            || array_any($reasons, static fn(int $count): bool => $count < 1)) {
            throw new InvalidArgumentException('Inconsistent movement comparison status.');
        }
        $this->samples = \array_slice($samples, 0, 5);
    }

    public static function unavailable(string $reason): self
    {
        return new self('unavailable', [$reason => 1]);
    }

    public function isComplete(): bool
    {
        return $this->status === 'complete';
    }
}
