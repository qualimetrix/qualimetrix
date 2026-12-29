<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use InvalidArgumentException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotHistory;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Infrastructure\Cache\Contract\SnapshotLocation;
use Qualimetrix\Infrastructure\Console\Exhaustion\ReachFailure;
use Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QueryAnswer;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotFailure;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotRuntime;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotSession;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\OutputHelper;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * @phpstan-import-type Summary from SnapshotSelection
 * @phpstan-import-type Listing from SnapshotHistory
 * @phpstan-import-type Outcome from SnapshotHistory
 *
 * @template Answer of Summary|Listing|Outcome|QueryAnswer = Summary
 *
 * @qmx-threshold coupling.cbo 26 -- All snapshot previews share output protection, option validation and refusal delivery.
 */
abstract class SnapshotCommand extends Command
{
    protected const bool REQUIRES_ANALYSIS = false;

    public function __construct(
        protected readonly SnapshotSession $session,
        private readonly RefusalPresenter $refusals,
        private readonly ErrorStream $diagnostics,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp('Snapshots use --cache-dir or the user cache directory. YAML cache.dir and --no-cache apply to AST caching only.');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum entries per list', '50');
    }

    final protected function addHistoryOptions(): void
    {
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text')
            ->addOption('cache-dir', null, InputOption::VALUE_REQUIRED, 'Private snapshot directory root (default: user cache directory)');
    }

    /**
     * @return Answer
     */
    abstract protected function summary(InputInterface $input, OutputInterface $output, SnapshotRuntime $runtime): array|QueryAnswer;

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $guard = StagedSignalGuard::start();
        try {
            $raw = $input->getOption('format');
            $exit = $this->answer($input, $output, $guard, \is_string($raw) ? $raw : null);
        } catch (Throwable $failure) {
            if ($guard?->interruptedSignal() === null) {
                throw $failure;
            }

            return 128 + $guard->interruptedSignal();
        } finally {
            $guard?->close();
        }
        $signal = $guard?->interruptedSignal();

        return $signal === null ? $exit : 128 + $signal;
    }

    private function answer(InputInterface $input, OutputInterface $output, ?StagedSignalGuard $guard, ?string $requested): int
    {
        $format = $requested ?? 'text';
        $channels = $this->refusals->beginInvocation();
        try {
            $guard?->activate();
            $channels->format = $requested;
            OutputHelper::observeInputs($input, $channels);
            try {
                $files = SnapshotFailure::acquiring(fn() => $this->history($input));
                $limit = HistoryInput::validate($input);
                // Both formats publish one complete answer, even when stderr is redirected to stdout.
                $protect = OutputHelper::inputProtection($output, $channels);
                OutputHelper::requireAnswer($output, $channels);
                $runtime = new SnapshotRuntime(
                    $files,
                    $protect,
                    SnapshotLocation::requireSQLite(...),
                    static fn(): ?int => $guard?->interruptedSignal(),
                    $guard === null ? null : $guard->beginCleanup(...),
                );
                $summary = SnapshotRuntime::read(fn() => $this->summary($input, $output, $runtime));
            } catch (Throwable $failure) {
                return $this->failure($output, $format, $failure);
            }

            $content = SnapshotRuntime::read(fn() => $this->render($output, $summary, $format, $limit));
            $guard?->assertNotInterrupted();
            // Both formats are one raw answer. Commit against the actual borrowed handle.
            OutputHelper::writeJson($output, $content, $channels);

            return self::SUCCESS;
        } catch (SnapshotFailure $failure) {
            return $this->failure($output, $format, $failure);
        } catch (RefusalInterface $failure) {
            return $this->refusals->refusal($output, $channels->format, $failure);
        } finally {
            try {
                $guard?->beginCleanup();
            } finally {
                unset($summary);
                $channels->freeze();
                $this->refusals->endInvocation();
            }
        }
    }

    private function history(InputInterface $input): ProjectFilesInterface
    {
        $channels = $this->refusals->channels();
        // Even extracting the override can fail for embedded command inputs.
        $channels->protectedFiles->beginInspection();
        $defined = true;
        try {
            $directory = HistoryInput::directory($input);
            $defined = SnapshotLocation::isDefined($directory);
            $files = SnapshotLocation::open($directory, $channels->protectFile(...), $this->session->exhaustionHandler());
            $channels->protectedFiles->finishInspection();

            return $files;
        } catch (Throwable $failure) {
            if ($defined) {
                $channels->protectedFiles->markIncomplete();
            } else {
                $channels->protectedFiles->finishInspection();
            }
            throw $failure;
        }
    }

    /** @param Answer $summary */
    private function render(OutputInterface $output, array|QueryAnswer $summary, string $format, int $limit): string
    {
        $this->diagnostics->stopProgress();
        $complete = $summary instanceof QueryAnswer ? $summary->complete : ($summary['complete'] ?? true);
        if (!$complete) {
            $this->diagnostics->write($output, '<comment>Warning: this snapshot contains incomplete analysis.</comment>');
        }

        return $summary instanceof QueryAnswer ? $summary->render($format) : SnapshotPresenter::render($summary, $format, $limit);
    }

    private function failure(OutputInterface $output, string $format, Throwable $failure): int
    {
        if (!$failure instanceof SnapshotFailure) {
            if (SnapshotFailure::isRefusal($failure)) {
                return $this->refusals->unhandled($output, $format, $failure);
            }
            if ($failure instanceof InvalidArgumentException) {
                return $this->refusals->fallbackRefusal($output, $format, $failure);
            }
            throw $failure;
        }
        if (static::REQUIRES_ANALYSIS && $failure->getCode() === 0) {
            $limit = ReachFailure::analysis($failure, $failure->getPrevious());
            if ($limit !== null) {
                return $this->refusals->resourceExhausted($output, $format, $limit);
            }
        }
        if ($failure->getCode() < 128) {
            return $this->refusals->unhandled($output, $format, $failure);
        }
        if ($failure->getMessage() !== '') {
            $this->refusals->secondaryFailure($output, $failure);
        }

        return $failure->getCode();
    }
}
