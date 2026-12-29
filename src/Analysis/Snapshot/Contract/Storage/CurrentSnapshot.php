<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface as Discovery;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterFreshness;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureScope;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallObservationInterface;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use Qualimetrix\Analysis\Snapshot\Format\ObservationReader;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Format\ScopeRecord;
use Qualimetrix\Analysis\Snapshot\Query\Diff\SnapshotDiff;
use Qualimetrix\Analysis\Snapshot\Query\MetricQuestions;
use RuntimeException;
use UnexpectedValueException;

/**
 * Select once. Operational failures must never trigger a replacement analysis.
 *
 * @qmx-threshold coupling.instability 0.875001 -- One decision combines discovery, closed evidence, live Composer inputs and held-file selection.
 */
final readonly class CurrentSnapshot
{
    public function __construct(
        private Discovery $discovery,
        private InstallObservationInterface $installation,
        private AssignmentRecordsInterface $assignments,
    ) {}

    public static function validId(string $id): bool
    {
        return Publication::validId($id);
    }

    public function fixed(ProjectFilesInterface $files, string $id, string $build, InstallLimits $limits): SnapshotSelection
    {
        if (!Publication::validId($id)) {
            throw new UnexpectedValueException('Invalid snapshot ID.');
        }
        $session = ($files->hold($id))($build);
        try {
            $stored = (new ObservationReader($limits, $build, $this->assignments))->stored($session, $files->projectKey(), $id);

            return new SnapshotSelection($stored->summary, $stored);
        } finally {
            if (!isset($stored)) {
                $session->release();
            }
        }
    }

    public function validate(ProjectFilesInterface $files, string $id, string $build, InstallLimits $limits): ValidationSummary
    {
        $snapshot = (new ObservationReader($limits, $build, $this->assignments))->fixed($files, $id);

        return ValidationSummary::verified($snapshot);
    }

    /** @return array<string,mixed> */
    public function compare(ProjectFilesInterface $files, string $left, string $right, string $build, InstallLimits $limits, int $limit): array
    {
        $reader = new ObservationReader($limits, $build, $this->assignments);
        [$first, $second] = $files->holdPair($left, $right);
        try {
            $before = $first($build);
            $after = $second($build);

            return SnapshotDiff::compare(
                SnapshotDiff::operand($reader->stored($before, $files->projectKey(), $left)->graph())->admitted(),
                SnapshotDiff::operand($reader->stored($after, $files->projectKey(), $right)->graph())->admitted(),
                $limit,
                $before->checkpoint(...),
            );
        } finally {
            if (isset($before)) {
                $before->release();
            }
            if (isset($after)) {
                $after->release();
            }
        }
    }

    /** @return array<string,mixed> */
    public function metricShow(ProjectFilesInterface $files, string $id, string $build, InstallLimits $limits, string $subject, int $limit): array
    {
        return $this->metrics($files, $id, $build, $limits, MetricQuestions::show($subject, $limit));
    }

    /**
     * @param array{key:string, level:string, minimum:?string, consumers:?string, marked:?string} $criteria
     *
     * @return array<string,mixed>
     */
    public function metricRank(ProjectFilesInterface $files, string $id, string $build, InstallLimits $limits, array $criteria, int $limit): array
    {
        return $this->metrics($files, $id, $build, $limits, MetricQuestions::rank($criteria, $limit));
    }

    /** @return array<string,mixed> */
    private function metrics(ProjectFilesInterface $files, string $id, string $build, InstallLimits $limits, MetricQuestions $question): array
    {
        if (!self::validId($id)) {
            throw new UnexpectedValueException('Invalid snapshot ID.');
        }
        $session = ($files->hold($id))($build);
        try {
            $stored = (new ObservationReader($limits, $build, $this->assignments))->stored($session, $files->projectKey(), $id);

            return $stored->metrics($limits, fn($show, $rank) => $question->answer($show, $rank, $stored, $session->checkpoint(...)));
        } finally {
            $session->release();
        }
    }

    /**
     * Select a validated observation or give one bounded refresh reason.
     *
     * @param Closure(int, int): void $protect Register the device and inode of each live installation input.
     */
    public function select(
        ProjectFilesInterface $files,
        string $build,
        InstallLimits $limits,
        RunConfiguration $run,
        CaptureScope $scope,
        RosterFreshness $mode,
        Closure $protect,
    ): SnapshotSelection|string {
        $record = ScopeRecord::encode($scope);
        $latest = $files->latest(ScopeRecord::key($record), $build);
        if (\is_string($latest)) {
            return $latest;
        }
        [$id, $input] = $latest;
        try {
            try {
                $session = $input($build);
                $stored = (new ObservationReader($limits, $build, $this->assignments))->stored($session, $files->projectKey(), $id);
                $snapshot = $stored->admit();
            } catch (UnexpectedValueException) {
                return 'corrupt';
            }
            $reason = $this->stale($snapshot, $record, $mode, $run, $limits, $protect);
            if ($reason !== null) {
                return $reason;
            }
            $summary = $stored->summary;
            $summary['status'] = 'fresh';
            $selection = new SnapshotSelection($summary, $snapshot);

            return $selection;
        } finally {
            if (isset($session) && !isset($selection)) {
                $session->release();
            }
        }
    }

    /**
     * @param list<mixed> $record
     * @param Closure(int, int): void $protect
     */
    private function stale(LoadedSnapshot $snapshot, array $record, RosterFreshness $mode, RunConfiguration $run, InstallLimits $limits, Closure $protect): ?string
    {
        if ($snapshot->scope !== $record) {
            return 'scope';
        }
        $result = $mode->compare($run, $this->discovery, $snapshot->roster, $limits->maxEntries, $limits->maxBytes);
        if ($result['status'] === 'indeterminate') {
            throw new RuntimeException('Cannot verify current sources: ' . $result['reason'] . '.');
        }
        if ($result['status'] === 'stale') {
            return self::change($result['reason'], $result['path']);
        }

        if (!$this->installationMatches($run, $snapshot, $limits, $protect)) {
            return 'installation';
        }
        return null;
    }

    private static function change(?string $reason, ?string $example): string
    {
        $reason ??= 'sources';

        return $example === null ? $reason : $reason . ': ' . str_replace('%2F', '/', rawurlencode($example));
    }

    private function installationMatches(RunConfiguration $run, LoadedSnapshot $snapshot, InstallLimits $limits, Closure $protect): bool
    {
        $paths = [];
        foreach ($run->paths as $path) {
            $paths[] = $path->value();
        }

        return $this->installation->matches(
            $run->projectRoot->value(),
            $paths,
            $snapshot->install,
            $snapshot->graph->input->lookups,
            $limits,
            $protect,
        ) ?? throw new RuntimeException('Cannot verify the current Composer installation.');
    }
}
