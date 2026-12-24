<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotHistory;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Cache\Contract\SnapshotLocation;
use Qualimetrix\Infrastructure\Console\Exhaustion\ReachFailure;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QueryAnswer;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotFailure;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotSession;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\OutputHelper;
use RuntimeException;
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
        $this->setHelp('Snapshots use --cache-dir or the user cache directory. YAML cache.dir and --no-cache apply to AST caching only.'
            . "\n\n" . ProductIdentity::pointerText());
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum entries per list', '50');
    }

    final protected function addHistoryOptions(): void
    {
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text')
            ->addOption('cache-dir', null, InputOption::VALUE_REQUIRED, 'Private snapshot directory root (default: user cache directory)');
    }

    /**
     * @param Closure(Closure): void $protectInputs
     *
     * @return Answer
     */
    abstract protected function summary(InputInterface $input, OutputInterface $output, Closure $protectInputs, ProjectFilesInterface $files): array|QueryAnswer;

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $raw = $input->getOption('format');
        $channels = $this->refusals->beginInvocation();
        $channels->format = \is_string($raw) ? $raw : null;
        try {
            OutputHelper::observeInputs($input, $channels);
            $format = $channels->format ?? 'text';
            try {
                $files = $this->history($input);
                $limit = self::validate($input);
                // Both formats publish one complete answer, even when stderr is redirected to stdout.
                $protect = OutputHelper::inputProtection($output, $channels);
                OutputHelper::requireAnswer($output, $channels);
                $summary = $this->summary($input, $output, $protect, $files);
            } catch (RefusalInterface|EnvironmentFailureInterface $failure) {
                return $this->failure($output, $format, $failure);
            } catch (RuntimeException|InvalidArgumentException $failure) {
                return $this->refusals->fallbackRefusal($output, $format, $failure);
            }

            $content = $this->render($output, $summary, $format, $limit);
            // Both formats are one raw answer. Commit against the actual borrowed handle.
            OutputHelper::writeJson($output, $content, $channels);

            return self::SUCCESS;
        } catch (RefusalInterface $failure) {
            return $this->refusals->refusal($output, $channels->format, $failure);
        } finally {
            $channels->freeze();
            $this->refusals->endInvocation();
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

    private function history(InputInterface $input): ProjectFilesInterface
    {
        $channels = $this->refusals->channels();
        // Even extracting the override can fail for embedded command inputs.
        $channels->protectedFiles->beginInspection();
        $defined = true;
        try {
            $directory = CommandLineSpelling::option($input, 'cache-dir');
            $defined = SnapshotLocation::isDefined($directory);
            $files = SnapshotLocation::open($directory, $channels->protectFile(...));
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

    private function failure(OutputInterface $output, string $format, RefusalInterface|EnvironmentFailureInterface $failure): int
    {
        if (static::REQUIRES_ANALYSIS && $failure instanceof SnapshotFailure && $failure->getCode() === 0) {
            $limit = ReachFailure::analysis($failure, $failure->getPrevious());
            if ($limit !== null) {
                return $this->refusals->resourceExhausted($output, $format, $limit);
            }
        }
        if (!$failure instanceof SnapshotFailure || $failure->getCode() < 128) {
            return $this->refusals->unhandled($output, $format, $failure);
        }
        if ($failure->getMessage() !== '') {
            $this->refusals->secondaryFailure($output, $failure);
        }

        return $failure->getCode();
    }

    private static function validate(InputInterface $input): int
    {
        if (!\in_array(CommandLineSpelling::option($input, 'format'), ['text', 'json'], true)) {
            throw ConfigurationRefusal::aboutCommandLineInput('--format', 'Expected --format=text or --format=json.');
        }
        $cache = CommandLineSpelling::option($input, 'cache-dir');
        if ($cache !== null && (trim($cache) === '' || str_contains($cache, "\0"))) {
            throw ConfigurationRefusal::aboutCommandLineInput('--cache-dir', 'Expected a non-empty cache directory.');
        }
        $limit = CommandLineSpelling::option($input, 'limit') ?? '';
        if ((string) (int) $limit !== $limit || (int) $limit < 1) {
            throw ConfigurationRefusal::aboutCommandLineInput('--limit', 'Expected a positive integer for --limit.');
        }

        return (int) $limit;
    }
}
