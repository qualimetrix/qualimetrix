<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Refusal;

use Closure;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Where and how the message that ends a run is written.
 *
 * Refusals and internal errors have separate frames. An uncaught failure goes
 * through unhandled(), which classifies the two refusal families and Core
 * environment failures before treating an unrelated throwable as internal.
 * After report publication, the refusal goes only to stderr:
 *
 * - {@see self::refusal()} — a typed refusal, exit code 3.
 * - {@see self::fallbackRefusal()} — a caught `InvalidArgumentException` that
 *   never became a carrier. A named secondary signal for code 3, kept
 *   separate so how many inputs still take
 *   this path is a call count, not an inference.
 * - {@see self::unhandled()} — a classified refusal or an internal error.
 *
 * Framing lives here and only here: callers pass an unframed `summary()` or
 * `getMessage()`, never a pre-built `<error>…</error>` string. The terminal
 * message survives `-q`; the progress frame and report may be hidden.
 */
final class RefusalPresenter
{
    private int $depth = 0;
    private ?int $owner = null;
    private bool $suppressed = false;
    private ?Closure $notify = null;
    private ?Closure $recheck = null;

    public function __construct(private readonly ErrorStream $errorStream) {}

    public function beginInvocation(): void
    {
        $pid = getmypid();
        if ($this->depth === 0 || $this->owner !== $pid) {
            $this->owner = $pid === false ? null : $pid;
            $this->notify = null;
            $this->recheck = null;
            $this->depth = 0;
            $this->suppressed = false;
            $this->errorStream->beginInvocation();
        }
        ++$this->depth;
    }

    public function bindChannels(Closure $notify, Closure $recheck): void
    {
        $this->notify = $notify;
        $this->recheck = $recheck;
        $this->errorStream->beginInvocation($recheck);
    }

    public function endInvocation(): void
    {
        if (--$this->depth === 0) {
            $this->owner = null;
            $this->notify = null;
            $this->recheck = null;
            $this->suppressed = false;
            $this->errorStream->reset();
            $this->errorStream->beginInvocation();
        }
    }

    public function suppressDiagnostics(): void
    {
        $this->errorStream->block();
    }

    public function reserveDiagnostics(): void
    {
        $this->errorStream->reserveForAnswer();
    }

    public function reserveAnswer(OutputInterface $output, ?string $format): void
    {
        if (MachineReadableFormats::carriesJson($format)) {
            $this->errorStream->requireSeparateWriter();
            if (AnswerChannel::merged($output)) {
                $this->suppressDiagnostics();
            }
        }
    }

    public function suppressEnvelope(): void
    {
        $this->suppressed = true;
        $this->errorStream->requireSeparateWriter();
    }

    public function envelopeSuppressed(): bool
    {
        return $this->suppressed || ($this->depth > 0 && $this->owner !== getmypid());
    }

    /** A typed configuration or environment refusal. */
    public function refusal(OutputInterface $output, ?string $format, RefusalInterface $refusal): int
    {
        $this->present($output, $format, self::refusalSentence($refusal), ConsoleExitCode::Refusal, $refusal->position(), $refusal->sources());

        return ConsoleExitCode::Refusal->value;
    }

    /**
     * A caught `InvalidArgumentException` with no {@see ConfigurationRefusal}
     * behind it — the named secondary signal for code 3. A separate method rather than a
     * shared one, precisely so this path is visible as a call count.
     *
     * Framed exactly like {@see self::refusal()}: the split is bookkeeping about
     * which inputs have not reached the carrier yet, and a reader shown two
     * dialects for one exit code learned nothing from the difference.
     */
    public function fallbackRefusal(OutputInterface $output, ?string $format, Throwable $failure): int
    {
        $this->present($output, $format, \sprintf('Configuration error: %s', $failure->getMessage()), ConsoleExitCode::Refusal, null, null);

        return ConsoleExitCode::Refusal->value;
    }

    public function unhandled(OutputInterface $output, ?string $format, Throwable $failure): int
    {
        if ($failure instanceof RefusalInterface) {
            return $this->refusal($output, $format, $failure);
        }
        if ($failure instanceof FileTargetFailure) {
            return $this->refusal($output, $format, FileTargetRefusal::from(null, $failure));
        }
        if ($failure instanceof EnvironmentFailureInterface) {
            return $this->refusal($output, $format, EnvironmentRefusal::fromFailure($failure));
        }

        return $this->internalError($output, $format, $failure);
    }

    public function unhandledAfterPublishedReport(OutputInterface $output, Throwable $failure): int
    {
        $standalone = $this->depth === 0;
        if ($standalone) {
            $this->beginInvocation();
        }
        try {
            $this->suppressEnvelope();

            return $this->unhandled($output, null, $failure);
        } finally {
            if ($standalone) {
                $this->endInvocation();
            }
        }
    }

    public function resourceExhausted(OutputInterface $output, ?string $format, string $message): int
    {
        $this->present($output, $format, $message, ConsoleExitCode::AnalysisIncomplete, null, null);

        return ConsoleExitCode::AnalysisIncomplete->value;
    }

    private static function refusalSentence(RefusalInterface $refusal): string
    {
        return \sprintf('%s error: %s', $refusal instanceof EnvironmentRefusal ? 'Environment' : 'Configuration', $refusal->summary());
    }

    /**
     * A product defect the configuration's author could not have caused
     * through valid input. Carries a trace at
     * {@see OutputInterface::VERBOSITY_VERBOSE} and above — the one thing a
     * refusal never gets, because a refusal is the user's problem to fix and
     * an internal error is ours.
     */
    private function internalError(OutputInterface $output, ?string $format, Throwable $failure): int
    {
        $this->present($output, $format, \sprintf('Internal error: %s', $failure->getMessage()), ConsoleExitCode::InternalError, null, null);

        if ($output->getVerbosity() >= OutputInterface::VERBOSITY_VERBOSE) {
            $this->writeStderr($output, '<comment>Stack trace:</comment>');
            $this->writeStderr($output, OutputFormatter::escape($failure->getTraceAsString()));
        }

        return ConsoleExitCode::InternalError->value;
    }

    /** @param ?list<ConfigurationOrigin> $sources */
    private function present(
        OutputInterface $output,
        ?string $format,
        string $message,
        ConsoleExitCode $code,
        ?RefusedPosition $position,
        ?array $sources,
    ): void {
        $channels = AnswerChannel::observe($output);
        $this->recheck?->__invoke($channels);
        // Erase the progress frame first: printed on top of a live frame, the
        // message is destroyed by the frame's next redraw.
        $this->errorStream->stopProgress();

        if (!$this->envelopeSuppressed() && MachineReadableFormats::carriesJson($format)) {
            $payload = RefusalEnvelope::encode($message, $code->value, $position, $sources);
            if ($this->depth > 0) {
                $this->suppressEnvelope();
                $this->notify?->__invoke($channels);
                if ($channels->shared) {
                    $this->suppressDiagnostics();
                }
            }
            if (RefusalEnvelope::deliver($output, $payload, $channels)) {
                return;
            }
        }

        // `escape()` because `$message` is not ours: it quotes what the user
        // typed and, for a git refusal, what git printed — which can carry a
        // commit subject. An unknown tag would pass through, but a well-formed
        // one with a bad value (`<fg=bogus>`) makes the formatter throw, and
        // the exit ladder above reports that instead of this refusal. Only
        // the frame below is ours to have the formatter read.
        $this->writeStderr($output, \sprintf('<error>%s</error>', OutputFormatter::escape($message)));

        $unmentioned = array_filter(
            array_map(
                static fn(ConfigurationOrigin $source): string => $source->describe(),
                array_filter($sources ?? [], static fn(ConfigurationOrigin $source): bool => $source->source() !== ConfigurationSource::Resolved),
            ),
            static fn(string $source): bool => stripos($message, $source) === false,
        );
        if ($unmentioned !== []) {
            $this->writeStderr($output, OutputFormatter::escape('Source: ' . implode('; ', $unmentioned) . '.'));
        }

        // The `--quiet` rule that hides the pointer on a report does not apply
        // here: this presenter writes at VERBOSITY_QUIET on purpose, because a
        // run that ends this way must still reach a reader who asked for
        // silence — see the class docblock.
        $this->writeStderr($output, \sprintf('<comment>%s</comment>', ProductIdentity::pointerText()));
    }

    /** A terminal failure may borrow a single channel only while it is still free. */
    private function writeStderr(OutputInterface $output, string $message): void
    {
        if ($this->depth > 0 && $this->owner !== getmypid()) {
            return;
        }
        $this->errorStream->beginTerminalFailure();
        $writer = $this->errorStream->writer($output);
        if (!$this->envelopeSuppressed()) {
            $writer = $this->errorStream->boundWriter($output);
        }
        $writer->writeln($message, OutputInterface::VERBOSITY_QUIET);
    }

    /** @return array{kind: string, name: ?string, imported_by: ?array<string, mixed>} */
    public static function sourceDocument(ConfigurationOrigin $origin): array
    {
        return RefusalEnvelope::sourceDocument($origin);
    }
}
