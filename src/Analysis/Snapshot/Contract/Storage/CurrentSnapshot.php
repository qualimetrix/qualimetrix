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
use Qualimetrix\Analysis\Snapshot\Format\ScopeRecord;
use Qualimetrix\Analysis\Snapshot\Format\SnapshotSummary;
use Qualimetrix\Analysis\Snapshot\Query\Diff\SnapshotDiff;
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

    public function fixed(ProjectFilesInterface $files, string $id, string $build, InstallLimits $limits): SnapshotSelection
    {
        $snapshot = (new ObservationReader($limits, $build, $this->assignments))->fixed($files, $id);

        return new SnapshotSelection(SnapshotSummary::describe($snapshot->publication, $snapshot), $snapshot);
    }

    /** @return array<string,mixed> */
    public function compare(ProjectFilesInterface $files, string $left, string $right, string $build, InstallLimits $limits, int $limit): array
    {
        $reader = new ObservationReader($limits, $build, $this->assignments);
        [$first, $second] = $files->readPair($left, $right);

        return SnapshotDiff::compare($reader->held($files, $left, $first), $reader->held($files, $right, $second), $limit);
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
            $snapshot = (new ObservationReader($limits, $build, $this->assignments))->held($files, $id, $input);
        } catch (UnexpectedValueException) {
            return 'corrupt';
        }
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
        $summary = SnapshotSummary::describe($snapshot->publication, $snapshot);
        $summary['status'] = 'fresh';

        return new SnapshotSelection($summary, $snapshot);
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
