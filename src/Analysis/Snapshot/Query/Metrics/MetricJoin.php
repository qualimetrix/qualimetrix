<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use Qualimetrix\Analysis\Snapshot\Query\Graph\Grouping;
use Qualimetrix\Analysis\Snapshot\Query\Graph\QuestionNames;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\ConsumerTargets;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\JoinPopulation;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\MarkedSources;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\SiteCounts;

/** Direct occurrences are counted before any metric or display filter. */
final readonly class MetricJoin
{
    private ConsumerTargets|MarkedSources $ranking;
    private SiteCounts $counts;
    private bool $provisional;

    /** @param Closure(int):void $checkpoint */
    public function __construct(
        LoadedSnapshot $loaded,
        private string $mode,
        private string $view,
        int $limit,
        Closure $checkpoint,
    ) {
        if ($limit < 1 || !\in_array($mode, ['consumers', 'marked'], true)) {
            throw new InvalidArgumentException('Invalid metric join or limit.');
        }
        $checkpoint(4096);
        $graph = $loaded->graph;
        $facts = $loaded->assignments;
        $names = new QuestionNames($graph->input->canonicalByFold, $graph->statusByFold, $limit);
        $grouping = Grouping::resolve($facts, $names, 'view:' . $view);
        $this->provisional = $facts->metadata($view)['provisional'];
        $population = new JoinPopulation($graph, $facts, $view, $checkpoint);
        $this->counts = new SiteCounts($mode);
        $this->ranking = $mode === 'consumers'
            ? new ConsumerTargets($limit, $checkpoint)
            : new MarkedSources($graph, $population, $this->marks($loaded, $grouping, $checkpoint), $limit, $checkpoint);
        foreach ($graph->input->dependencies as $ordinal => $edge) {
            $checkpoint(4096);
            $source = $population->canonical($edge->sourceLogical()->toString());
            $target = $population->canonical($edge->targetLogical()->toString());
            $reason = $this->counts->exclusion($population, $source, $target);
            $this->counts->record($this->ranking instanceof ConsumerTargets
                ? $this->ranking->observe($population, $source, $target, $reason)
                : $this->ranking->observe($ordinal, $source, $target, $reason));
        }
    }

    /**
     * The saved policy is already resident. Reserve for the additional pair and kind indexes.
     *
     * @param Closure(int):void $checkpoint
     *
     * @return callable(string,string,string):bool
     */
    private function marks(LoadedSnapshot $loaded, Grouping $grouping, Closure $checkpoint): callable
    {
        $bytes = 4096;
        foreach ($loaded->assignments->policy($this->view)['allow'] as $entry) {
            foreach ($entry['targets'] as $target) {
                if ($target['allowCycle'] === true) {
                    $bytes += 1024 + 128 * \count($target['relations'] ?? []);
                }
            }
        }
        $checkpoint($bytes);

        return $grouping->returnMarks();
    }

    public function countFor(string $subject): int
    {
        return $this->ranking->countFor($subject);
    }

    /** @return array<string,mixed> */
    public function preview(string $subject): array
    {
        return $this->ranking->preview($subject);
    }

    /**
     * @param array<string,true> $eligible
     * @param array<string,true> $missing
     *
     * @return array<string,mixed>
     */
    public function summary(array $eligible, array $missing): array
    {
        return [
            'mode' => $this->mode,
            'view' => $this->view,
            'provisional' => $this->provisional,
        ] + $this->counts->summary() + $this->ranking->summary($eligible, $missing);
    }
}
