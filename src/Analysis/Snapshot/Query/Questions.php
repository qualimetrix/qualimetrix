<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyRelationTokens;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphQueries;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Query\Graph\Grouping;
use Qualimetrix\Analysis\Snapshot\Query\Graph\QuestionNames;
use Qualimetrix\Analysis\Snapshot\Query\Graph\ReachQuery;
use Qualimetrix\Analysis\Snapshot\Query\Views\ViewQuery;

/** One question against a verified graph and its corresponding assignment evidence. */
final readonly class Questions
{
    private GraphQueries $queries;
    private QuestionNames $names;

    private function __construct(GraphObservation $graph, private AssignmentRead $facts, private int $limit)
    {
        $this->queries = new GraphQueries($graph);
        $this->names = new QuestionNames($graph->input->canonicalByFold, $graph->statusByFold, $limit);
    }

    /**
     * @param array<string,mixed> $arguments
     * @param array{complete:bool,declarationLines:array<string,int>}|null $coverage
     *
     * @return array<string,mixed>
     */
    public static function ask(
        GraphObservation $graph,
        AssignmentRead $facts,
        string $question,
        array $arguments,
        int $limit,
        ?array $coverage = null,
    ): array {
        if (\in_array($question, ['consumers', 'unreached'], true)) {
            if ($coverage === null) {
                throw new InvalidArgumentException('Static reach requires verified collection coverage.');
            }
            $reach = new ReachQuery($graph, $facts, $limit, $coverage['complete'], $arguments['maxReachWork'] ?? null);

            return $question === 'consumers'
                ? $reach->consumers($arguments['class'], $arguments['by'] ?? 'entry-point', ($arguments['transitive'] ?? false) === true ? null : 1)
                : $reach->unreached($arguments['view'] ?? null, $coverage['declarationLines']);
        }

        return (new self($graph, $facts, $limit))->answer($question, $arguments);
    }

    /**
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    private function answer(string $question, array $arguments): array
    {
        return match ($question) {
            'deps', 'dependents' => $this->neighbors($question, $arguments),
            'path' => $this->paths($arguments),
            'edges' => $this->edges($arguments),
            'cycles' => $this->cycles($arguments),
            'assignment', 'explain' => $this->views($question, $arguments),
            default => throw new InvalidArgumentException('Unknown snapshot question.'),
        };
    }

    /**
     * @param 'deps'|'dependents' $direction
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    private function neighbors(string $direction, array $arguments): array
    {
        $class = $this->names->subject($arguments['class']);
        $kind = $arguments['kind'] ?? null;
        if ($kind !== null && DependencyRelationTokens::expand($kind) === null) {
            throw new InvalidArgumentException('Unknown dependency kind.');
        }
        $depth = $arguments['depth'] ?? 1;
        if (!isset($arguments['groupBy'])) {
            return $this->queries->neighbors($class, $direction, $depth, $kind, $this->limit);
        }
        $groups = Grouping::resolve($this->facts, $this->names, $arguments['groupBy']);

        $result = $this->queries->neighbors($class, $direction, $depth, $kind, $this->limit, $groups->reached(...));

        return $result + $groups->coverage();
    }

    /**
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    private function paths(array $arguments): array
    {
        return $this->queries->paths(
            $this->names->subject($arguments['from']),
            $this->names->subject($arguments['to']),
            $arguments['maxPaths'] ?? $this->limit,
            $this->limit,
        );
    }

    /**
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    private function edges(array $arguments): array
    {
        $selector = isset($arguments['view']) ? 'view:' . $arguments['view'] : ($arguments['groupBy'] ?? null);
        if (!isset($arguments['from'], $arguments['to'])) {
            return $this->matrix($selector ?? throw new InvalidArgumentException('A group matrix requires a view or a namespace depth.'));
        }
        ['from' => $from, 'to' => $to] = $arguments;
        if ($selector === null) {
            return $this->queries->edges($this->names->subject($from), $this->names->subject($to), $this->limit);
        }
        $groups = Grouping::resolve($this->facts, $this->names, $selector);
        $labels = $groups->names();

        return $this->queries->edges(
            $this->names->label('group', $from, $labels),
            $this->names->label('group', $to, $labels),
            $this->limit,
            $groups->membership(...),
        );
    }

    /** @return array<string,mixed> */
    private function matrix(string $selector): array
    {
        $groups = Grouping::resolve($this->facts, $this->names, $selector);

        return $this->queries->matrix($this->limit, $groups->projectMembership(...)) + ['unassignedClasses' => $groups->unassigned()];
    }

    /**
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    private function cycles(array $arguments): array
    {
        $level = $arguments['level'] ?? 'class';
        $member = $arguments['proposeCut'] ?? null;
        if ($level === 'class' && $member === null) {
            return $this->queries->cycles($this->limit);
        }
        $groups = Grouping::resolve($this->facts, $this->names, $level);
        if ($member !== null) {
            return $this->queries->proposeCut(
                $this->names->label('group', $member, $groups->names()),
                $groups->projectMembership(...),
                $groups->returnMarks(),
                $this->limit,
            );
        }

        return $this->queries->cycles($this->limit, $groups->projectMembership(...));
    }

    /**
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    private function views(string $question, array $arguments): array
    {
        $name = isset($arguments['class']) ? $this->names->observed($this->facts, $arguments['class']) : null;
        $selected = isset($arguments['view']) ? $this->names->view($this->facts, $arguments['view']) : null;
        $query = new ViewQuery();
        if ($question === 'assignment') {
            return $query->assignment($this->facts, $name, $selected, $this->limit);
        }
        if ($name === null || $selected === null) {
            throw new InvalidArgumentException('Explanation requires a class and a view.');
        }

        return $query->explain($this->facts, $name, $selected, $this->limit);
    }
}
