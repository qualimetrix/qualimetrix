<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyRelationTokens;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphQueries;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Snapshot\Query\Graph\Grouping;
use Qualimetrix\Analysis\Snapshot\Query\Graph\QuestionNames;
use Qualimetrix\Analysis\Snapshot\Query\Views\ViewQuery;

/** One question against a verified graph and its corresponding assignment evidence. */
final readonly class Questions
{
    private GraphQueries $queries;
    private QuestionNames $names;

    private function __construct(GraphObservation $graph, private AssignmentEvidence $facts, private int $limit)
    {
        $this->queries = new GraphQueries($graph);
        $this->names = new QuestionNames($graph, $limit);
    }

    /**
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    public static function ask(GraphObservation $graph, AssignmentEvidence $facts, string $question, array $arguments, int $limit): array
    {
        $query = new self($graph, $facts, $limit);

        return match ($question) {
            'deps', 'dependents' => $query->neighbors($question, $arguments),
            'path' => $query->paths($arguments),
            'edges' => $query->edges($arguments),
            'cycles' => $query->cycles($arguments['level'] ?? 'class'),
            'assignment', 'explain' => $query->views($question, $arguments),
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
        $from = $arguments['from'];
        $to = $arguments['to'];
        $selector = isset($arguments['view']) ? 'view:' . $arguments['view'] : ($arguments['groupBy'] ?? null);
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
    private function cycles(string $level): array
    {
        if ($level === 'class') {
            return $this->queries->cycles($this->limit);
        }
        $groups = Grouping::resolve($this->facts, $this->names, $level);

        return $this->queries->cycles($this->limit, $groups->membership(...));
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
