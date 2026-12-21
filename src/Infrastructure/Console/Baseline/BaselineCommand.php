<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Analysis\Policy\Baseline\Contract\BaselineDocument;
use Qualimetrix\Analysis\Policy\Baseline\Contract\RunScope;
use Qualimetrix\Analysis\Policy\Baseline\DocumentReading\BaselineLoader;
use Qualimetrix\Analysis\Run\Contract\Coverage\IncompleteAnalysisException;
use Qualimetrix\Core\FileTarget\Publication\PreparedTarget;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard;
use Qualimetrix\Infrastructure\Console\Refusal\ConsoleExitCode;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * What the five baseline commands do identically: turn the failures they all
 * share into a message and an exit code, and — for the two that write —
 * apply the scope guard.
 *
 * Every one of them reads a file that may be missing or unparseable, runs an
 * analysis whose configuration may not load, and names paths that may not
 * exist. Left to each command those become five slightly different
 * spellings of the same three sentences, and the one that forgets a `catch`
 * answers a bad path with a stack trace.
 */
abstract class BaselineCommand extends Command
{
    /**
     * Setter rather than a constructor argument: five concrete commands
     * extend this class, each with its own constructor and DI registration,
     * and a constructor parameter here would mean editing all five instead
     * of the one shared ladder.
     */
    protected private(set) RefusalPresenter $refusalPresenter;

    public function setRefusalPresenter(RefusalPresenter $refusalPresenter): void
    {
        $this->refusalPresenter = $refusalPresenter;
    }

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->refusalFormat($input);

        if ($format !== null) {
            $this->refusalPresenter->beginInvocation()->format = $format;
        }
        try {
            return $this->executeWithDiagnostics($input, $output, $format);
        } finally {
            if ($format !== null) {
                $this->refusalPresenter->endInvocation();
            }
        }
    }

    private function executeWithDiagnostics(InputInterface $input, OutputInterface $output, ?string $format): int
    {
        try {
            $exitCode = $this->doExecute($input, $output);

            if ($this->shouldAppendPointer($format, $exitCode)) {
                $output->writeln(\sprintf('<comment>%s</comment>', ProductIdentity::pointerText()));
            }

            return $exitCode;
        } catch (RefusalInterface $refusal) {
            return $this->refusalPresenter->refusal($output, $format, $refusal);
        } catch (IncompleteAnalysisException $e) {
            if ($format === 'json' && $this->refusalPresenter->channels()->started) {
                return $this->refusalPresenter->unhandled($output, $format, $e);
            }

            return $this->fail($output, $e->getMessage(), $e, ConsoleExitCode::AnalysisIncomplete->value);
        } catch (InvalidArgumentException $e) {
            // The named secondary signal for code 3: an `InvalidArgumentException`
            // that never became a carrier. No trace even under -v — a refusal
            // is the user's to fix, not ours to explain with a stack.
            return $this->refusalPresenter->fallbackRefusal($output, $format, $e);
        } catch (Throwable $e) {
            return $this->refusalPresenter->unhandled($output, $format, $e);
        }
    }

    private function shouldAppendPointer(?string $format, int $exitCode): bool
    {
        return $format !== 'json' && !$this->publishesAnswer() && !StagedSignalGuard::isInterruptionExitCode($exitCode);
    }

    protected function publishesAnswer(): bool
    {
        return false;
    }

    /**
     * The machine format this concrete command answers a refusal in, or
     * `null` when it has none. Read here — once, before `doExecute()` runs —
     * rather than each command reading its own `--format` option, because
     * only one of the five (`baseline:rename-channels`) declares that option
     * at all; the other four would fail on `getOption('format')` before ever
     * reaching their own logic.
     */
    protected function refusalFormat(InputInterface $input): ?string
    {
        return null;
    }

    abstract protected function doExecute(InputInterface $input, OutputInterface $output): int;

    /**
     * What a command writing `$baseline` hands {@see BaselineRunInterface::measure()}: the refusal of a
     * baseline file that is one the run reads.
     *
     * @return Closure(Closure(?\Qualimetrix\Core\FileTarget\FileIdentity): ?string): void
     */
    protected static function refusingInputFile(ResolvedTarget $baseline): Closure
    {
        return static function (Closure $inputFileReadAs) use ($baseline): void {
            $read = $inputFileReadAs($baseline->identity);
            if ($read !== null) {
                throw ConfigurationRefusal::aboutCommandLineInput('baseline', \sprintf(
                    'Baseline "%s" is %s; a baseline cannot replace a file the run reads.',
                    $baseline->spelling,
                    $read,
                ));
            }
        };
    }

    /**
     * What a command that writes no file hands {@see BaselineRunInterface::measure()}.
     *
     * @return Closure(Closure(?\Qualimetrix\Core\FileTarget\FileIdentity): ?string): void
     */
    protected static function writesNoBaseline(): Closure
    {
        return static function (): void {};
    }

    /** @param callable(PreparedTarget, ?StagedSignalGuard): int $action */
    protected function withPreparedTarget(ResolvedTarget $target, OutputInterface $output, callable $action): int
    {
        $guard = StagedSignalGuard::start();
        $prepared = null;
        try {
            $prepared = PreparedTarget::prepare($target);
            $result = $action($prepared, $guard);
        } catch (Throwable $failure) {
            $result = $failure;
        } finally {
            $cleanup = self::discardPreparedTarget($prepared, $guard);
        }
        $signal = $guard?->interruptedSignal();
        if ($signal !== null) {
            $result = 128 + $signal;
        }

        if ($cleanup !== null) {
            if ($result === self::SUCCESS) {
                throw $cleanup;
            }
            $this->reportSecondaryFailure($output, $cleanup);
        }

        return $result instanceof Throwable ? throw $result : $result;
    }

    private static function discardPreparedTarget(?PreparedTarget $prepared, ?StagedSignalGuard $guard): ?Throwable
    {
        try {
            $guard?->beginCleanup();
            $prepared?->discard();
        } catch (Throwable $cleanup) {
            return $cleanup;
        } finally {
            $guard?->close();
        }

        return null;
    }

    private function reportSecondaryFailure(OutputInterface $output, Throwable $cleanup): void
    {
        try {
            $this->refusalPresenter->unhandled($output, null, $cleanup);
        } catch (Throwable) {
            // A broken diagnostic channel cannot replace the original outcome.
            return;
        }
    }

    /**
     * Appends the documentation address to a command's own `--help` text, so
     * each of the five commands states only its own explanation and this line
     * is written once.
     */
    protected static function withDocsPointer(string $help): string
    {
        return $help . "\n\n" . \sprintf('Docs: %s', ProductIdentity::llmsTxtUrl());
    }

    /**
     * Reports a failure, with the trace when the user asked for verbosity.
     *
     * Swallowing the trace unconditionally is what left `-vvv` with nothing
     * more to say than a bare run: every one of these exceptions can be
     * raised from somewhere the message does not name, and the classification
     * "the user's to fix" is a guess that is wrong exactly when a trace is
     * worth most. {@see CheckCommand::execute()} makes the same trade for the
     * same reason, and this keeps the two commands answering `-v` alike.
     */
    private function fail(OutputInterface $output, string $message, Throwable $e, int $exitCode = self::FAILURE): int
    {
        $output->writeln(\sprintf('<error>%s</error>', $message));

        if ($output->isVerbose()) {
            $output->writeln('');
            $output->writeln('<comment>Stack trace:</comment>');
            $output->writeln($e->getTraceAsString());
        }

        return $exitCode;
    }

    /**
     * The precondition both writing commands share (ADR 0017): a run narrower
     * than the file's recorded scope makes every identity outside it look
     * absent, so `cleanup` would offer the rest of the file for removal and
     * `update` would leave it silently untouched. A wider run measures more
     * than the file remembers, which is harmless — so only the narrowing
     * direction is refused, and `--force` overrides it.
     *
     * @param list<string> $recordedScope
     */
    protected function assertScopeCovers(
        RunScope $runScope,
        array $recordedScope,
        bool $force,
        OutputInterface $output,
    ): void {
        $uncovered = $runScope->uncoveredPaths($recordedScope);

        if ($uncovered === []) {
            return;
        }

        if ($force) {
            $output->writeln(\sprintf(
                '<comment>Proceeding under --force: this run does not cover %s, recorded in the baseline.</comment>',
                implode(', ', $uncovered),
            ));

            return;
        }

        throw ConfigurationRefusal::aboutCommandLineInput('--force', \sprintf(
            'This run does not cover %s, which the baseline records as its scope. '
            . 'Re-run over at least the recorded scope, or pass --force to write anyway.',
            implode(', ', $uncovered),
        ));
    }

    /**
     * The preamble `baseline:cleanup` and `baseline:update` share (ADR 0017):
     * preflight grammar, then measure before loading semantic entries — a `computed.*` / `health.*` declaration only
     * exists once the run has resolved configuration, so loading the file
     * first would leave every such entry inert, and each command would
     * answer differently than the `check` applying the very same entry —
     * then refuse when the run's scope does not cover what the file records.
     * Document grammar needs no declaration, and an invalid file should not
     * cost a whole analysis.
     */
    protected function measureAgainstBaseline(
        BaselineRunInterface $baselineRun,
        BaselineLoader $loader,
        InputInterface $input,
        OutputInterface $output,
        BaselineDocument $document,
    ): LoadedBaselineRun {
        $force = $input->getOption('force') === true;

        $context = $baselineRun->measure($input, $output, self::refusingInputFile($document->target));
        $baseline = $loader->load($document);

        $this->assertScopeCovers($context->scope, $baseline->scope, $force, $output);

        return new LoadedBaselineRun($context, $baseline);
    }
}
