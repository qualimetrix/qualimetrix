<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention\Admission;

use InvalidArgumentException;

final readonly class ProjectUsage
{
    /**
     * @param list<Record> $records
     * @param list<Reservation> $reservations
     */
    public function __construct(
        public string $key,
        public array $records = [],
        public array $reservations = [],
        public bool $reclaimable = true,
    ) {
        if ($key === '') {
            throw new InvalidArgumentException('Snapshot inventory requires a project key.');
        }
        self::validate($records, Record::class);
        self::validate($reservations, Reservation::class);
    }

    /**
     * @param array<mixed> $values
     * @param class-string $type
     */
    private static function validate(array $values, string $type): void
    {
        if (!array_is_list($values)) {
            throw new InvalidArgumentException('Expected a list of snapshot charges.');
        }
        foreach ($values as $value) {
            if (!$value instanceof $type) {
                throw new InvalidArgumentException('Invalid snapshot charge.');
            }
        }
    }
}
