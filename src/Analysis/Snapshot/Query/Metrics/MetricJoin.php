<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\ConsumerTargets;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\JoinPopulation;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\MarkedSources;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\OccurrenceRanking;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\SiteCounts;

/**
 * Direct occurrences are counted before any metric or display filter.
 * The caller resolves the exact view and supplies its groupings and marks.
 *
 * @phpstan-import-type JoinInput from JoinPopulation
 */
final readonly class MetricJoin
{
    private OccurrenceRanking $ranking;
    private SiteCounts $counts;
    private bool $provisional;

    /**
     * @param JoinInput $input
     * @param Closure(int):void $checkpoint
     */
    public function __construct(
        array $input,
        private string $mode,
        private string $view,
        int $limit,
        Closure $checkpoint,
    ) {
        if ($limit < 1 || !\in_array($mode, ['consumers', 'marked'], true)) {
            throw new InvalidArgumentException('Invalid metric join or limit.');
        }
        $checkpoint(4096);
        $this->provisional = $input['provisional'];
        $population = new JoinPopulation($input, $checkpoint);
        $this->counts = new SiteCounts($mode);
        $this->ranking = $mode === 'consumers'
            ? new ConsumerTargets($population, $limit, $checkpoint)
            : new MarkedSources(
                $input['dependencies'],
                $population,
                $input['marks'] ?? throw new InvalidArgumentException('Missing metric join marks.'),
                $limit,
                $checkpoint,
            );
        foreach ($input['dependencies'] as $ordinal => $edge) {
            $checkpoint(4096);
            $source = $population->names->endpoint($edge->sourceLogical()->toString());
            $target = $population->names->endpoint($edge->targetLogical()->toString());
            $reason = $this->counts->exclusion($population, $source, $target);
            $this->counts->record($this->ranking->observe($ordinal, $source, $target, $reason));
        }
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
     * @param array<string,true> $nonfinite
     *
     * @return array<string,mixed>
     */
    public function summary(array $eligible, array $missing, array $nonfinite = []): array
    {
        return [
            'mode' => $this->mode,
            'view' => $this->view,
            'provisional' => $this->provisional,
        ] + $this->counts->summary() + $this->ranking->summary($eligible, $missing, $nonfinite);
    }
}
