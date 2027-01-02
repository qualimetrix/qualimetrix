<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Observation;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\GraphGrowth;
use UnexpectedValueException;

/** One question shares a graph budget across all its physical slices. */
final readonly class OutgoingReader
{
    private ReplayBudget $graph;
    private ReplayBudget $index;
    private int $declarations;
    private int $edges;
    /** @var array<string,string> */
    private array $names;
    /** @var array<string,string> */
    private array $statuses;

    /** @param Closure(string,int,int):iterable<mixed> $range */
    public function __construct(
        private Closure $range,
        private int $maxEntries,
        private int $maxBytes,
        private GraphGrowth $growth,
    ) {
        $this->graph = new ReplayBudget($maxEntries, $maxBytes);
        $this->index = new ReplayBudget($maxEntries, $maxBytes);
        $counts = $this->single('graph', 1, 'counts', 5);
        $this->declarations = $counts->number(1);
        $this->edges = $counts->number(2);
        $nodes = $counts->number(3);
        $lookups = $counts->number(4);
        $remaining = min($maxEntries, \PHP_INT_MAX - 2);
        foreach ([$this->declarations, $this->edges, $nodes, $lookups] as $size) {
            if ($size > $remaining) {
                throw new UnexpectedValueException('Invalid graph counts.');
            }
            $remaining -= $size;
        }
        [$this->names, $this->statuses] = $this->catalog($nodes, $lookups);
    }

    /** @param Closure(array<string,string>,array<string,string>,int,int):string $resolve */
    public function read(Closure $resolve): GraphInputEvidence
    {
        $root = $resolve($this->names, $this->statuses, $this->declarations, $this->edges);
        $input = $this->selected($root);
        $admission = new GraphAdmission($this->maxEntries, $this->maxBytes, $this->growth);

        return $admission->admit($input) ?? throw new UnexpectedValueException('Invalid or over-budget outgoing graph.');
    }

    /** @return array{array<string,string>,array<string,string>} */
    private function catalog(int $nodes, int $lookups): array
    {
        if ($nodes === 0) {
            if ($this->declarations !== 0 || $this->edges !== 0 || $lookups !== 0) {
                throw new UnexpectedValueException('Missing graph nodes.');
            }

            return [[], []];
        }
        $stream = $this->slice('graph', 2 + $this->declarations + $this->edges, $nodes);
        [$names, $statuses] = $stream->nodes($nodes);
        $stream->finish();
        SpellingReplay::checkCatalog($names, $statuses, $this->declarations, $lookups);
        if ($lookups > $this->edges) {
            throw new UnexpectedValueException('More graph spelling lookups than occurrences.');
        }

        return [$names, $statuses];
    }

    /** @return array{int,int} */
    private function directory(string $root): array
    {
        $position = 0;
        foreach ($this->names as $fold => $name) {
            ++$position;
            if ($name === $root) {
                $row = $this->single('outgoing', $position, 'source', 4);

                return OutgoingIndex::directory($row, $position, \count($this->names), $this->edges, $this->statuses[$fold]);
            }
        }
        throw new UnexpectedValueException('Missing outgoing graph node.');
    }

    private function selected(string $root): GraphInputEvidence
    {
        [$first, $count] = $this->directory($root);
        if ($count === 0) {
            return new GraphInputEvidence([], [], $this->names, []);
        }
        $runs = $this->slice('outgoing', $first, $count);
        $facts = $seen = $edges = [];
        $end = 0;
        for ($i = 0; $i < $count; ++$i) {
            $run = $runs->take('run', 4);
            [$id, $start, $length] = OutgoingIndex::run($run, $end, $this->declarations, $this->edges);
            $end = $start + $length;
            if (!isset($facts[$id])) {
                $fact = $this->declaration($id, $root);
                $key = $fact->declaration->toCanonical();
                if (isset($seen[$key])) {
                    throw new UnexpectedValueException('Repeated outgoing declaration.');
                }
                $this->growth->index(\count($seen));
                $seen[$key] = true;
                $this->growth->index(\count($facts));
                $facts[$id] = $fact;
            }
            $stream = $this->slice('graph', 2 + $this->declarations + $start, $length);
            for ($j = 0; $j < $length; ++$j) {
                $edge = OccurrenceRecord::read($stream, [$id => $facts[$id]]);
                SpellingReplay::endpoint($this->names, $edge->targetLogical()->toString());
                $this->growth->append(\count($edges));
                $edges[] = $edge;
            }
            $stream->finish();
        }
        $runs->finish();
        $this->growth->check(32 * \count($facts));

        return new GraphInputEvidence($edges, array_values($facts), $this->names, []);
    }

    private function declaration(int $id, string $root): ClassLikeDeclaration
    {
        $stream = $this->slice('graph', 2 + $id, 1);
        $fact = DeclarationRecord::read($stream, 1)[0];
        $stream->finish();
        $name = $fact->logical->symbolPath->toString();
        if (SpellingReplay::endpoint($this->names, $name) !== $root || strcmp($root, $name) > 0) {
            throw new UnexpectedValueException('Invalid outgoing source.');
        }

        return $fact;
    }

    private function single(string $section, int $position, string $tag, int $width): GraphRecord
    {
        $stream = $this->slice($section, $position, 1);
        $row = $stream->take($tag, $width);
        $stream->finish();

        return $row;
    }

    private function slice(string $section, int $first, int $count): GraphRecordStream
    {
        $records = ($this->range)($section, $first, $count);

        return new GraphRecordStream($records, $section === 'graph' ? $this->graph : $this->index, $this->growth);
    }
}
