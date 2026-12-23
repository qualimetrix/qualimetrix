<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use Closure;
use Composer\InstalledVersions;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterFreshness;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\CurrentSnapshot;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\Recording;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Core\Version;
use Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard;
use Qualimetrix\Infrastructure\Console\Refusal\ReachFailure;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * @qmx-threshold coupling.cbo 23 -- One session chooses between the held offline read and live preflight without a second analysis.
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
     * @param (Closure(): (Closure(): ?int))|null $claim Returns the claim owner's signal reader.
     */
    public function create(ProjectFilesInterface $files, InputInterface $input, OutputInterface $output, Closure $protectInputs, ?string $pin, ?RosterFreshness $mode = null, ?Closure $claim = null): SnapshotSelection
    {
        $invocation = $this->analysis->open($input, self::limits()) ?? throw new RuntimeException('Cannot start snapshot capture.');
        try {
            $prepared = $this->preflight->resolve($input, $output, protectInputs: $protectInputs);
            $signal = $claim?->__invoke();
            $reason = null;
            if ($mode !== null) {
                $run = $prepared->runConfiguration;
                $scope = $invocation->requestedScope($run) ?? throw new RuntimeException('Cannot determine the requested snapshot scope.');
                $latest = $this->current->select($files, self::build(), self::limits(), $run, $scope, $mode, $this->analysis->protectInstallation());
                if ($latest instanceof SnapshotSelection) {
                    return $latest;
                }
                if ($input->getOption('no-refresh') === true) {
                    throw new RuntimeException('No fresh snapshot: ' . $latest . '.');
                }
                $reason = $latest;
            }
            return $this->record($files, static function (Recording $recording, Closure $checkCancellation) use ($invocation, $prepared, $pin, $reason): SnapshotSelection {
                try {
                    $pair = $invocation->analyze($prepared->runConfiguration, MetricRequirement::Required, $recording->sources(...));
                } catch (ReachLimit $failure) {
                    if ($reason !== null) {
                        throw new SnapshotFailure(ReachFailure::analysis($failure), previous: $failure);
                    }
                    throw $failure;
                } catch (RuntimeException $error) {
                    // A bare pipeline exception is an internal failure, not a storage refusal.
                    if ($error::class === RuntimeException::class) {
                        throw new LogicException($error->getMessage(), previous: $error);
                    }
                    throw $error;
                }
                $observation = $pair instanceof CaptureRefusal ? $pair : $pair[1];
                unset($pair);
                if ($observation instanceof CaptureRefusal) {
                    throw new RuntimeException('Snapshot capture refused: ' . $observation->name . '.');
                }

                return $reason === null ? $recording->publish($observation, $pin, $checkCancellation)
                    : $recording->refresh($observation, $reason, $checkCancellation);
            }, $signal);
        } finally {
            $invocation->close();
        }
    }

    /**
     * @param Closure(Recording, Closure(): void): SnapshotSelection $capture
     * @param (Closure(): ?int)|null $signal
     */
    private function record(ProjectFilesInterface $files, Closure $capture, ?Closure $signal): SnapshotSelection
    {
        $recording = $cleanup = null;
        $guard = $signal === null ? StagedSignalGuard::start() : null;
        $signal ??= static fn(): ?int => $guard?->interruptedSignal();
        try {
            $recording = new Recording($files, self::build(), $this->assignments);

            $result = $capture($recording, static fn() => SnapshotFailure::checkCancellation($signal()));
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

        return SnapshotFailure::finish($recording, $result, $cleanup, $signal());
    }

    /**
     * @param Closure(Closure): void $protectInputs
     * @param (Closure(): (Closure(): ?int))|null $claim
     */
    public function resolve(ProjectFilesInterface $files, InputInterface $input, OutputInterface $output, Closure $protectInputs, ?string $id, ?Closure $claim = null): SnapshotSelection
    {
        if ($id === null) {
            $mode = $input->getOption('verify') === true ? RosterFreshness::Verify : RosterFreshness::Fast;

            return $this->create($files, $input, $output, $protectInputs, null, $mode, $claim);
        }
        try {
            $selection = $this->current->fixed($files, $id, self::build(), self::limits());
        } catch (RuntimeException $failure) {
            throw new SnapshotFailure($failure->getMessage(), previous: $failure);
        }
        $claim?->__invoke();

        return $selection;
    }

    /** @return array<string,mixed> */
    public function compare(ProjectFilesInterface $files, string $left, string $right, int $limit): array
    {
        return $this->current->compare($files, $left, $right, self::build(), self::limits(), $limit);
    }

    public static function limits(): InstallLimits
    {
        return new InstallLimits(100_000_000, 8_589_934_592, 16_777_216);
    }

    public static function build(): string
    {
        $parts = ['snapshot-v2', Version::get(), \PHP_VERSION, \PCRE_VERSION, (string) \ini_get('short_open_tag')];
        $limits = self::limits();
        $parts[] = [$limits->maxEntries, $limits->maxBytes, $limits->maxFileBytes];
        foreach (['qualimetrix/qualimetrix', 'nikic/php-parser'] as $package) {
            $parts[] = InstalledVersions::isInstalled($package) ? InstalledVersions::getReference($package) : null;
        }

        return hash('sha256', json_encode($parts, \JSON_THROW_ON_ERROR));
    }
}
