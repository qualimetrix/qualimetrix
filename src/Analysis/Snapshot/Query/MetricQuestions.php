<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use Qualimetrix\Analysis\Snapshot\Format\StoredSnapshot;
use Qualimetrix\Analysis\Snapshot\Query\Graph\QuestionNames;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\MetricJoin;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\MetricRanking;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\RankCriteria;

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
        $stored->reserveMetricAnswer(self::renderBytes($answer));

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
            throw new InvalidArgumentException('Unknown architecture view. Use snapshot:show ID with the same snapshot ID and cache directory to list saved views.');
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
            $join = $this->join($stored, $criteria->mode, $criteria->view, $checkpoint);
        }
        $ranking = new MetricRanking($criteria, $this->limit, $checkpoint, $join);
        $rows = $data['rows'];
        unset($data['rows']);

        return $data + $ranking->answer($rows);
    }

    /** @param Closure(int):void $checkpoint */
    private function join(StoredSnapshot $stored, string $mode, string $view, Closure $checkpoint): MetricJoin
    {
        $loaded = $stored->graph();
        $input = $loaded->graph->input;
        $projection = $stored->joinView($view);
        $checkpoint(4096 + 32 * \count($input->canonicalByFold));

        return new MetricJoin($projection + [
            'dependencies' => $input->dependencies,
            'declarations' => $input->declarations,
            'names' => new QuestionNames($input->canonicalByFold, $loaded->graph->statusByFold, $this->limit),
        ], $mode, $view, $this->limit, $checkpoint);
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
            if ($bytes > StoredSnapshot::MAX_METRIC_ANSWER_BYTES) {
                return $bytes;
            }
        }

        return $bytes;
    }
}
