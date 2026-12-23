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

    public function __construct(private readonly LoggerFactoryInterface $loggerFactory, private readonly OutOfMemoryHint $memoryHint)
    {
        $this->targets = new ClaimedTargets();
    }

    public function beginSession(): void
    {
        $this->released = false;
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
        $this->targets->claim($judged);
        $this->targets->verify(TargetAccess::identities($judged), $hasStandardOutputReport ? ProcessStreams::identity(1) : null);
    }

    /** @param array<string, ResolvedTarget> $judged */
    public function enablePublication(array $judged, bool $hasStandardOutputReport, RunInputs $inputs): void
    {
        $this->attachLogTarget($inputs);
        $subjects = array_fill_keys(array_keys($judged), true);
        if ($hasStandardOutputReport) {
            $subjects['stdout'] = true;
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
        $this->loggerFactory->attachFileTarget($log, static fn(): bool => !$files->isObservedInput($identity));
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

    public function settle(): void
    {
        try {
            $this->loggerFactory->settle();
        } catch (FileTargetFailure $failure) {
            throw FileTargetRefusal::forOption('--log-file', $failure);
        }
    }

    public function beginCleanup(): void
    {
        $this->signals?->beginCleanup();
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
