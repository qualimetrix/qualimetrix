<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Refusal;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class OutOfMemoryHint
{
    private static ?self $registered = null;
    private ?string $reserve;
    private ?RefusalPresenter $presenter = null;
    private ?RefusalPresenter $session = null;
    private bool $diagnosticsBlocked = false;
    private ?OutputInterface $output = null;
    private ?string $format = null;
    private ?ConfigurationOrigin $limitSource = null;
    private int|false $owner;
    /** @var array<int, array{Closure(): void, (Closure(): bool)|null}> */
    private array $releases = [];
    private int $nextRelease = 0;

    private function __construct(private readonly int $originalErrorReporting)
    {
        $this->reserve = str_repeat(' ', 256 * 1024);
        $this->owner = getmypid();
    }

    public static function register(): self
    {
        if (self::$registered !== null) {
            return self::$registered;
        }

        $hint = new self(error_reporting());
        self::$registered = $hint;
        ini_set('display_errors', 'stderr');
        // PHP renders a fatal before shutdown callbacks. The callback replaces
        // only a memory fatal and restores the other E_ERROR diagnostics itself.
        error_reporting(error_reporting() & ~\E_ERROR);
        register_shutdown_function($hint->onShutdown(...));

        return $hint;
    }

    public function answerThrough(RefusalPresenter $presenter, OutputInterface $output, ?string $format): void
    {
        $this->enterProcess();
        if ($presenter !== $this->presenter) {
            $this->presenter?->endInvocation();
            $presenter->beginInvocation();
        }
        $this->presenter = $presenter;
        $this->output = $output;
        $this->format = $format;
    }

    /** @return Closure(): void Releases only the session's own binding. */
    public function bindSession(RefusalPresenter $presenter, OutputInterface $output, ?string $format, Closure $recheck): Closure
    {
        $this->enterProcess();
        $standalone = $this->presenter === null;
        if ($standalone) {
            $this->answerThrough($presenter, $output, $format);
        }
        $previous = $this->session;
        if ($this->presenter !== $presenter) {
            $this->session = $presenter;
        }
        $presenter->beginInvocation($this->suppressEnvelope(...), function () use ($recheck): void {
            // Shutdown must use the latched restrictions without restarting discovery.
            if ($this->reserve !== null) {
                $recheck();
            }
        });
        $remove = $this->onExhaustion(static function (): void {}, $presenter->envelopeSuppressed(...));

        return function () use ($presenter, $standalone, $previous, $remove): void {
            $remove();
            $this->session = $previous;
            $presenter->endInvocation();
            if ($standalone) {
                $this->presenter = null;
                $this->output = null;
                $this->format = null;
                $this->diagnosticsBlocked = false;
                $presenter->endInvocation();
            }
        };
    }

    private function enterProcess(): void
    {
        if ($this->owner !== getmypid()) {
            $this->unbind();
            $this->owner = getmypid();
        }
    }

    public function suppressEnvelope(): void
    {
        $this->presenter?->suppressEnvelope();
        $this->session?->suppressEnvelope();
        if (AnswerChannel::merged($this->output)) {
            $this->suppressDiagnostics();
        }
    }

    public function suppressDiagnostics(): void
    {
        $this->diagnosticsBlocked = true;
        $this->presenter?->suppressDiagnostics();
        $this->session?->suppressDiagnostics();
    }

    public function limitSetBy(?ConfigurationOrigin $source): void
    {
        $this->enterProcess();
        $this->limitSource = $source;
    }

    /**
     * @param Closure(): void $release
     * @param (Closure(): bool)|null $suppressIf
     *
     * @return Closure(): void Removes this entry after cleanup.
     */
    public function onExhaustion(Closure $release, ?Closure $suppressIf = null): Closure
    {
        $this->enterProcess();
        $id = $this->nextRelease++;
        $this->releases[$id] = [$release, $suppressIf];

        return function () use ($id): void {
            unset($this->releases[$id]);
        };
    }

    public function unbind(): void
    {
        if ($this->owner === getmypid()) {
            $this->presenter?->endInvocation();
        }
        $this->detach();
        $this->diagnosticsBlocked = false;
    }

    private function detach(): void
    {
        $this->presenter = null;
        $this->session = null;
        $this->output = null;
        $this->format = null;
        $this->limitSource = null;
        $this->releases = [];
    }

    private function onShutdown(): void
    {
        $error = error_get_last();
        if ($error === null || $error['type'] !== \E_ERROR) {
            return;
        }
        if (!str_starts_with($error['message'], 'Allowed memory size of ')) {
            if (!$this->diagnosticsBlocked && ($this->originalErrorReporting & \E_ERROR) !== 0) {
                fwrite(\STDERR, \sprintf("Fatal error: %s in %s on line %d\n", $error['message'], $error['file'], $error['line']));
            }

            return;
        }

        if ($this->reserve === null) {
            return;
        }
        $this->reserve = null;
        if ($this->owner === getmypid() && $this->owner !== false) {
            $this->reportExhaustion($error);
        }
        // @qmx-ignore-next-line code-smell.exit -- A memory-fatal shutdown is already terminal; after releasing targets and publishing the exhaustion answer, the process must select the incomplete-analysis exit status.
        exit(ConsoleExitCode::AnalysisIncomplete->value);
    }

    /** @param array{type: int, message: string, file: string, line: int} $error */
    private function reportExhaustion(array $error): void
    {
        $presenter = $this->presenter;
        $output = $this->output;
        $format = $this->format;
        $source = $this->limitSource?->describe() ?? 'php.ini';
        $releases = $this->releases;
        if (self::mayHavePublished($releases)) {
            $presenter?->suppressEnvelope();
        }
        $this->detach();
        self::releaseTargets($releases);

        $message = \sprintf(
            'Qualimetrix ran out of memory at %s:%d (memory_limit=%s, source=%s); raise --memory-limit or memory_limit in qmx.yaml.',
            $error['file'],
            $error['line'],
            \ini_get('memory_limit'),
            $source,
        );
        if ($presenter !== null && $output !== null) {
            $presenter->resourceExhausted($output, $format, $message);
        } elseif (!$this->diagnosticsBlocked) {
            fwrite(\STDERR, $message . "\n");
        }
    }

    /** @param array<int, array{Closure(): void, (Closure(): bool)|null}> $releases */
    private static function mayHavePublished(array $releases): bool
    {
        foreach ($releases as [, $probe]) {
            try {
                if ($probe !== null && $probe()) {
                    return true;
                }
            } catch (Throwable) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array{Closure(): void, (Closure(): bool)|null}> $releases
     *
     * @qmx-ignore code-smell.empty-catch -- Exhaustion cleanup is best effort; every remaining target must still be released and the resource-exhaustion answer must survive a release failure.
     */
    private static function releaseTargets(array $releases): void
    {
        foreach ($releases as [$release]) {
            try {
                $release();
            } catch (Throwable) {
                // A failed target release must not suppress the process outcome.
            }
        }
    }
}
