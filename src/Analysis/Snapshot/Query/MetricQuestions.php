<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use Qualimetrix\Analysis\Snapshot\Format\StoredSnapshot;
use Qualimetrix\Analysis\Snapshot\Query\Graph\Grouping;
use Qualimetrix\Analysis\Snapshot\Query\Graph\QuestionNames;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\MetricJoin;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\MetricRanking;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\RankCriteria;
use RuntimeException;

final readonly class MetricQuestions
{
    private function __construct(private string|RankCriteria $request, private int $limit)
    {
        if ($limit < 1 || $request === '') {
            throw new InvalidArgumentException('Expected a non-empty metric subject and a positive limit.');
        }
    }

    public static function show(string $subject, int $limit): self
    {
        return new self($subject, $limit);
    }

    /** @param array<string,mixed> $criteria */
    public static function rank(array $criteria, int $limit): self
    {
        return new self(RankCriteria::read($criteria), $limit);
    }

    /**
     * @param Closure(string,int):array<string,mixed> $show
     * @param Closure(string,string,int,?LoadedSnapshot):array<string,mixed> $rank
     * @param Closure(int):void $checkpoint
     *
     * @return array<string,mixed>
     */
    public function answer(Closure $show, Closure $rank, StoredSnapshot $stored, Closure $checkpoint): array
    {
        $data = \is_string($this->request)
            ? $show($this->request, $this->limit)
            : $this->ranking($this->request, $rank, $stored, $checkpoint);
        $summary = array_intersect_key($stored->summary, array_flip(['id', 'created', 'complete', 'status', 'scope', 'warning']));
        if ($data['measurement']['status'] === 'unavailable') {
            $data['guidance'] = 'Create a measured snapshot with check --snapshot or snapshot:create.';
        }
        $answer = $summary + $data;
        $bytes = self::renderBytes($answer);
        try {
            $checkpoint($bytes);
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(), 'memory_limit')) {
                throw $error;
            }
            throw new InvalidArgumentException('Insufficient memory for the metric answer. Reduce --limit or check PHP memory_limit.', previous: $error);
        }

        return $answer;
    }

    /**
     * @param Closure(string,string,int,?LoadedSnapshot):array<string,mixed> $rank
     * @param Closure(int):void $checkpoint
     *
     * @return array<string,mixed>
     */
    private function ranking(RankCriteria $criteria, Closure $rank, StoredSnapshot $stored, Closure $checkpoint): array
    {
        if ($criteria->view !== null && !\in_array($criteria->view, $stored->summary['views'], true)) {
            throw new InvalidArgumentException('Unknown architecture view. Use snapshot:show to list the saved views.');
        }
        $loaded = $criteria->mode === null ? null : $stored->graph();
        $data = $rank($criteria->key, $criteria->level, $this->limit, $loaded);
        if ($data['measurement']['mode'] === 'none') {
            return $data;
        }
        $join = null;
        if ($loaded !== null && $criteria->mode !== null && $criteria->view !== null) {
            if ($data['storage'] !== 'declaration') {
                throw new InvalidArgumentException('Dependency questions require a class declaration metric.');
            }
            $join = $this->join($loaded, $criteria->mode, $criteria->view, $checkpoint);
        }
        $ranking = new MetricRanking($criteria, $this->limit, $checkpoint, $join);
        $rows = $data['rows'];
        unset($data['rows']);

        return $data + $ranking->answer($rows);
    }

    /** @param Closure(int):void $checkpoint */
    private function join(LoadedSnapshot $loaded, string $mode, string $view, Closure $checkpoint): MetricJoin
    {
        $input = $loaded->graph->input;
        $facts = $loaded->assignments;
        $names = new QuestionNames($input->canonicalByFold, $loaded->graph->statusByFold, $this->limit);
        $grouping = Grouping::resolve($facts, $names, 'view:' . $view);
        $checkpoint(4096 + 32 * \count($input->canonicalByFold));

        return new MetricJoin([
            'dependencies' => $input->dependencies,
            'declarations' => $input->declarations,
            'names' => $names,
            'groupings' => $grouping->assignments(),
            'observedNames' => $facts->observedNames(),
            'provisional' => $facts->metadata($view)['provisional'],
            'marks' => $mode === 'marked' ? $this->marks($loaded, $view, $grouping, $checkpoint) : null,
        ], $mode, $view, $this->limit, $checkpoint);
    }

    /**
     * @param Closure(int):void $checkpoint
     *
     * @return callable(string,string,string):bool
     */
    private function marks(LoadedSnapshot $loaded, string $view, Grouping $grouping, Closure $checkpoint): callable
    {
        $bytes = 4096;
        foreach ($loaded->assignments->policy($view)['allow'] as $entry) {
            foreach ($entry['targets'] as $target) {
                if ($target['allowCycle'] === true) {
                    $bytes += 1024 + 128 * \count($target['relations'] ?? []);
                }
            }
        }
        $checkpoint($bytes);

        return $grouping->returnMarks();
    }

    /** Reserve the framed tree, escaped byte strings, line buffers and final document. */
    private static function renderBytes(mixed $value): int
    {
        if (!\is_array($value)) {
            return \is_string($value) ? 128 + 24 * \strlen($value) : 128;
        }
        $bytes = 512;
        foreach ($value as $item) {
            $bytes += self::renderBytes($item);
            if ($bytes > 536_870_912) {
                throw new InvalidArgumentException('Metric answer too large. Reduce --limit.');
            }
        }

        return $bytes;
    }
}
