<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Query;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;

/**
 * @phpstan-import-type Site from OccurrenceSite
 *
 * @phpstan-type Path array{from: string, to: string, steps: list<Site>, omitted: int}
 */
final class ShortestPaths
{
    // Bound repeated path prefixes independently of the size of the stored graph.
    private const int MAX_PREVIEW_ROWS = 50_000;

    /** @var array<string, array<string, Dependency>> */
    private array $choices = [];

    /** @var array<string, int> */
    private array $counts = [];

    public function __construct(private readonly Traversal $reverse, private readonly string $to)
    {
        $this->counts[$to] = 1;
        // Reverse breadth-first order makes every suffix count available before its callers.
        foreach ($this->reverse->last as $name => $edges) {
            $this->record($name, $edges);
        }
    }

    /** @return array{items: list<Path>, omitted: int, lowerBound: bool} */
    public function preview(string $from, int $maxPaths, int $limit): array
    {
        $total = $this->counts[$from] ?? 0;
        $items = [];
        $shown = min($total, $maxPaths, $limit);
        $length = min($this->reverse->distance[$from] ?? 0, $limit);
        if ($shown > intdiv(self::MAX_PREVIEW_ROWS, 1 + $length)) {
            throw new InvalidArgumentException('Path preview exceeds 50000 paths and steps combined. Reduce --max-paths or --limit.');
        }
        for ($rank = 0; $rank < $shown; ++$rank) {
            $steps = $this->steps($from, $rank, $limit);
            $items[] = [
                'from' => $from,
                'to' => $this->to,
                'steps' => $steps,
                'omitted' => $this->reverse->distance[$from] - \count($steps),
            ];
        }

        return ['items' => $items, 'omitted' => $total - \count($items), 'lowerBound' => $total === \PHP_INT_MAX];
    }

    /** @param list<Dependency> $edges */
    private function record(string $name, array $edges): void
    {
        usort($edges, OccurrenceSite::compare(...));
        $count = 0;
        foreach ($edges as $edge) {
            $target = $edge->targetLogical()->toString();
            if (isset($this->choices[$name][$target])) {
                continue;
            }
            $this->choices[$name][$target] = $edge;
            $count += min(\PHP_INT_MAX - $count, $this->counts[$target]);
        }
        $this->counts[$name] = $count;
    }

    /** @return list<Site> */
    private function steps(string $name, int $rank, int $limit): array
    {
        $steps = [];
        for ($i = 0; $i < $limit && isset($this->choices[$name]); ++$i) {
            foreach ($this->choices[$name] as $target => $edge) {
                if ($rank < $this->counts[$target]) {
                    $steps[] = OccurrenceSite::project($edge);
                    $name = $target;
                    break;
                }
                $rank -= $this->counts[$target];
            }
        }

        return $steps;
    }
}
