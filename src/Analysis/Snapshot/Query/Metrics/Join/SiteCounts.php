<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics\Join;

/** Endpoint facts may overlap. Each occurrence contributes to just one site category. */
final class SiteCounts
{
    private const array EXCLUSIONS = ['outside' => 0, 'unassigned' => 0, 'uncertain' => 0];

    /** @var array<string,int> */
    private array $sites;
    /** @var array<string,array<string,int>> */
    private array $endpoints = [
        'source' => self::EXCLUSIONS,
        'target' => self::EXCLUSIONS + ['external' => 0, 'unresolved' => 0, 'duplicate' => 0],
    ];

    public function __construct(private readonly string $mode)
    {
        $this->sites = self::EXCLUSIONS + ($mode === 'consumers'
            ? ['external' => 0, 'unresolved' => 0, 'duplicate' => 0, 'same' => 0, 'other' => 0]
            : ['marked' => 0, 'unmarked' => 0]);
    }

    public function exclusion(JoinPopulation $population, string $source, string $target): ?string
    {
        $status = $population->names->status($target);
        $duplicate = \count($population->declarations($target)) > 1;
        $from = $this->endpoint('source', $population->exclusion($source));
        $to = $this->endpoint('target', $population->exclusion($target));
        if ($duplicate) {
            ++$this->endpoints['target']['duplicate'];
        }
        if ($status !== 'declared') {
            ++$this->endpoints['target'][$status];
            if ($this->mode === 'consumers') {
                return $status;
            }
        }
        foreach (self::EXCLUSIONS as $reason => $_) {
            if ($from === $reason || $to === $reason) {
                return $reason;
            }
        }

        return $duplicate && $this->mode === 'consumers' ? 'duplicate' : null;
    }

    private function endpoint(string $side, ?string $reason): ?string
    {
        if ($reason !== null) {
            ++$this->endpoints[$side][$reason];
        }

        return $reason;
    }

    public function record(string $category): void
    {
        ++$this->sites[$category];
    }

    /** @return array{total:int,sites:array<string,int>,endpoints:array<string,array<string,int>>} */
    public function summary(): array
    {
        return ['total' => array_sum($this->sites), 'sites' => $this->sites, 'endpoints' => $this->endpoints];
    }
}
