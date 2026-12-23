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
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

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
     * @param (Closure(Closure): void)|null $protectInputs
     *
     * @return Summary
     */
    public function create(ProjectFilesInterface $files, InputInterface $input, OutputInterface $output, ?Closure $protectInputs = null): array
    {
        $invocation = $this->analysis->open($input, self::limits()) ?? throw new RuntimeException('Cannot start snapshot capture.');
        try {
            $prepared = $this->preflight->resolve($input, $output, protectInputs: $protectInputs);
            $recording = new Recording($files, self::build(), $this->assignments);
            try {
                $pair = $invocation->analyze($prepared->runConfiguration, MetricRequirement::Required, $recording->sources(...));
                $observation = $pair instanceof CaptureRefusal ? $pair : $pair[1];
                unset($pair);
                if ($observation instanceof CaptureRefusal) {
                    throw new RuntimeException('Snapshot capture refused: ' . $observation->name . '.');
                }
                $guard = StagedSignalGuard::start();
                try {
                    $id = $recording->publish($observation, CommandLineSpelling::option($input, 'pin'), static fn() => $guard?->assertNotInterrupted());
                } finally {
                    $guard?->close();
                }
            } catch (RuntimeException $error) {
                if ($recording->candidate !== null) {
                    throw new RuntimeException('Could not confirm snapshot ' . $recording->candidate . '.', previous: $error);
                }
                throw $error;
            } finally {
                $recording->discard();
            }
        } finally {
            $invocation->close();
        }
        unset($observation);
        $summary = SnapshotSummary::fixed($files, $id, self::build(), self::limits(), $this->assignments);
        $summary['status'] = 'created';

        return $summary;
    }

    /** @return Summary */
    public function show(ProjectFilesInterface $files, string $id): array
    {
        return SnapshotSummary::fixed($files, $id, self::build(), self::limits(), $this->assignments);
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
