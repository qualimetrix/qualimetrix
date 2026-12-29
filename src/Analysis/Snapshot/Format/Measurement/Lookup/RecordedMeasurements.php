<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Run\Contract\Observation\Measurement\MeasurementRecords;
use UnexpectedValueException;

/** Retain published keys and bounded details from the validated metadata streams. */
final class RecordedMeasurements
{
    private readonly Preview $reasons;
    private string $scope;
    private FormulaGroup $group;
    /** @var array<string,FormulaGroup> */
    private array $groups = [];
    /** @var array<int,array{string,string,string,bool}> */
    private array $definitions = [];
    /** @var array<string,int> */
    private array $ids = [];

    /** @param Closure(int):void $checkpoint */
    public function __construct(private readonly int $limit, private readonly Closure $checkpoint)
    {
        $this->reasons = new Preview($limit, $checkpoint);
    }

    /** @param list<mixed> $row */
    public function summary(array $row): void
    {
        if ($row[0] === 'scope') {
            $this->scope = $row[1];
        } elseif ($row[0] === 'reason') {
            $this->reasons->add($row[1]);
        } elseif ($row[0] === 'absence') {
            ($this->checkpoint)(2048 + \strlen($row[2]) + 160 * \count($this->groups));
            $this->group = new FormulaGroup($row[3], $row[4], $this->limit, $this->checkpoint);
            $this->groups[$row[1] . ':' . $row[2]] = $this->group;
        } else {
            $this->group->detail($row[0], $row[1]);
        }
    }

    /** @return array<string,mixed> */
    public function describe(string $mode, ?string $reason, int $excluded, int $generated): array
    {
        return [
            'status' => $mode === 'full' ? 'available' : 'unavailable',
            'mode' => $mode, 'reason' => $reason, 'scope' => $this->scope,
            'reasons' => $this->reasons->result(), 'recordedExclusions' => compact('excluded', 'generated'),
        ];
    }

    /** @param list<mixed> $metadata */
    public function define(int $id, string $level, string $key, array $metadata): void
    {
        ($this->checkpoint)(1024 + \strlen($key) + 256 * $id);
        $name = $level . ':' . $key;
        if (isset($this->ids[$name])) {
            throw new UnexpectedValueException('Duplicate metric definition.');
        }
        $this->ids[$name] = $id;
        $this->definitions[$id] = [$level, $key, $metadata[0], $metadata[1] === 'configured'];
    }

    /** @return array{int,string,?int} */
    public function select(string $key, string $level): array
    {
        $id = $this->ids[self::level($level) . ':' . $key] ?? throw new InvalidArgumentException('Unknown metric at this level.');
        $paired = match ($key) {
            MeasurementRecords::DEPTH => MeasurementRecords::UNRESOLVED,
            MeasurementRecords::UNRESOLVED => MeasurementRecords::DEPTH,
            default => null,
        };

        return [$id, $this->definitions[$id][2], $paired === null ? null : ($this->ids['class:' . $paired] ?? null)];
    }

    private static function level(string $kind): string
    {
        return match ($kind) {
            'method', 'function' => 'callable',
            'logical' => 'class',
            default => $kind,
        };
    }

    /**
     * @param array<int,array{int|float,int}> $values
     *
     * @return array<string,mixed>
     */
    public function metrics(string $subject, string $kind, int $population, array $values): array
    {
        $metrics = new Preview($this->limit, $this->checkpoint);
        foreach ($this->definitions as $id => [$level, $key, $storage, $configured]) {
            if ($level !== self::level($kind) || ($kind === 'logical' && $storage !== 'logical')) {
                continue;
            }
            ($this->checkpoint)(2048 + \strlen($key));
            $row = compact('key', 'storage') + MetricNumber::describe($values[$id] ?? null);
            if ($configured) {
                $group = $this->groups[$level . ':' . $key] ?? new FormulaGroup(0, 0, $this->limit, $this->checkpoint);
                $group->check($subject, $population, isset($values[$id]));
                if (!isset($values[$id])) {
                    $row['absenceGroup'] = $group->result();
                }
            }
            $metrics->add($row);
        }

        return $metrics->result();
    }
}
