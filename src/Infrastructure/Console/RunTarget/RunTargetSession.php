<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Closure;
use InvalidArgumentException;
use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use Qualimetrix\Infrastructure\Console\CacheLifecycle\CacheRunLifecycle;
use Qualimetrix\Infrastructure\Console\Refusal\ConsoleExitCode;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;
use Qualimetrix\Infrastructure\Console\Refusal\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Owns a console run's target lifetime and terminal refusal channel. */
final class RunTargetSession
{
    private bool $outputPublished = false;
    private ?Closure $closeAnswer = null;

    public function __construct(
        private readonly RunTargets $runTargets,
        private readonly RefusalPresenter $refusalPresenter,
        private readonly ?CacheRunLifecycle $cacheLifecycle = null,
    ) {}

    public function targets(): RunTargets
    {
        return $this->runTargets;
    }

    /** @param callable(): int $action */
    public function run(OutputInterface $output, ?string $envelopeFormat, callable $action): int
    {
        $this->outputPublished = false;
        $unbind = $this->runTargets->bindChannels(
            $output,
            function (OutOfMemoryHint $hint, Closure $recheck) use ($output, $envelopeFormat): Closure {
                $this->closeAnswer = $hint->suppressEnvelope(...);

                return $hint->bindSession($this->refusalPresenter, $output, $envelopeFormat, $recheck);
            },
            $this->markOutputPublished(...),
        );
        $result = null;
        $primary = null;

        try {
            $result = $action();
        } catch (Throwable $failure) {
            $primary = $failure;
        }

        try {
            $cleanup = $this->cleanup();
            $signal = $this->runTargets->interruptedSignal();
            if ($signal !== null) {
                if ($cleanup !== null) {
                    $this->presentCleanupFailure($output, null, $cleanup);
                }

                return 128 + $signal;
            }
            return $this->presentOutcome($output, $envelopeFormat, $result, $primary, $cleanup);
        } finally {
            $this->outputPublished = false;
            $unbind();
            $this->closeAnswer = null;
        }
    }

    private function cleanup(): ?Throwable
    {
        $this->runTargets->beginCleanup();
        $failure = null;
        foreach ([
            fn() => $this->cacheLifecycle?->finishRun(),
            $this->runTargets->settle(...),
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

    public function refuseBeforeExecution(OutputInterface $output, ?string $format, ConfigurationRefusal $refusal): int
    {
        return $this->refusalPresenter->refusal($output, $format, $refusal);
    }

    public function markOutputPublished(): void
    {
        $this->outputPublished = true;
        $this->closeAnswer?->__invoke();
    }

    private function presentOutcome(
        OutputInterface $output,
        ?string $format,
        ?int $result,
        ?Throwable $primary,
        ?Throwable $cleanup,
    ): int {
        if ($primary === null && $cleanup === null) {
            return $result ?? throw new LogicException('Console action returned no exit code');
        }
        if ($primary instanceof EnvironmentRefusal && $primary->isAboutStandardOutput()) {
            $format = null;
        }
        if ($primary === null) {
            return $this->presentCleanupFailure($output, $format, $cleanup ?? throw new LogicException('Cleanup failure is missing'));
        }
        if ($cleanup === null) {
            return $this->presentFailure($output, $format, $primary);
        }

        return $this->presentBoth($output, $format, $primary, $cleanup);
    }

    private function presentBoth(OutputInterface $output, ?string $format, Throwable $primary, Throwable $cleanup): int
    {
        if ($this->outputPublished) {
            $primaryExit = $this->presentFailure($output, null, $primary);
            $cleanupExit = $this->presentCleanupFailure($output, null, $cleanup);

            return $this->cleanupDominates($primary, $cleanup) ? $cleanupExit : $primaryExit;
        }

        if ($this->cleanupDominates($primary, $cleanup)) {
            $this->refusalPresenter->reserveAnswer($output, $format);
            $this->presentFailure($output, null, $primary);

            return $this->presentCleanupFailure($output, $format, $cleanup);
        }

        $primaryExit = $this->presentFailure($output, $format, $primary);
        $this->presentCleanupFailure($output, null, $cleanup);

        return $primaryExit;
    }

    private function cleanupDominates(Throwable $primary, Throwable $cleanup): bool
    {
        return self::cleanupExit($cleanup) === ConsoleExitCode::InternalError->value
            || $this->failureExit($primary) !== ConsoleExitCode::InternalError->value;
    }

    private function failureExit(Throwable $failure): int
    {
        if (self::isRefusalFailure($failure)
            || (!$this->outputPublished && $failure instanceof InvalidArgumentException)) {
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
        if ($this->outputPublished) {
            return $this->refusalPresenter->unhandledAfterPublishedReport($output, $failure);
        }
        if ($failure instanceof ConfigurationRefusal) {
            return $this->refusalPresenter->refusal($output, $format, $failure);
        }
        if ($failure instanceof InvalidArgumentException) {
            return $this->refusalPresenter->fallbackRefusal($output, $format, $failure);
        }

        return $this->refusalPresenter->unhandled($output, $format, $failure);
    }

    private function presentCleanupFailure(OutputInterface $output, ?string $format, Throwable $failure): int
    {
        return $this->outputPublished
            ? $this->refusalPresenter->unhandledAfterPublishedReport($output, $failure)
            : $this->refusalPresenter->unhandled($output, $format, $failure);
    }
}
