<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Generation;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Policy\Baseline\Capture\BaselineGenerator;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\Baseline;

use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntryMode;
use Qualimetrix\Analysis\Policy\Baseline\Contract\RecordedExclusions;
use Qualimetrix\Analysis\Policy\Baseline\DocumentWriting\BaselineWriter;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineCommand;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineCommandDefinition;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineRunInterface;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `baseline:generate` — captures the run's findings as a new baseline file
 * (ADR 0017).
 *
 * **It refuses to overwrite.** A baseline is the record of what a team
 * decided to accept; regenerating it silently discards every deliberately
 * tightened entry it held, and the accident is easy — the same command line
 * that created the file recreates it. `--force` is the assertion that the
 * loss is intended.
 *
 * **The refusal is decided before the analysis and honoured after it.** A
 * check made only up front is a promise about a moment minutes before the
 * write: a file created in the meantime — the neighbouring terminal, the CI
 * step that runs two jobs — would be overwritten by a decision taken when it
 * did not exist. The writer's provenance carries both possible decisions
 * into the lock it holds across the rename: a content hash for an existing
 * regular file, or an explicit expected absence.
 *
 * **`--mode=ratchet` writes no `mode` key at all.** The default is not
 * spelled in the file because an entry with no `mode` *is* a ratchet entry
 * (ADR 0017); writing `mode: ratchet` would make the absence of the key mean
 * something else, and every existing file would then be ambiguous.
 * `--mode=suppress` writes `mode: suppress` on every entry it captures — the
 * old "this identity is accepted whatever it reports" behaviour, kept as an
 * explicit, per-entry opt-out of the ceiling rather than as a way of running
 * the tool.
 */
#[AsCommand(
    name: 'baseline:generate',
    description: 'Capture the current findings as a new baseline file',
)]
/** @qmx-threshold coupling.instability 0.904763 -- This subject implements an owner-declared outward protocol with intentionally few incoming readers; the finite boundary preserves visibility of additional dependencies. */
final class BaselineGenerateCommand extends BaselineCommand
{
    private const int EXIT_ANALYSIS_INCOMPLETE = 4;
    private const string MODE_RATCHET = 'ratchet';
    private const string MODE_SUPPRESS = 'suppress';

    public function __construct(
        private readonly BaselineRunInterface $baselineRun,
        private readonly BaselineGenerator $generator,
        private readonly BaselineWriter $writer,
        private readonly ErrorStream $errorStream,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        BaselineCommandDefinition::addBaselineFileArgument($this, 'Path of the baseline file to write');
        BaselineCommandDefinition::addMeasuredRunInput($this);

        $this
            ->addOption(
                'mode',
                null,
                InputOption::VALUE_REQUIRED,
                \sprintf(
                    'How captured entries are judged later: %s (bound each group by what it reports now) '
                    . 'or %s (accept the identity whatever it reports)',
                    self::MODE_RATCHET,
                    self::MODE_SUPPRESS,
                ),
                self::MODE_RATCHET,
            )
            ->addOption(
                'force',
                null,
                InputOption::VALUE_NONE,
                'Overwrite an existing baseline file, discarding the acceptances it records',
            )
            ->setHelp(self::withDocsPointer(
                'Captures every finding the configured analysis reports — the same set'
                . "\n" . '`qmx check` measures — and records the level each group is accepted at.' . "\n\n"
                . 'Exclusions and `@qmx-ignore` come from qmx.yaml and from the source itself,'
                . "\n" . 'never from this command: a set a flag could move is a set this command'
                . "\n" . 'and `qmx check` could disagree about.',
            ));
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $baselinePath = CommandLineSpelling::requiredArgument($input, 'baseline');
        $force = $input->getOption('force') === true;

        $mode = $this->readMode($input);

        $destinationExists = self::destinationExists($baselinePath);

        if ($destinationExists && !$force) {
            throw ConfigurationRefusal::aboutCommandLineInput(
                'baseline',
                \sprintf(
                    '%s already exists. Regenerating discards every acceptance it records — '
                    . 'pass --force if that is intended, or use `baseline:update` to tighten it in place.',
                    $baselinePath,
                ),
            );
        }

        $destination = $this->writer->destinationSnapshot($baselinePath);
        $this->reportExposure($destination['target'], $output);

        return $this->withPreparedTarget($destination['target'], $output, function ($prepared, $guard) use ($input, $output, $mode, $destination, $baselinePath): int {
            $context = $this->baselineRun->measure($input, $output, self::refusingInputFile($destination['target']));
            if ($context->coverage->subjectCoverage->hasChannelWideGaps()) {
                $this->errorStream->write($output, '<error>Architecture evidence is incomplete. Resolve uncertain assignments or entry points before generating a baseline.</error>');

                return self::EXIT_ANALYSIS_INCOMPLETE;
            }

            $capture = $this->generator->generate(
                $context->findings(),
                $context->scope->paths(),
                RecordedExclusions::fromRunConfiguration($context->configuration),
            );
            $baseline = $mode === BaselineEntryMode::Suppress
                ? self::withMode($capture->baseline, BaselineEntryMode::Suppress)
                : $capture->baseline;

            $this->writer->write(
                $destination['hash'] === null
                    ? $baseline->withExpectedSourceAbsence()
                    : $baseline->withSourceContentHash($destination['hash']),
                $destination['target'],
                $context->projectRoot,
                $prepared,
                $guard === null ? null : $guard->assertNotInterrupted(...),
            );

            $output->writeln(\sprintf(
                '<info>Baseline with %d entries written to %s</info>',
                $baseline->count(),
                $baselinePath,
            ));

            BaselineCaptureReporter::reportUncaptured($capture, $output);

            return self::SUCCESS;
        });
    }

    private function reportExposure(\Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget $target, OutputInterface $output): void
    {
        foreach ($target->exposure as $exposure) {
            $this->errorStream->write($output, \sprintf(
                '<comment>%s</comment>',
                OutputFormatter::escape(\sprintf(
                    'Baseline destination %s passes through %s, which can be changed by %s.',
                    $target->spelling,
                    $exposure->directory,
                    $exposure->changedBy,
                )),
            ));
        }
    }

    /**
     * Whether a filesystem entry is present at the destination. A dangling
     * symlink counts: replacing it would discard an existing entry even though
     * `file_exists()` follows it and answers false.
     */
    private static function destinationExists(string $path): bool
    {
        return file_exists($path) || is_link($path);
    }

    /**
     * `null` is the ratchet default and the one mode that writes nothing.
     */
    private function readMode(InputInterface $input): ?BaselineEntryMode
    {
        $raw = CommandLineSpelling::option($input, 'mode');

        if ($raw === self::MODE_RATCHET) {
            return null;
        }

        if ($raw === self::MODE_SUPPRESS) {
            return BaselineEntryMode::Suppress;
        }

        throw ConfigurationRefusal::aboutCommandLineInput(
            '--mode',
            \sprintf(
                'Unknown --mode value "%s". Expected %s or %s.',
                $raw,
                self::MODE_RATCHET,
                self::MODE_SUPPRESS,
            ),
        );
    }

    /**
     * Stamps a mode onto every captured entry.
     *
     * {@see BaselineGenerator} has no opinion about `mode` — it captures what
     * a group reports, and whether that record is later read as a ceiling or
     * as a blanket acceptance is this command's flag, not a property of the
     * measurement. Rebuilding the entries here keeps that separation instead
     * of threading a CLI concern through the capture.
     */
    private static function withMode(Baseline $baseline, BaselineEntryMode $mode): Baseline
    {
        $entries = [];

        foreach ($baseline->entries as $entry) {
            $entries[] = new BaselineEntry($entry->identity, $entry->magnitudes, $entry->count, $mode);
        }

        return new Baseline(
            generated: $baseline->generated,
            scope: $baseline->scope,
            entries: $entries,
            exclusions: $baseline->exclusions,
            inertEntries: $baseline->inertEntries,
        );
    }
}
