<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Closure;

use InvalidArgumentException;
use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use Qualimetrix\Infrastructure\Console\CacheLifecycle\CacheRunLifecycle;
use Qualimetrix\Infrastructure\Console\Exhaustion\ReachFailure;
use Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard;
use Qualimetrix\Infrastructure\Console\Refusal\ConsoleExitCode;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Owns a console run's target lifetime and terminal refusal channel. */
final readonly class RunTargetSession
{
    public function __construct(
        private readonly RunTargets $runTargets,
        private readonly RefusalPresenter $refusalPresenter,
        private readonly ?CacheRunLifecycle $cacheLifecycle = null,
    ) {}

    public function bindReportFormat(string $format): void
    {
        $this->refusalPresenter->channels()->format = $format;
    }

    public function allowTextDiagnostics(): void
    {
        $this->refusalPresenter->channels()->allowTextDiagnostics();
    }

    public function secondaryFailure(OutputInterface $output, Throwable $failure): void
    {
        $this->refusalPresenter->secondaryFailure($output, $failure, $this->refusalPresenter->channels()->format);
    }

    public function targets(): RunTargets
    {
        return $this->runTargets;
    }

    /** Resolve the active signal owner at execution, including baseline and snapshot commands. */
    public static function cooperativeCancellation(): Closure
    {
        return StagedSignalGuard::cooperatively(...);
    }

    public function clearForCheck(InputInterface $input, ?string $directory): bool
    {
        return $this->cacheLifecycle?->clearForCheck($input, $directory, $this->runTargets->assertCacheClearSafe(...)) ?? false;
    }

    /** @param callable(): int $action */
    public function run(OutputInterface $output, ?string $envelopeFormat, callable $action, ?InputInterface $input = null): int
    {
        $unbind = $this->runTargets->bindChannels($output, $this->refusalPresenter, $envelopeFormat);
        $result = null;
        $primary = null;

        try {
            try {
                if ($input !== null) {
                    ExplicitFiles::bound($input, $this->refusalPresenter->channels()->protectFile(...));
                }
                $result = $action();
            } finally {
                // Enter cleanup while a first signal can still be caught by the session.
                $this->runTargets->beginCleanup();
            }
        } catch (Throwable $failure) {
            $primary = $failure;
            // The first signal may have interrupted the transition itself.
            // Deferral and freezing the channels are both idempotent.
            $this->runTargets->beginCleanup();
        }

        try {
            $cleanup = $this->cleanup($primary === null ? null : fn(Throwable $failure) => $this->secondaryFailure($output, $failure));
            $signal = $this->runTargets->interruptedSignal();
            if ($signal !== null) {
                if ($cleanup !== null) {
                    $this->refusalPresenter->secondaryFailure($output, $cleanup);
                }

                return 128 + $signal;
            }
            return $this->presentOutcome($output, $this->refusalPresenter->channels()->format, $result, $primary, $cleanup);
        } finally {
            $unbind();
        }
    }

    private function cleanup(?Closure $secondary): ?Throwable
    {
        $failure = null;
        foreach ([
            fn() => $this->cacheLifecycle?->finishRun(),
            fn() => $this->runTargets->settle($secondary),
            $this->runTargets->abandon(...),
        ] as $release) {
            try {
                $release();
            } catch (Throwable $caught) {
                if ($failure === null || self::cleanupExit($caught) > self::cleanupExit($failure)) {
                    $failure = $caught;
                }
            }
        }

        return $failure;
    }

    public static function protectBoundFiles(InputInterface $input, RefusalPresenter $presenter): void
    {
        $channels = $presenter->channels();
        try {
            ExplicitFiles::afterBindingFailure($input, $channels->protectFile(...));
        } catch (Throwable) {
            // An uninspectable embedder input must not replace the original failure.
            $channels->protectAnswer();
            $channels->blockDiagnostics();
        }
    }

    public function refuseBeforeExecution(InputInterface $input, OutputInterface $output, ?string $format, RefusalInterface $refusal): int
    {
        $this->refusalPresenter->beginInvocation();
        try {
            self::protectBoundFiles($input, $this->refusalPresenter);
            return $this->refusalPresenter->refusal($output, $format, $refusal);
        } finally {
            $this->refusalPresenter->endInvocation();
        }
    }

    private function presentOutcome(
        OutputInterface $output,
        ?string $format,
        ?int $result,
        ?Throwable $primary,
        ?Throwable $cleanup,
    ): int {
        if ($primary === null) {
            if ($cleanup !== null) {
                return $this->refusalPresenter->unhandled($output, $format, $cleanup);
            }
            return $result ?? throw new LogicException('Console action returned no exit code');
        }
        if ($primary instanceof EnvironmentRefusal && $primary->isAboutStandardOutput()) {
            $format = null;
        }
        if ($cleanup === null) {
            return $this->presentFailure($output, $format, $primary);
        }

        return $this->presentBoth($output, $format, $primary, $cleanup);
    }

    private function presentBoth(OutputInterface $output, ?string $format, Throwable $primary, Throwable $cleanup): int
    {
        if ($this->refusalPresenter->channels()->started) {
            $primaryExit = $this->presentFailure($output, null, $primary);
            $cleanupExit = $this->refusalPresenter->unhandled($output, null, $cleanup);

            return $this->cleanupDominates($primary, $cleanup) ? $cleanupExit : $primaryExit;
        }

        if ($this->cleanupDominates($primary, $cleanup)) {
            $this->refusalPresenter->reservePrimary($output, $format);
            $this->presentFailure($output, null, $primary);

            return $this->refusalPresenter->unhandled($output, $format, $cleanup);
        }

        $primaryExit = $this->presentFailure($output, $format, $primary);
        $this->refusalPresenter->unhandled($output, null, $cleanup);

        return $primaryExit;
    }

    private function cleanupDominates(Throwable $primary, Throwable $cleanup): bool
    {
        if (ReachFailure::analysis($primary) !== null) {
            return false;
        }
        return self::cleanupExit($cleanup) === ConsoleExitCode::InternalError->value
            || $this->failureExit($primary) !== ConsoleExitCode::InternalError->value;
    }

    private function failureExit(Throwable $failure): int
    {
        if (self::isRefusalFailure($failure)
            || (!$this->refusalPresenter->channels()->started && $failure instanceof InvalidArgumentException)) {
            return ConsoleExitCode::Refusal->value;
        }

        return ConsoleExitCode::InternalError->value;
    }

    private static function cleanupExit(Throwable $failure): int
    {
        return self::isRefusalFailure($failure)
            ? ConsoleExitCode::Refusal->value
            : ConsoleExitCode::InternalError->value;
    }

    private static function isRefusalFailure(Throwable $failure): bool
    {
        return $failure instanceof RefusalInterface
            || $failure instanceof EnvironmentFailureInterface;
    }

    private function presentFailure(OutputInterface $output, ?string $format, Throwable $failure): int
    {
        if ($failure instanceof RefusalInterface) {
            return $this->refusalPresenter->refusal($output, $format, $failure);
        }
        if ($failure instanceof InvalidArgumentException) {
            return $this->refusalPresenter->fallbackRefusal($output, $format, $failure);
        }

        return $this->refusalPresenter->unhandled($output, $format, $failure);
    }

}
