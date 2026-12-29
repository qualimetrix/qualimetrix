<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics\Join;

use Closure;

/** @phpstan-import-type Occurrences from JoinPopulation */
final class MarkedSources implements OccurrenceRanking
{
    /** @var array<string,int> */
    private array $counts = [];
    /** @var array<string,list<int>> */
    private array $positions = [];
    /** @var array<string,array<string,int>> */
    private array $directions = [];
    /** @var Closure(string,string,string):bool */
    private readonly Closure $marked;

    /**
     * @param Occurrences $dependencies
     * @param callable(string,string,string):bool $marked
     * @param Closure(int):void $checkpoint
     */
    public function __construct(
        private readonly array $dependencies,
        private readonly JoinPopulation $population,
        callable $marked,
        private readonly int $limit,
        private readonly Closure $checkpoint,
    ) {
        $this->marked = $marked(...);
    }

    public function observe(int $ordinal, string $source, string $target, ?string $reason): string
    {
        if ($reason !== null) {
            return $reason;
        }
        $from = $this->population->owner($source);
        $to = $this->population->owner($target);
        $edge = $this->dependencies[$ordinal];
        if (!($this->marked)($from, $to, $edge->type->value)) {
            return 'unmarked';
        }
        ($this->checkpoint)(2048 + 96 * (\count($this->directions) + \count($this->directions[$from] ?? [])));
        $this->directions[$from][$to] = ($this->directions[$from][$to] ?? 0) + 1;
        $subject = $edge->source->toCanonical();
        ($this->checkpoint)(2048 + 192 * \count($this->counts) + 32 * \count($this->positions[$subject] ?? []));
        $this->counts[$subject] = $this->countFor($subject) + 1;
        if ($this->counts[$subject] <= $this->limit) {
            // Index the held occurrence list; expand only the sources that survive ranking.
            $this->positions[$subject][] = $ordinal;
        }

        return 'marked';
    }

    public function countFor(string $subject): int
    {
        return $this->counts[$subject] ?? 0;
    }

    /** @return array<string,mixed> */
    public function preview(string $subject): array
    {
        $total = $this->countFor($subject);
        $items = [];
        ($this->checkpoint)(2048 + 1024 * min($this->limit, $total));
        foreach ($this->positions[$subject] ?? [] as $ordinal) {
            ($this->checkpoint)(4096 + 32 * \count($items));
            $items[] = $this->site($ordinal, $subject);
        }

        return ['count' => $total, 'sites' => ['items' => $items, 'total' => $total, 'omitted' => $total - \count($items)]];
    }

    /** @return array<string,mixed> */
    private function site(int $ordinal, string $subject): array
    {
        $edge = $this->dependencies[$ordinal];
        $source = $this->population->names->endpoint($edge->sourceLogical()->toString());
        $observedTarget = $edge->targetLogical()->toString();
        $target = $this->population->names->endpoint($observedTarget);

        return [
            'ordinal' => $ordinal,
            'sourceDeclaration' => $subject,
            'source' => $source,
            'target' => $target,
            'observedTarget' => $observedTarget,
            'status' => $this->population->names->status($target),
            'duplicate' => \count($this->population->declarations($target)) > 1,
            'from' => $this->population->owner($source),
            'to' => $this->population->owner($target),
            'kind' => $edge->type->value,
            'file' => $edge->source->file->value(),
            'line' => $edge->location->line(),
        ];
    }

    /**
     * @param array<string,true> $eligible
     * @param array<string,true> $missing
     * @param array<string,true> $nonfinite
     *
     * @return array<string,mixed>
     */
    public function summary(array $eligible, array $missing, array $nonfinite): array
    {
        $eligibleSources = $eligibleSites = $missingSources = $missingSites = 0;
        $nonfiniteSources = $nonfiniteSites = 0;
        foreach ($this->counts as $subject => $count) {
            if (isset($eligible[$subject])) {
                ++$eligibleSources;
                $eligibleSites += $count;
            } elseif (isset($missing[$subject])) {
                ++$missingSources;
                $missingSites += $count;
            } elseif (isset($nonfinite[$subject])) {
                ++$nonfiniteSources;
                $nonfiniteSites += $count;
            }
        }

        return compact('eligibleSources', 'eligibleSites', 'missingSources', 'missingSites', 'nonfiniteSources', 'nonfiniteSites') + [
            'sources' => \count($this->counts),
            'directions' => $this->directions(),
        ];
    }

    /** @return array{items:list<array{from:string,to:string,count:int}>,total:int,omitted:int,singletons:int} */
    private function directions(): array
    {
        $rows = [];
        $singletons = 0;
        foreach ($this->directions as $from => $targets) {
            foreach ($targets as $to => $count) {
                ($this->checkpoint)(1024 + 32 * \count($rows));
                $rows[] = ['from' => (string) $from, 'to' => (string) $to, 'count' => $count];
                if ($count === 1) {
                    ++$singletons;
                }
            }
        }
        $total = \count($rows);
        ($this->checkpoint)(2048 + 160 * $total);
        usort($rows, static function (array $a, array $b): int {
            $group = ($a['count'] > 1) <=> ($b['count'] > 1);
            if ($group !== 0) {
                return $group;
            }

            return $a['from'] === $b['from'] ? strcmp($a['to'], $b['to']) : strcmp($a['from'], $b['from']);
        });
        $items = \array_slice($rows, 0, $this->limit);

        return ['items' => $items, 'total' => $total, 'omitted' => $total - \count($items), 'singletons' => $singletons];
    }
}
