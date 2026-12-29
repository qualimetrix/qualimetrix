<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup;

use Closure;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementCatalog;
use UnexpectedValueException;

/** Match independent index traversals by ID before filtering shared callable definitions. */
final class RankPopulation
{
    /** @var array<int,array<string,array{int|float,int}>> */
    private array $numbers = [];
    /** @var list<array<string,mixed>> */
    private array $rows = [];
    /** @var array<int,Preview> */
    private array $declarations = [];

    /** @param Closure(int):void $checkpoint */
    public function __construct(
        private readonly int $definition,
        private readonly string $kind,
        private readonly int $limit,
        private readonly Closure $checkpoint,
    ) {}

    /** @param array{int,int,int|float,int} $row */
    public function number(int $expected, array $row): void
    {
        [$subject, $definition, $value, $quality] = $row;
        $key = 's:' . $subject;
        if ($definition !== $expected || $subject < 1 || isset($this->numbers[$definition][$key])) {
            throw new UnexpectedValueException('Invalid indexed measurement.');
        }
        ($this->checkpoint)(1024 + 160 * \count($this->numbers[$definition] ?? []));
        $this->numbers[$definition][$key] = [$value, $quality];
    }

    /** @param array{subject:string,kind:string,file:?string,line:?int} $site */
    public function subject(MeasurementCatalog $catalog, int $id, ?int $logical, array $site): void
    {
        $key = 's:' . $id;
        $number = $this->numbers[$this->definition][$key] ?? null;
        foreach (array_keys($this->numbers) as $definition) {
            if (isset($this->numbers[$definition][$key])) {
                $catalog->value($definition, ...$this->numbers[$definition][$key]);
                unset($this->numbers[$definition][$key]);
            }
        }
        if ($this->kind === 'logical' && $logical !== null) {
            $this->declarations[$logical]->add($site);
        }
        if ($this->kind !== $site['kind']) {
            return;
        }
        ($this->checkpoint)(4096 + 192 * \count($this->rows));
        if ($this->kind === 'logical') {
            $this->declarations[$id] = new Preview($this->limit, $this->checkpoint);
        }
        $this->rows[] = $site + MetricNumber::describe($number);
    }

    /** @return list<array<string,mixed>> */
    public function rows(): array
    {
        if (array_filter($this->numbers) !== []) {
            throw new UnexpectedValueException('Measurement without a subject.');
        }
        $index = 0;
        foreach ($this->declarations as $preview) {
            ($this->checkpoint)(1024);
            $this->rows[$index++]['declarations'] = $preview->result();
        }

        return $this->rows;
    }
}
