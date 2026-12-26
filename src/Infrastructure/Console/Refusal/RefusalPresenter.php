<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Refusal;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;

use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Exhaustion\ReachFailure;
use Qualimetrix\Infrastructure\Console\Manual\ManualPointer;
use Qualimetrix\Infrastructure\Console\Publication\AnswerChannel;
use Qualimetrix\Infrastructure\Console\Publication\InvocationChannels;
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
 * - {@see self::refusal()} — a typed refusal, exit code 3; one that carries
 *   others is written as one line each, followed by their number.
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
final readonly class RefusalPresenter
{
    public function __construct(private readonly ErrorStream $errorStream) {}

    public function prepareFatalDiagnostic(?OutputInterface $output): bool
    {
        $channels = $this->channels();
        $channels->freeze();
        $observed = AnswerChannel::observe($output);
        $channels->check($observed);
        $channels->beginTerminalFailure();
        // Native fatal output bypasses the embedder and can share a pipe with the answer.
        $native = new AnswerChannel(null, $observed->stdout, $observed->stderr);
        return $channels->diagnosticsAllowed()
            && !$channels->protectedFiles->carriesDiagnostics($native)
            && ($channels->committed === null || !$native->touchesAnswerOf($channels->committed));
    }

    public function channels(): InvocationChannels
    {
        return $this->errorStream->channels();
    }

    public function beginInvocation(?InvocationChannels $shared = null): InvocationChannels
    {
        return $this->errorStream->beginInvocation($shared);
    }

    public function endInvocation(): void
    {
        $this->errorStream->endInvocation();
    }

    public function reservePrimary(OutputInterface $output, ?string $format): void
    {
        if (MachineReadableFormats::carriesJson($format) && $this->channels()->envelopeAvailable()) {
            $this->channels()->reserveEnvelope(AnswerChannel::observe($output));
        }
    }

    public function secondaryFailure(OutputInterface $output, Throwable $failure, ?string $primaryFormat = null): void
    {
        try {
            $this->reservePrimary($output, $primaryFormat);
            $this->channels()->requireSeparateWriter();
            $this->unhandled($output, null, $failure);
        } catch (Throwable) {
            // Preserve the interruption even when the embedder cannot render its diagnostic.
            return;
        }
    }

    /** A typed configuration or environment refusal. */
    public function refusal(OutputInterface $output, ?string $format, RefusalInterface $refusal): int
    {
        $this->present($output, $format, RefusalEnvelope::sentence($refusal), ConsoleExitCode::Refusal, $refusal);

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
        if ($this->channels()->started) {
            return $this->internalError($output, null, $failure);
        }
        $this->present($output, $format, \sprintf('Configuration error: %s', $failure->getMessage()), ConsoleExitCode::Refusal);

        return ConsoleExitCode::Refusal->value;
    }

    public function unhandled(OutputInterface $output, ?string $format, Throwable $failure): int
    {
        $limit = ReachFailure::analysis($failure);
        if ($limit !== null) {
            return $this->resourceExhausted($output, $format, $limit);
        }
        if ($failure instanceof RefusalInterface) {
            return $this->refusal($output, $format, $failure);
        }
        $refusal = FileTargetRefusal::classify($failure);
        if ($refusal !== null) {
            return $this->refusal($output, $format, $refusal);
        }

        return $this->internalError($output, $format, $failure);
    }

    public function resourceExhausted(OutputInterface $output, ?string $format, string $message): int
    {
        $this->present($output, $format, $message, ConsoleExitCode::AnalysisIncomplete);

        return ConsoleExitCode::AnalysisIncomplete->value;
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
        $this->present($output, $format, \sprintf('Internal error: %s', $failure->getMessage()), ConsoleExitCode::InternalError);

        if ($output->getVerbosity() >= OutputInterface::VERBOSITY_VERBOSE) {
            $this->writeStderr($output, '<comment>Stack trace:</comment>');
            $this->writeStderr($output, OutputFormatter::escape($failure->getTraceAsString()));
        }

        return ConsoleExitCode::InternalError->value;
    }

    private function present(
        OutputInterface $output,
        ?string $format,
        string $message,
        ConsoleExitCode $code,
        ?RefusalInterface $refusal = null,
    ): void {
        $channels = AnswerChannel::observe($output);
        $this->channels()->check($channels);
        // Erase the progress frame first: printed on top of a live frame, the
        // message is destroyed by the frame's next redraw.
        $this->errorStream->stopProgress();

        $pointers = $this->pointers($code, $refusal);
        if ($this->channels()->envelopeAvailable() && MachineReadableFormats::carriesJson($format)) {
            $payload = RefusalEnvelope::encode($message, $code->value, $refusal, $pointers);
            if ($this->errorStream->inInvocation()) {
                $this->channels()->commit($channels);
            }
            if (RefusalEnvelope::deliver($output, $payload, $channels)) {
                return;
            }
        }

        $this->writeRefusal($output, $message, $refusal?->sources());
        $this->writeFurther($output, $refusal?->further() ?? []);

        // The `--quiet` rule that hides the pointer on a report does not apply
        // here: this presenter writes at VERBOSITY_QUIET on purpose, because a
        // run that ends this way must still reach a reader who asked for
        // silence — see the class docblock.
        $this->writePointers($output, $pointers);
    }

    /** @return non-empty-list<string> of the refusal, then of each further one */
    private function pointers(ConsoleExitCode $code, ?RefusalInterface $refusal): array
    {
        // Nothing in the input explains a defect or an exhausted limit.
        $command = $code === ConsoleExitCode::Refusal ? $this->errorStream->command() : null;

        return [ManualPointer::to($refusal, $command), ...array_map(
            static fn(RefusalInterface $further): string => ManualPointer::to($further, $command),
            $refusal?->further() ?? [],
        )];
    }

    /** @param list<string> $pointers */
    private function writePointers(OutputInterface $output, array $pointers): void
    {
        foreach (array_unique($pointers) as $pointer) {
            $line = $pointer === ManualPointer::to(null, null) ? ProductIdentity::pointerText() : 'Manual: ' . $pointer;
            $this->writeStderr($output, \sprintf('<comment>%s</comment>', OutputFormatter::escape($line)));
        }
    }

    /** @param list<RefusalInterface> $further */
    private function writeFurther(OutputInterface $output, array $further): void
    {
        if ($further === []) {
            return;
        }
        foreach ($further as $refusal) {
            $this->writeRefusal($output, RefusalEnvelope::sentence($refusal), $refusal->sources());
        }
        $this->writeStderr($output, \sprintf('%d configuration errors. Later checks did not run, so more may follow once these are fixed.', \count($further) + 1));
    }

    /** @param ?list<ConfigurationOrigin> $sources */
    private function writeRefusal(OutputInterface $output, string $message, ?array $sources): void
    {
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
    }

    /** A terminal failure may borrow a single channel only while it is still free. */
    private function writeStderr(OutputInterface $output, string $message): void
    {
        $this->channels()->beginTerminalFailure();
        $writer = $this->errorStream->writer($output);
        if ($this->channels()->envelopeAvailable()) {
            $writer = $this->errorStream->boundWriter($output);
        }
        $writer->writeln($message, OutputInterface::VERBOSITY_QUIET);
    }
}
