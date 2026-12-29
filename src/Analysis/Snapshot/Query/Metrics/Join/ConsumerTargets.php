<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics\Join;

use Closure;

final class ConsumerTargets implements OccurrenceRanking
{
    /** @var array<string,array<string,string>> */
    private array $owners = [];
    /** @var array<string,int> */
    private array $excluded = [];
    /** @var array<string,string> */
    private array $unknown = [];

    /** @param Closure(int):void $checkpoint */
    public function __construct(private readonly JoinPopulation $population, private readonly int $limit, private readonly Closure $checkpoint) {}

    public function observe(int $ordinal, string $source, string $target, ?string $reason): string
    {
        $paths = $this->population->declarations($target);
        if ($reason !== null) {
            if ($paths !== [] && !($reason === 'unassigned' && $this->population->exclusion($source) === 'unassigned')) {
                $this->exclude($target, $paths);
            }

            return $reason;
        }
        $from = $this->population->owner($source);
        if ($from === $this->population->owner($target)) {
            return 'same';
        }
        $subject = $paths[0];
        ($this->checkpoint)(1024 + 96 * (\count($this->owners) + \count($this->owners[$subject] ?? [])));
        $this->owners[$subject][$from] = $from;

        return 'other';
    }

    /** @param non-empty-list<string> $paths */
    private function exclude(string $target, array $paths): void
    {
        // Visit the duplicate declarations once, without attributing the site to any of them.
        if (!isset($this->excluded[$target])) {
            ($this->checkpoint)(1024 + 96 * (\count($this->unknown) + \count($paths) + \count($this->excluded)));
            foreach ($paths as $subject) {
                $this->unknown[$subject] = $target;
            }
            $this->excluded[$target] = 0;
        }
        ++$this->excluded[$target];
    }

    public function countFor(string $subject): int
    {
        return \count($this->owners[$subject] ?? []);
    }

    /** @return array{count:int,excludedSites:int,consumers:array{items:list<string>,total:int,omitted:int}} */
    public function preview(string $subject): array
    {
        $total = $this->countFor($subject);
        ($this->checkpoint)(2048 + 160 * $total);
        $owners = array_values($this->owners[$subject] ?? []);
        sort($owners, \SORT_STRING);
        $items = \array_slice($owners, 0, $this->limit);

        return [
            'count' => $total,
            'excludedSites' => isset($this->unknown[$subject]) ? $this->excluded[$this->unknown[$subject]] : 0,
            'consumers' => ['items' => $items, 'total' => $total, 'omitted' => $total - \count($items)],
        ];
    }

    /**
     * @param array<string,true> $eligible
     * @param array<string,true> $missing
     * @param array<string,true> $nonfinite
     *
     * @return array<string,int>
     */
    public function summary(array $eligible, array $missing, array $nonfinite): array
    {
        $positive = $unknown = $zero = $positiveWithExclusions = 0;
        foreach ($eligible as $subject => $_) {
            if (isset($this->owners[$subject])) {
                ++$positive;
                if (isset($this->unknown[$subject])) {
                    ++$positiveWithExclusions;
                }
            } elseif (isset($this->unknown[$subject])) {
                ++$unknown;
            } else {
                ++$zero;
            }
        }

        return compact('positive', 'zero', 'unknown', 'positiveWithExclusions') + [
            'missing' => \count($missing), 'nonfinite' => \count($nonfinite),
        ];
    }
}
