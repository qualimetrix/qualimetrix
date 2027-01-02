<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Observation;

use Generator;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\GraphGrowth;
use UnexpectedValueException;

/** Directory positions are one-based; physical ordinals match GraphRecords' zero-based lists. */
final class OutgoingIndex
{
    /** @return array{int,int} */
    public static function directory(GraphRecord $row, int $position, int $nodes, int $edges, string $status): array
    {
        $first = $row->number(2);
        $count = $row->number(3);
        $base = $nodes + 1;
        if ($row->number(1) !== $position || $first < $base || $first - $base > $edges - $count
            || ($position === 1 && $first !== $base) || ($count !== 0 && $status !== 'declared')
        ) {
            throw new UnexpectedValueException('Invalid outgoing directory.');
        }

        return [$first, $count];
    }

    /** @return array{int,int,int} */
    public static function run(GraphRecord $row, int $end, int $declarations, int $edges): array
    {
        $id = $row->number(1);
        $start = $row->number(2);
        $length = $row->number(3);
        if ($id >= $declarations || $start < $end || $length === 0 || $start > $edges - $length) {
            throw new UnexpectedValueException('Invalid outgoing run.');
        }

        return [$id, $start, $length];
    }

    /** @return Generator<int,list<mixed>> */
    public static function rows(GraphInputEvidence $input, GraphGrowth $growth): Generator
    {
        $growth->check();
        $runs = self::runs($input, $growth);
        $first = \count($input->canonicalByFold) + 1;
        $position = 0;
        foreach ($input->canonicalByFold as $name) {
            $growth->check();
            $count = \count($runs[$name] ?? []);
            yield ['source', ++$position, $first, $count];
            $first += $count;
        }
        foreach ($input->canonicalByFold as $name) {
            foreach ($runs[$name] ?? [] as $run) {
                $growth->check();
                yield $run;
            }
        }
    }

    /** @return array<string,int> */
    private static function positions(GraphInputEvidence $input, GraphGrowth $growth): array
    {
        $positions = [];
        foreach ($input->declarations as $index => $fact) {
            $growth->index($index);
            $positions[$fact->declaration->toCanonical()] = $index;
        }
        return $positions;
    }

    /** @return array<string,list<array{string,int,int,int}>> */
    private static function runs(GraphInputEvidence $input, GraphGrowth $growth): array
    {
        $positions = self::positions($input, $growth);
        $runs = [];
        $index = 0;
        while (isset($input->dependencies[$index])) {
            $growth->check();
            $first = $index;
            $edge = $input->dependencies[$first];
            $key = $edge->source->toCanonical();
            $source = $positions[$key] ?? throw new UnexpectedValueException('Missing graph declaration.');
            while (isset($input->dependencies[++$index])) {
                $next = $input->dependencies[$index]->source;
                if ($next !== $edge->source && $next->toCanonical() !== $key) {
                    break;
                }
                $growth->check();
            }
            $name = SpellingReplay::endpoint($input->canonicalByFold, $edge->sourceLogical()->toString());
            if (!isset($runs[$name])) {
                $growth->index(\count($runs));
            }
            $growth->append(\count($runs[$name] ?? []));
            $runs[$name][] = ['run', $source, $first, $index - $first];
        }

        return $runs;
    }
}
