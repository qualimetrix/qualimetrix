<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Graph;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachIndex;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachTree;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\EntryReach;

final readonly class ReachQuery
{
    private QuestionNames $names;
    private ReachWork $work;

    public function __construct(
        private GraphObservation $graph,
        private AssignmentRead $facts,
        private int $limit,
        private bool $complete,
        ?int $maxReachWork,
    ) {
        $this->names = new QuestionNames($graph->input->canonicalByFold, $graph->statusByFold, $limit);
        $this->work = new ReachWork($maxReachWork ?? $facts->maxReachWork());
    }

    /**
     * @param 1|null $depth
     *
     * @return array<string,mixed>
     */
    public function consumers(string $class, string $by, ?int $depth): array
    {
        $target = $this->names->subject($class);
        $entries = $by === 'entry-point' ? EntryReach::roots($this->outcomes()) : null;
        $groups = $this->consumerGrouping($by);
        $index = new ReachIndex($this->graph->facts(), $this->work);
        $index = $depth === null ? $index->throughImplementations() : $index;
        $tree = $index->multiSourceReach([$target], direction: 'reverse', depth: $depth);
        $names = self::consuming($tree, $target, $entries['roots'] ?? $tree->names());
        $gap = !$this->complete;
        $details = [];
        if ($entries !== null) {
            $possible = self::consuming($tree, $target, $entries['possible']);
            $gap = $gap || $entries['roots'] === [] || $possible !== [];
            $details = ['provenRoots' => \count($entries['roots']), 'possibleConsumers' => \count($possible)];
        }

        return [
            'class' => $target, 'by' => $by, 'transitive' => $depth === null, 'gap' => $gap,
        ] + $details + (new ReachPreview($this->limit, $groups))->consumers($names, $tree);
    }

    private function consumerGrouping(string $by): ?Grouping
    {
        return match (true) {
            $by === 'class', $by === 'entry-point' => null,
            str_starts_with($by, 'view:') => Grouping::resolve($this->facts, $this->names, $by),
            default => throw new InvalidArgumentException('Expected entry-point, class or view:<name>.'),
        };
    }

    /**
     * @param iterable<string> $candidates
     *
     * @return list<string>
     */
    private static function consuming(ReachTree $tree, string $target, iterable $candidates): array
    {
        $names = [];
        foreach ($candidates as $name) {
            if ($name !== $target && $tree->reaches($name)) {
                $names[] = $name;
            }
        }
        sort($names, \SORT_STRING);

        return $names;
    }

    /**
     * @param array<string,int> $lines
     *
     * @return array<string,mixed>
     */
    public function unreached(?string $view, array $lines): array
    {
        $groups = $view === null ? null : Grouping::resolve($this->facts, $this->names, 'view:' . $view);
        $outcomes = $this->outcomes();
        $graph = $this->graph->facts();
        $result = EntryReach::classify($graph, $outcomes, $this->complete, $this->work);
        $sites = new DeclarationSites($graph, $result['unreached'], $lines, $this->limit);

        return [
            'evidence' => 'Statically unreached from entry points in the analyzed scope.',
            'view' => $view,
            'gap' => $result['gap'],
            'provenRoots' => \count($result['roots']),
            'possibleRoots' => \count($result['possible']),
            'uncertainDeclarations' => \count($result['uncertain']),
        ] + (new ReachPreview($this->limit, $groups))->unreached($result['unreached'], $sites);
    }

    /** @return array<string,string> */
    private function outcomes(): array
    {
        if ($this->facts->entryCriteria() === []) {
            throw new InvalidArgumentException('This question requires architecture.entry_points in the selected snapshot.');
        }

        return $this->facts->entryOutcomes();
    }
}
