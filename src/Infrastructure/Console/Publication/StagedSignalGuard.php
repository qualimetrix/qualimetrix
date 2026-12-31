<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Publication;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Closure;
use Revolt\EventLoop;
use Revolt\EventLoop\CallbackType;
use Throwable;

/** One console run's interruption latch and temporary signal ownership. */
final class StagedSignalGuard
{
    /** @var array<int, mixed> */
    private array $previousHandlers = [];

    private bool $previousAsync = false;
    private bool $deferred = true;
    private ?int $interrupted = null;
    private ?DeferredCancellation $cancellation = null;

    private function __construct(private readonly int $ownerPid) {}

    public static function start(): ?self
    {
        if (!self::available()) {
            return null;
        }
        $ownerPid = getmypid();
        if ($ownerPid === false || self::hasForeignWatcher()) {
            return null;
        }
        foreach ([\SIGINT, \SIGTERM] as $signal) {
            if (pcntl_signal_get_handler($signal) !== \SIG_DFL) {
                return null;
            }
        }
        $guard = new self($ownerPid);
        // A handler may already have run before registration finished. Its
        // latch must reach the caller even if the partial registration closed.
        return $guard->register() || $guard->interrupted !== null ? $guard : null;
    }

    public static function isInterruptionExitCode(int $exitCode): bool
    {
        return self::available() && \in_array($exitCode, [128 + \SIGINT, 128 + \SIGTERM], true);
    }

    private static function available(): bool
    {
        $available = get_defined_functions()['internal'];
        foreach (['pcntl_signal', 'pcntl_signal_get_handler', 'pcntl_async_signals'] as $function) {
            if (!\in_array($function, $available, true)) {
                return false;
            }
        }

        return true;
    }

    private static function hasForeignWatcher(): bool
    {
        foreach (EventLoop::getIdentifiers() as $callbackId) {
            if (EventLoop::getType($callbackId) === CallbackType::Signal) {
                return true;
            }
        }

        return false;
    }

    private function register(): bool
    {
        $this->previousAsync = pcntl_async_signals();
        foreach ([\SIGINT, \SIGTERM] as $signal) {
            $this->previousHandlers[$signal] = pcntl_signal_get_handler($signal);
        }
        try {
            pcntl_async_signals(true);
            foreach ([\SIGINT, \SIGTERM] as $signal) {
                if (!pcntl_signal($signal, $this)) {
                    $this->close();
                    return false;
                }
            }
        } catch (Throwable) {
            $this->close();
            return false;
        }

        return true;
    }

    public function interruptedSignal(): ?int
    {
        return $this->interrupted;
    }

    /** Enable asynchronous throws only once the owner can release this guard in finally. */
    public function activate(): void
    {
        $this->deferred = false;
        $this->assertNotInterrupted();
    }

    public function assertNotInterrupted(): void
    {
        if ($this->interrupted !== null) {
            throw new CancelledException();
        }
    }

    /**
     * Throwing across the event loop can strand a suspended worker start.
     * Let the pool unwind its own operations before delivering the signal.
     *
     * @template T
     *
     * @param Closure(?Cancellation): T $operation
     *
     * @return T
     */
    public static function cooperatively(Closure $operation): mixed
    {
        $guard = self::available() ? pcntl_signal_get_handler(\SIGINT) : null;
        if (!$guard instanceof self || $guard->ownerPid !== getmypid() || $guard->deferred
            || pcntl_signal_get_handler(\SIGTERM) !== $guard) {
            return $operation(null);
        }
        $previous = $guard->cancellation;
        $source = $previous ?? new DeferredCancellation();
        $guard->cancellation = $source;
        try {
            $guard->assertNotInterrupted();
            // A signal can queue cancellation after the last callback but just before a blocking poll.
            $wakeup = EventLoop::unreference(EventLoop::repeat(0.1, static function (): void {}));
            try {
                return $operation($source->getCancellation());
            } finally {
                EventLoop::cancel($wakeup);
            }
        } finally {
            $guard->cancellation = $previous;
            $guard->assertNotInterrupted();
        }
    }

    public function __invoke(int $signal): void
    {
        $currentPid = getmypid();
        if ($currentPid === false) {
            // @qmx-ignore-next-line code-smell.exit -- Without a process identity the signal handler cannot claim parent cleanup; terminate with the received signal status.
            exit(128 + $signal);
        }
        if ($this->ownerPid !== $currentPid) {
            pcntl_signal($signal, \SIG_DFL);
            if (\function_exists('posix_kill')) {
                posix_kill($currentPid, $signal);
            }
            // @qmx-ignore-next-line code-smell.exit -- An inherited child handler must terminate that child with its signal status after restoring the native handler, without unwinding the parent output owner.
            exit(128 + $signal);
        }
        // A second asynchronous throw can interrupt the first one's finally blocks.
        // Explicit cancellation checks still see the original signal after recovery.
        if ($this->interrupted !== null) {
            return;
        }
        $this->interrupted = $signal;
        if ($this->cancellation !== null) {
            $this->cancellation->cancel();
            return;
        }
        if (!$this->deferred) {
            $this->assertNotInterrupted();
        }
    }

    public function close(): void
    {
        $this->beginCleanup();
        foreach ($this->previousHandlers as $signal => $handler) {
            pcntl_signal($signal, $this->ownerPid === getmypid() ? $handler : \SIG_DFL);
        }
        $this->previousHandlers = [];
        if ($this->ownerPid === getmypid()) {
            pcntl_async_signals($this->previousAsync);
        }
    }

    /**
     * Without a callback, cleanup lasts until close. A temporary cleanup must
     * leave the rest of the command interruptible without clearing the latch.
     *
     * @param (Closure(): void)|null $operation
     */
    public function beginCleanup(?Closure $operation = null): void
    {
        $previous = $this->deferred;
        $this->deferred = true;
        if ($operation === null) {
            return;
        }
        try {
            $operation();
        } finally {
            $this->deferred = $previous;
        }
    }
}
