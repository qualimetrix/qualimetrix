<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Closure;
use LogicException;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Infrastructure\Console\Refusal\FileTargetRefusal;
use Qualimetrix\Infrastructure\Console\Refusal\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Logging\Contract\LoggerFactoryInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Owns claimed targets and interruption cleanup for one console run.
 */
final class RunTargetClaimLifecycle
{
    private readonly ClaimedTargets $targets;

    private ?StagedSignalGuard $signals = null;
    private ?int $lastSignal = null;

    private ?Closure $removeExhaustion = null;
    private ?Closure $irreversible = null;
    private ?DocumentPublication $publication = null;
    private bool $released = false;

    public function __construct(private readonly LoggerFactoryInterface $loggerFactory, private readonly OutOfMemoryHint $memoryHint)
    {
        $this->targets = new ClaimedTargets();
    }

    /** @param Closure(): void $notify */
    public function onIrreversible(Closure $notify): void
    {
        $this->irreversible = $notify;
        $this->released = false;
        $this->lastSignal = null;
    }

    /** @param array<string, ResolvedTarget> $judged */
    public function claim(array $judged, bool $hasStandardOutputReport, RunInputs $inputs): void
    {
        $this->released = false;
        $this->lastSignal = null;
        $this->removeExhaustion = $this->memoryHint->onExhaustion(
            $this->abandon(...),
            fn(): bool => $this->targets->outputAttempted(),
        );
        $this->signals = StagedSignalGuard::start();
        $subjects = array_fill_keys(array_keys($judged), true);
        if ($hasStandardOutputReport) {
            $subjects['stdout'] = true;
        }
        $this->publication = new DocumentPublication(
            $subjects,
            $this->signals,
            $this->irreversible ?? $this->memoryHint->suppressEnvelope(...),
            $inputs,
        );
        $this->targets->claim($judged);
        TargetCollisions::assertAfterClaim(
            $this->targets->identities(),
            TargetAccess::identities($judged),
            $hasStandardOutputReport ? ProcessStreams::identity(1) : null,
        );
    }

    public function attachLogTarget(): void
    {
        $log = $this->targets->log();
        if ($log === null) {
            return;
        }
        $this->loggerFactory->attachFileTarget($log);
        $log->markAttached();
        $this->settle();
    }

    public function beginStandardOutput(): void
    {
        if ($this->publication !== null || $this->irreversible !== null) {
            $this->active()->beginStandardOutput();
        }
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
            $this->loggerFactory->reset();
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
            $this->irreversible = null;
            $this->removeExhaustion?->__invoke();
            $this->removeExhaustion = null;
        }
    }

    /** @param array<string, ResolvedTarget> $judged */
    public function assertCacheClearSafe(array $judged, string $directory): void
    {
        RunInputs::assertCacheClearSafe(TargetAccess::identities($judged), $this->targets->siblings($judged), $directory);
    }

    public function interruptedSignal(): ?int
    {
        return $this->signals?->interruptedSignal() ?? $this->lastSignal;
    }
}
