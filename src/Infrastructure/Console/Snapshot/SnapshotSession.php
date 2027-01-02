<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use Closure;
use Composer\InstalledVersions;
use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterFreshness;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\CurrentSnapshot;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\FixedQuestions;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\Recording;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Core\Version;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * @phpstan-import-type Summary from SnapshotSelection
 *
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

    /** @return Closure(Closure(): void): (Closure(): void) */
    public function exhaustionHandler(): Closure
    {
        return $this->analysis->registerExhaustion;
    }

    /**
     * @param (Closure(): void)|null $claim
     */
    public function create(SnapshotRuntime $runtime, InputInterface $input, OutputInterface $output, ?string $pin, ?RosterFreshness $mode = null, ?Closure $claim = null): SnapshotSelection
    {
        return SnapshotFailure::acquiring(fn() => $this->live($runtime, $input, $output, $pin, $mode, $claim));
    }

    /** @param (Closure(): void)|null $claim */
    private function live(SnapshotRuntime $runtime, InputInterface $input, OutputInterface $output, ?string $pin, ?RosterFreshness $mode, ?Closure $claim): SnapshotSelection
    {
        try {
            $runtime->requireStorage();
        } catch (SnapshotFailure $failure) {
            // Preserve live input refusals and protect implicit inputs without opening capture.
            $this->preflight->resolve($input, $output, protectInputs: $runtime->protectInputs);
            throw $failure;
        }
        $invocation = $this->analysis->open($input, self::limits()) ?? throw new RuntimeException('Cannot start snapshot capture.');
        try {
            $prepared = $this->preflight->resolve($input, $output, protectInputs: $runtime->protectInputs);
            $claim?->__invoke();
            $reason = null;
            if ($mode !== null) {
                $run = $prepared->runConfiguration;
                $scope = $invocation->scope->requested($run) ?? throw new RuntimeException('Cannot determine the requested snapshot scope.');
                $latest = $this->current->select($runtime->files, self::build(), self::limits(), $run, $scope, $mode, $this->analysis->protectInstallation());
                if ($latest instanceof SnapshotSelection) {
                    return $latest;
                }
                if ($input->getOption('no-refresh') === true) {
                    throw new RuntimeException('No fresh snapshot: ' . $latest . '.');
                }
                $reason = $latest;
            }
            return $this->record(static function (Recording $recording, Closure $checkCancellation) use ($invocation, $prepared, $pin, $reason): SnapshotSelection {
                try {
                    $pair = $invocation->analyze($prepared->runConfiguration, MetricRequirement::Required, $recording);
                } catch (RuntimeException $error) {
                    // A bare pipeline exception is an internal failure, not a storage refusal.
                    if ($error::class === RuntimeException::class) {
                        throw new LogicException($error->getMessage(), previous: $error);
                    }
                    throw $error;
                }
                if ($pair instanceof CaptureRefusal || $pair[1] instanceof CaptureRefusal) {
                    $refusal = $pair instanceof CaptureRefusal ? $pair : $pair[1];
                    throw new RuntimeException('Snapshot capture refused: ' . $refusal->describe() . '.');
                }
                $observation = $pair[1];
                $invocation->deliver($recording, $checkCancellation);
                unset($pair);

                return $reason === null ? $recording->publish($observation, $pin, $checkCancellation)
                    : $recording->refresh($observation, $reason, $checkCancellation);
            }, $runtime);
        } finally {
            $invocation->close();
        }
    }

    /**
     * @param Closure(Recording, Closure(): void): SnapshotSelection $capture
     */
    private function record(Closure $capture, SnapshotRuntime $runtime): SnapshotSelection
    {
        $recording = null;
        $signal = $runtime->signal;
        $checkCancellation = static fn() => SnapshotFailure::checkCancellation($signal());
        return self::settle($runtime->beginCleanup, $signal, function () use (&$recording, $checkCancellation, $runtime, $capture): SnapshotSelection {
            // Stale selection cleanup may have consumed the first asynchronous exception.
            $checkCancellation();
            $recording = new Recording($runtime->files, self::build(), $this->assignments, self::limits());
            $checkCancellation();

            return $capture($recording, $checkCancellation);
        }, static function (SnapshotSelection|Throwable $result) use (&$recording, $signal): void {
            self::finishRecording($recording, $result, $signal);
        });
    }

    /** @param Closure(): ?int $signal */
    private static function finishRecording(?Recording $recording, SnapshotSelection|Throwable $result, Closure $signal): void
    {
        $cleanup = null;
        try {
            $recording?->discard();
        } catch (Throwable $failure) {
            $cleanup = $failure;
        }
        SnapshotFailure::finish($recording, $result, $cleanup, $signal());
    }

    /**
     * The first signal can interrupt entry to deferral. Once latched it cannot
     * throw again. Never repeat a discard or diagnostic that already started.
     *
     * @template T
     *
     * @param (Closure(Closure(): void): void)|null $defer
     * @param Closure(): ?int $signal
     * @param Closure(): T $action
     * @param Closure(T|Throwable): void $finish
     *
     * @return T
     */
    public static function settle(?Closure $defer, Closure $signal, Closure $action, Closure $finish): mixed
    {
        $started = false;
        try {
            try {
                $result = $action();
            } catch (Throwable $error) {
                $result = $error;
            }
            $once = static function () use (&$started, $finish, $result): void {
                $started = true;
                $finish($result);
            };
            if ($defer === null) {
                $once();
            } else {
                $defer($once);
            }
        } catch (Throwable $failure) {
            if (!$started && $signal() !== null) {
                $finish($result ?? $failure);
            }
            throw $failure;
        }

        return $result instanceof Throwable ? throw $result : $result;
    }

    /**
     * @param (Closure(): void)|null $claim
     */
    public function resolve(SnapshotRuntime $runtime, InputInterface $input, OutputInterface $output, ?string $id, ?Closure $claim = null): SnapshotSelection
    {
        if ($id === null) {
            $mode = $input->getOption('verify') === true ? RosterFreshness::Verify : RosterFreshness::Fast;

            return $this->create($runtime, $input, $output, null, $mode, $claim);
        }
        $runtime->requireStorage($id);
        $claim?->__invoke();

        return SnapshotFailure::acquiring(fn() => $this->current->fixed($runtime->files, $id, self::build(), self::limits()));
    }

    /**
     * @template T
     *
     * @param Closure(FixedQuestions|SnapshotSelection): T $read
     *
     * @return T
     */
    public function query(SnapshotRuntime $runtime, InputInterface $input, OutputInterface $output, ?string $id, Closure $read): mixed
    {
        return $id === null
            ? $read($this->resolve($runtime, $input, $output, null))
            : $this->questions($runtime, $id, $read);
    }

    /**
     * @template T
     *
     * @param Closure(FixedQuestions): T $read
     *
     * @return T
     */
    public function questions(SnapshotRuntime $runtime, string $id, Closure $read): mixed
    {
        $runtime->requireStorage($id);

        return SnapshotFailure::acquiring(fn() => $this->current->questions($runtime->files, $id, self::build(), self::limits(), $read));
    }

    /** @return Summary */
    public function validate(SnapshotRuntime $runtime, string $id): array
    {
        $runtime->requireStorage($id);
        $result = SnapshotFailure::acquiring(fn() => $this->current->validate($runtime->files, $id, self::build(), self::limits()));

        return $result->summary + ['build' => $result->build, 'compatible' => $result->compatible, 'valid' => $result->valid];
    }

    /** @return array<string,mixed> */
    public function compare(SnapshotRuntime $runtime, string $left, string $right, int $limit): array
    {
        $runtime->requireStorage($left, $right);

        return SnapshotFailure::acquiring(fn() => $this->current->compare($runtime->files, $left, $right, self::build(), self::limits(), $limit));
    }

    /** @return array<string,mixed> */
    public function metricShow(SnapshotRuntime $runtime, string $id, string $subject, int $limit): array
    {
        $runtime->requireStorage($id);

        return SnapshotFailure::acquiring(fn() => $this->current->metricShow($runtime->files, $id, self::build(), self::limits(), $subject, $limit));
    }

    /**
     * @param array{key:string, level:string, minimum:?string, consumers:?string, marked:?string} $criteria
     *
     * @return array<string,mixed>
     */
    public function metricRank(SnapshotRuntime $runtime, string $id, array $criteria, int $limit): array
    {
        $runtime->requireStorage($id);

        return SnapshotFailure::acquiring(fn() => $this->current->metricRank($runtime->files, $id, self::build(), self::limits(), $criteria, $limit));
    }

    public static function limits(): InstallLimits
    {
        return new InstallLimits(100_000_000, 8_589_934_592, 16_777_216);
    }

    public static function build(): string
    {
        $parts = ['snapshot-v7', Version::get(), \PHP_VERSION, \PCRE_VERSION, (string) \ini_get('short_open_tag')];
        $limits = self::limits();
        $parts[] = [$limits->maxEntries, $limits->maxBytes, $limits->maxFileBytes];
        foreach (['qualimetrix/qualimetrix', 'nikic/php-parser'] as $package) {
            $parts[] = InstalledVersions::isInstalled($package) ? InstalledVersions::getReference($package) : null;
        }

        return hash('sha256', json_encode($parts, \JSON_THROW_ON_ERROR));
    }
}
