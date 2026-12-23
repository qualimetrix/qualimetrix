<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Automatic;

use Amp\CancelledException;
use Closure;
use Exception;
use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\Recording;
use Qualimetrix\Infrastructure\Console\Snapshot\CaptureInvocation;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotSession;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * One check. Only a refusal before discovery permits ordinary fallback.
 *
 * @qmx-threshold coupling.instability 0.857143 -- This adapter joins publication and cancellation to one ordinary check result.
 */
final class AutomaticCheck
{
    private ?string $warning = null;

    public function __construct(
        public readonly SnapshotInputs $inputs,
        private readonly ?CaptureInvocation $capture,
        private readonly AssignmentRecordsInterface $assignments,
        private readonly ErrorStream $diagnostics,
        private readonly bool $eligible,
    ) {}

    public function close(): void
    {
        $this->capture?->close();
    }

    /**
     * @param Closure(): ?int $signal
     * @param Closure(): AnalysisResult $ordinary
     */
    public function analyze(RunConfiguration $run, MetricRequirement $requirement, Closure $signal, OutputInterface $output, Closure $ordinary): AnalysisResult
    {
        if (!$this->eligible) {
            return $ordinary();
        }
        $recording = null;
        try {
            $recording = $this->begin();
            $result = $recording === null ? null : $this->record($recording, $run, $requirement, $signal, $output);
        } finally {
            try {
                $recording?->discard();
            } catch (RuntimeException) {
                $this->warning ??= 'cleanup failed';
            } finally {
                $this->close();
            }
        }
        if ($this->warning !== null) {
            $this->warn($output, $this->warning);
        }

        return $result ?? $ordinary();
    }

    private function warn(OutputInterface $output, string $warning): void
    {
        $this->diagnostics->write($output, '<comment>Warning: Automatic snapshot ' . $warning . '.</comment>');
    }

    private function begin(): ?Recording
    {
        if ($this->inputs->files === null || $this->capture === null) {
            $this->warning = $this->inputs->files === null ? 'storage unavailable' : 'observation unavailable';

            return null;
        }
        try {
            return new Recording($this->inputs->files, SnapshotSession::build(), $this->assignments);
        } catch (Exception) {
            $this->warning = 'storage unavailable';

            return null;
        }
    }

    /** @param Closure(): ?int $signal */
    private function record(Recording $recording, RunConfiguration $run, MetricRequirement $requirement, Closure $signal, OutputInterface $output): ?AnalysisResult
    {
        $capture = $this->capture ?? throw new LogicException('Snapshot recording requires an active observation.');
        $pair = $capture->analyze($run, $requirement, $recording->sources(...));
        if ($pair instanceof CaptureRefusal) {
            $this->warning = 'capture refused before analysis';

            return null;
        }
        [$result, $observation] = $pair;
        if ($observation instanceof CaptureRefusal) {
            $this->warning = 'capture refused: ' . $observation->name;

            return $result;
        }
        try {
            $recording->publishAutomatic($observation, static function () use ($signal): void {
                if ($signal() !== null) {
                    throw new CancelledException();
                }
            });
            if ($recording->maintenanceWarning !== null) {
                $this->warning = 'published; history maintenance incomplete';
            }
        } catch (CancelledException $cancelled) {
            if ($recording->publicationState() !== 'pending') {
                $this->warn($output, self::publicationWarning($recording));
            }

            throw $cancelled;
        } catch (Exception) {
            $this->warning = self::publicationWarning($recording);
        }

        return $result;
    }

    private static function publicationWarning(Recording $recording): string
    {
        return match ($recording->publicationState()) {
            'attempting' => 'publication uncertain for ' . $recording->candidate,
            'committed' => $recording->candidate . ' published; cleanup failed',
            'pending' => 'publication failed',
        };
    }
}
