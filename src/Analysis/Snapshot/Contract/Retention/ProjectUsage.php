<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Retention;

use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Record;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Reservation;
use Qualimetrix\Analysis\Snapshot\Retention\Charge;

final readonly class ProjectUsage
{
    /** @var list<Record> */
    public array $records;

    /** @var list<Reservation> */
    public array $reservations;

    /**
     * @param list<Record> $records
     * @param list<Reservation> $reservations
     */
    public function __construct(
        public string $key,
        array $records = [],
        array $reservations = [],
        public bool $reclaimable = true,
    ) {
        if ($key === '') {
            throw new InvalidArgumentException('Snapshot inventory requires a project key.');
        }
        $this->records = self::charges($records, Record::class);
        $this->reservations = self::charges($reservations, Reservation::class);
    }

    /**
     * Copy by value because readonly arrays can still contain caller references.
     *
     * @template T of Charge
     *
     * @param array<mixed> $values
     * @param class-string<T> $type
     *
     * @return list<T>
     */
    private static function charges(array $values, string $type): array
    {
        if (!array_is_list($values)) {
            throw new InvalidArgumentException('Expected a list of snapshot charges.');
        }
        $charges = [];
        foreach ($values as $value) {
            if (!$value instanceof $type) {
                throw new InvalidArgumentException('Invalid snapshot charge.');
            }
            $charges[] = $value;
        }

        return $charges;
    }
}
