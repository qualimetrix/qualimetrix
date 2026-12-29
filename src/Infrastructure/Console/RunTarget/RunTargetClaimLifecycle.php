<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Closure;
use LogicException;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Publication\ProcessStreams;
use Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard;
use Qualimetrix\Infrastructure\Console\Refusal\FileTargetRefusal;
use Qualimetrix\Infrastructure\Logging\Contract\LoggerFactoryInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Owns claimed targets and interruption cleanup for one console run.
 */
final class RunTargetClaimLifecycle
{
    private readonly ClaimedTargets $targets;

    private ?StagedSignalGuard $signals = null;
    private ?int $lastSignal = null;

    private ?Closure $removeExhaustion = null;
    private ?DocumentPublication $publication = null;
    private bool $released = false;
    private bool $logBlocked = false;

    public function __construct(private readonly LoggerFactoryInterface $loggerFactory, private readonly OutOfMemoryHint $memoryHint)
    {
        $this->targets = new ClaimedTargets();
    }

    public function beginSession(): void
    {
        $this->released = false;
        $this->logBlocked = false;
        $this->lastSignal = null;
    }

    /** @param array<string, ResolvedTarget> $judged */
    public function claim(array $judged, bool $hasStandardOutputReport): void
    {
        $this->released = false;
        $this->lastSignal = null;
        $this->removeExhaustion = $this->memoryHint->onExhaustion(
            $this->abandon(...),
            fn(): bool => $this->targets->outputAttempted(),
        );
        $this->signals = StagedSignalGuard::start();
        $this->signals?->activate();
        $this->targets->claim($judged);
        $this->targets->verify(TargetAccess::identities($judged), $hasStandardOutputReport ? ProcessStreams::identity(1) : null);
    }

    /** @param array<string, ResolvedTarget> $judged */
    public function enablePublication(array $judged, bool $hasStandardOutputReport, RunInputs $inputs): void
    {
        $this->attachLogTarget($inputs);
        $subjects = [];
        foreach ($judged as $option => $target) {
            $subjects[$option] = $target->spelling;
        }
        if ($hasStandardOutputReport) {
            $subjects['stdout'] = 'stdout';
        }
        $this->publication = new DocumentPublication(
            $subjects,
            $this->signals,
            $inputs,
            $this->targets,
        );
    }

    private function attachLogTarget(RunInputs $inputs): void
    {
        $log = $this->targets->log();
        if ($log === null) {
            return;
        }
        $identity = $log->identity();
        $files = $inputs->channels->protectedFiles;
        $this->loggerFactory->attachFileTarget($log, function () use ($files, $identity): bool {
            $this->logBlocked = $files->inputName($identity) !== null;

            return !$this->logBlocked;
        });
        $log->markAttached();
        $this->settle();
    }

    private function active(): DocumentPublication
    {
        return $this->publication ?? throw new LogicException('Publication requires a live claim in its owner process.');
    }

    /** @param iterable<string> $chunks */
    public function writeStandardOutput(OutputInterface $output, iterable $chunks): void
    {
        try {
            $this->active()->writeStandardOutput($output, $chunks);
        } catch (FileTargetFailure $failure) {
            throw FileTargetRefusal::forOption('--output', $failure);
        }
    }

    /** @param iterable<string> $chunks */
    public function writeChunks(string $subject, iterable $chunks): void
    {
        $target = $this->targets->document($subject);
        try {
            $this->active()->writeChunks($subject, $chunks, $target);
        } catch (FileTargetFailure $failure) {
            throw FileTargetRefusal::forOption($subject, $failure);
        }
    }

    public function settle(?Closure $secondary = null): void
    {
        try {
            $this->loggerFactory->settle();
        } catch (FileTargetFailure $failure) {
            $refusal = FileTargetRefusal::forOption('--log-file', $failure);
            if ($this->logBlocked && $secondary !== null) {
                $secondary($refusal);
                return;
            }
            throw $refusal;
        }
    }

    /** @param (Closure(): void)|null $operation */
    public function beginCleanup(?Closure $operation = null): void
    {
        if ($this->signals === null) {
            $operation?->__invoke();
        } else {
            $this->signals->beginCleanup($operation);
        }
    }

    public function abandon(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        $this->publication?->cancel();
        $this->beginCleanup();
        try {
            $failure = $this->targets->release();
            try {
                $this->loggerFactory->reset();
            } catch (Throwable $reset) {
                $failure ??= $reset;
            }
        } finally {
            $this->finishClaim();
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function finishClaim(): void
    {
        $guard = $this->signals;
        try {
            $guard?->close();
        } finally {
            $this->lastSignal = $guard?->interruptedSignal();
            $this->signals = null;
            $this->publication = null;
            $this->removeExhaustion?->__invoke();
            $this->removeExhaustion = null;
        }
    }

    /** @param array<string, ResolvedTarget> $judged */
    public function assertCacheClearSafe(array $judged, string $directory): void
    {
        TargetCollisions::assertCacheClearSafe(TargetAccess::identities($judged), $this->targets->siblings($judged), $directory);
    }

    public function interruptedSignal(): ?int
    {
        return $this->signals?->interruptedSignal() ?? $this->lastSignal;
    }
}
