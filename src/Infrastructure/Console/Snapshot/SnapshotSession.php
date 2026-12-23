<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use Closure;
use Composer\InstalledVersions;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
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
 */
final readonly class SnapshotSession
{
    public function __construct(
        private SnapshotAnalysis $analysis,
        private AnalysisPreflight $preflight,
        private AssignmentRecordsInterface $assignments,
    ) {}

    /**
     * @param Closure(Closure): void $protectInputs
     *
     * @return Summary
     */
    public function create(ProjectFilesInterface $files, InputInterface $input, OutputInterface $output, Closure $protectInputs, ?string $pin): array
    {
        $invocation = $this->analysis->open($input, self::limits()) ?? throw new RuntimeException('Cannot start snapshot capture.');
        try {
            $prepared = $this->preflight->resolve($input, $output, protectInputs: $protectInputs);
            $id = $this->record($files, static function (Recording $recording, Closure $checkCancellation) use ($invocation, $prepared, $pin): string {
                $pair = $invocation->analyze($prepared->runConfiguration, MetricRequirement::Required, $recording->sources(...));
                $observation = $pair instanceof CaptureRefusal ? $pair : $pair[1];
                unset($pair);
                if ($observation instanceof CaptureRefusal) {
                    throw new RuntimeException('Snapshot capture refused: ' . $observation->name . '.');
                }

                return $recording->publish($observation, $pin, $checkCancellation);
            });
        } finally {
            $invocation->close();
        }
        try {
            $summary = SnapshotSummary::fixed($files, $id, self::build(), self::limits(), $this->assignments);
        } catch (RuntimeException $failure) {
            throw new SnapshotFailure('Snapshot ' . $id . ' was published. ' . $failure->getMessage(), previous: $failure);
        }
        $summary['status'] = 'created';

        return $summary;
    }

    /** @param Closure(Recording, Closure(): void): string $capture */
    private function record(ProjectFilesInterface $files, Closure $capture): string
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

    private static function limits(): InstallLimits
    {
        return new InstallLimits(100_000_000, 8_589_934_592, 16_777_216);
    }

    private static function build(): string
    {
        $parts = ['snapshot-v1', Version::get(), \PHP_VERSION, \PCRE_VERSION, (string) \ini_get('short_open_tag')];
        foreach (['qualimetrix/qualimetrix', 'nikic/php-parser'] as $package) {
            $parts[] = InstalledVersions::isInstalled($package) ? InstalledVersions::getReference($package) : null;
        }

        return hash('sha256', json_encode($parts, \JSON_THROW_ON_ERROR));
    }
}
