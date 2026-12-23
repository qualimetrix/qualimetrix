<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use Closure;
use Composer\InstalledVersions;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterFreshness;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\CurrentSnapshot;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\Recording;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSummary;
use Qualimetrix\Core\Version;
use Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * @phpstan-import-type Summary from SnapshotSummary
 *
 * @qmx-threshold coupling.instability 0.882353 -- This delivery adapter coordinates the real preflight and the separate fixed read path.
 * @qmx-threshold coupling.cbo 22 -- One session chooses between the held offline read and live preflight without a second analysis.
 */
final readonly class SnapshotSession
{
    public function __construct(
        private SnapshotAnalysis $analysis,
        private AnalysisPreflight $preflight,
        private AssignmentRecordsInterface $assignments,
        private CurrentSnapshot $current,
    ) {}

    /**
     * @param Closure(Closure): void $protectInputs
     *
     * @return Summary
     */
    public function create(ProjectFilesInterface $files, InputInterface $input, OutputInterface $output, Closure $protectInputs, ?string $pin, ?RosterFreshness $mode = null): array
    {
        $invocation = $this->analysis->open($input, self::limits()) ?? throw new RuntimeException('Cannot start snapshot capture.');
        try {
            $prepared = $this->preflight->resolve($input, $output, protectInputs: $protectInputs);
            $reason = null;
            if ($mode !== null) {
                $run = $prepared->runConfiguration;
                $scope = $invocation->requestedScope($run) ?? throw new RuntimeException('Cannot determine the requested snapshot scope.');
                $latest = $this->current->select($files, self::build(), self::limits(), $run, $scope, $mode);
                if (\is_array($latest)) {
                    return $latest;
                }
                if ($input->getOption('no-refresh') === true) {
                    throw new RuntimeException('No fresh snapshot: ' . $latest . '.');
                }
                $reason = $latest;
            }
            return $this->record($files, static function (Recording $recording, Closure $checkCancellation) use ($invocation, $prepared, $pin, $reason): array {
                $pair = $invocation->analyze($prepared->runConfiguration, MetricRequirement::Required, $recording->sources(...));
                $observation = $pair instanceof CaptureRefusal ? $pair : $pair[1];
                unset($pair);
                if ($observation instanceof CaptureRefusal) {
                    throw new RuntimeException('Snapshot capture refused: ' . $observation->name . '.');
                }

                return $reason === null ? $recording->publish($observation, $pin, $checkCancellation)
                    : $recording->refresh($observation, $reason, $checkCancellation);
            });
        } finally {
            $invocation->close();
        }
    }

    /**
     * @param Closure(Recording, Closure(): void): Summary $capture
     *
     * @return Summary
     */
    private function record(ProjectFilesInterface $files, Closure $capture): array
    {
        $recording = $cleanup = null;
        $guard = StagedSignalGuard::start();
        try {
            $recording = new Recording($files, self::build(), $this->assignments);

            $result = $capture($recording, static fn() => $guard?->assertNotInterrupted());
        } catch (Throwable $failure) {
            $result = $failure;
        } finally {
            try {
                $guard?->beginCleanup();
                $recording?->discard();
            } catch (Throwable $failure) {
                $cleanup = $failure;
            } finally {
                $guard?->close();
            }
        }

        return SnapshotFailure::finish($recording, $result, $cleanup, $guard?->interruptedSignal());
    }

    /** @return Summary */
    public function show(ProjectFilesInterface $files, string $id): array
    {
        try {
            return SnapshotSummary::fixed($files, $id, self::build(), self::limits(), $this->assignments);
        } catch (RuntimeException $failure) {
            throw new SnapshotFailure($failure->getMessage(), previous: $failure);
        }
    }

    public static function limits(): InstallLimits
    {
        return new InstallLimits(100_000_000, 8_589_934_592, 16_777_216);
    }

    public static function build(): string
    {
        $parts = ['snapshot-v1', Version::get(), \PHP_VERSION, \PCRE_VERSION, (string) \ini_get('short_open_tag')];
        $limits = self::limits();
        $parts[] = [$limits->maxEntries, $limits->maxBytes, $limits->maxFileBytes];
        foreach (['qualimetrix/qualimetrix', 'nikic/php-parser'] as $package) {
            $parts[] = InstalledVersions::isInstalled($package) ? InstalledVersions::getReference($package) : null;
        }

        return hash('sha256', json_encode($parts, \JSON_THROW_ON_ERROR));
    }
}
