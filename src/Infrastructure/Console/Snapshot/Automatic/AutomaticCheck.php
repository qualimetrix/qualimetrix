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
    private ?string $published = null;

    public function __construct(
        public readonly SnapshotInputs $inputs,
        private readonly ?CaptureInvocation $capture,
        private readonly AssignmentRecordsInterface $assignments,
        private readonly ErrorStream $diagnostics,
    ) {}

    public function close(): void
    {
        $this->capture?->close();
    }

    /**
     * @param Closure(): ?int $signal
     * @param Closure(Closure(): void): void $cleanup
     * @param Closure(): AnalysisResult $ordinary
     */
    public function analyze(
        RunConfiguration $run,
        MetricRequirement $requirement,
        Closure $signal,
        Closure $cleanup,
        OutputInterface $output,
        Closure $ordinary,
    ): AnalysisResult {
        $cancel = static function () use ($signal): void {
            if ($signal() !== null) {
                throw new CancelledException();
            }
        };
        $cancel();
        if (!$this->inputs->requested) {
            return $ordinary();
        }
        $recording = null;
        try {
            $recording = $this->begin();
            $cancel();
            $result = $recording === null ? null : $this->record($recording, $run, $requirement, $cancel);
        } finally {
            $this->finish($recording, $signal, $cleanup, $output);
        }
        $cancel();
        if ($this->published !== null) {
            $this->diagnostics->writeSeparate($output, 'Snapshot: ' . $this->published);
        }
        if ($this->warning !== null) {
            $this->diagnostics->write($output, '<comment>Warning: Automatic snapshot ' . $this->warning . '.</comment>');
        }

        if ($result !== null) {
            return $result;
        }
        $cancel();

        return $ordinary();
    }

    /**
     * @param Closure(): ?int $signal
     * @param Closure(Closure(): void): void $cleanup
     */
    private function finish(?Recording $recording, Closure $signal, Closure $cleanup, OutputInterface $output): void
    {
        $cleanupWarning = null;
        try {
            if ($recording !== null) {
                $cleanup($recording->discard(...));
            }
        } catch (RuntimeException) {
            $cleanupWarning = 'cleanup failed';
            $this->warning ??= $cleanupWarning;
        } finally {
            $this->close();
            if ($recording !== null && $signal() !== null) {
                $this->published = null;
                $this->warning = null;
                $this->interrupted($output, $recording, $cleanupWarning);
            }
        }
    }

    private function interrupted(OutputInterface $output, Recording $recording, ?string $cleanupWarning): void
    {
        $warning = match ($recording->publicationState()) {
            'committed' => $recording->candidate . ' published; check interrupted',
            'attempting' => self::publicationWarning($recording),
            'pending' => null,
        };
        $warning = implode('; ', array_filter([$warning, $cleanupWarning], \is_string(...)));
        if ($warning !== '') {
            $this->diagnostics->writer($output)->writeln(
                '<comment>Warning: Automatic snapshot ' . $warning . '.</comment>',
                OutputInterface::VERBOSITY_QUIET,
            );
        }
    }

    private function begin(): ?Recording
    {
        if ($this->inputs->files === null || $this->capture === null) {
            $this->warning = $this->inputs->files === null ? 'storage unavailable' : 'observation unavailable';

            return null;
        }
        try {
            return new Recording($this->inputs->files, SnapshotSession::build(), $this->assignments, SnapshotSession::limits());
        } catch (CancelledException $cancelled) {
            throw $cancelled;
        } catch (Exception) {
            $this->warning = 'storage unavailable';

            return null;
        }
    }

    /** @param Closure(): void $cancel */
    private function record(Recording $recording, RunConfiguration $run, MetricRequirement $requirement, Closure $cancel): ?AnalysisResult
    {
        $capture = $this->capture ?? throw new LogicException('Snapshot recording requires an active observation.');
        $pair = $capture->analyze($run, $requirement, $recording);
        if ($pair instanceof CaptureRefusal) {
            $this->warning = 'capture refused before analysis';

            return null;
        }
        [$result, $observation] = $pair;
        if ($observation instanceof CaptureRefusal) {
            $this->warning = 'capture refused: ' . $observation->describe();

            return $result;
        }
        try {
            $capture->deliver($recording, $cancel);
            $this->published = $recording->publishAutomatic($observation, $cancel);
            if ($recording->maintenanceWarning !== null) {
                $this->warning = 'published; history maintenance incomplete';
            }
        } catch (CancelledException $cancelled) {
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
