<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Maintenance;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Policy\Baseline\Contract\BaselineDocument;
use Qualimetrix\Analysis\Policy\Baseline\DocumentAccess\BaselineDocumentReader;
use Qualimetrix\Analysis\Policy\Baseline\DocumentReading\BaselineLoader;

use Qualimetrix\Analysis\Policy\Baseline\DocumentWriting\BaselineWriter;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdateDisposition;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdater;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdateResult;
use Qualimetrix\Analysis\Policy\Baseline\RunCoverage\RunRuleCoverage;
use Qualimetrix\Core\FileTarget\Publication\PreparedTarget;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineCommand;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineCommandDefinition;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineRunInterface;
use Qualimetrix\Infrastructure\Console\Baseline\LoadedBaselineRun;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `baseline:update` tightens acceptance by default. Its explicit
 * options remove stale entries, add new identities or record a changed
 * exclusion population.
 *
 * The rule is direction-aware and stated over the whole group, not per
 * position: a stored `[40, 100]` whose member at 40 has been repaired is
 * *accepted* as `[100]`, because no level of severity holds more members than
 * before. An element-wise comparison would read rank 0 growing from 40 to 100
 * and decline, leaving a user no way to record an improvement short of
 * `baseline:generate`, which discards every other entry with it.
 *
 * The comparison itself is not made here: {@see BaselineUpdater} calls the
 * same acceptance primitive the ceiling applies at `check` time, so "not more
 * permissive" has one definition in the codebase rather than two that have to
 * be kept in agreement.
 *
 * **Nothing is written when nothing moved.** A no-op command must
 * preserve the file's bytes, and `generated` alone changing would make every
 * scheduled `update` look like a change in version control.
 */
#[AsCommand(
    name: 'baseline:update',
    description: 'Tighten an existing baseline against the current findings',
)]
/** @qmx-threshold coupling.instability 0.913045 -- This subject implements an owner-declared outward protocol with intentionally few incoming readers; the finite boundary preserves visibility of additional dependencies. */
final class BaselineUpdateCommand extends BaselineCommand
{
    public function __construct(
        private readonly BaselineRunInterface $baselineRun,
        private readonly BaselineLoader $loader,
        private readonly BaselineDocumentReader $documentReader,
        private readonly BaselineUpdater $updater,
        private readonly BaselineWriter $writer,
        private readonly RunRuleCoverage $ruleCoverage,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        BaselineCommandDefinition::addBaselineFileArgument($this, 'Path of the baseline file to update in place');
        BaselineCommandDefinition::addMeasuredRunInput($this);

        BaselineCommandDefinition::addScopeOverrideOption($this);
        $this->addOption(BaselineUpdateInvocation::REMOVE_STALE, null, InputOption::VALUE_NONE, 'Also remove every stale entry: nothing is reported for it any more (review whether code or settings changed first)');
        $this->addOption(BaselineUpdateInvocation::ACCEPT_NEW, null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Accept only new identities of an exact channel (repeatable)', []);
        $this->addOption(BaselineUpdateInvocation::RECORD_EXCLUSIONS, null, InputOption::VALUE_NONE, 'Record current exclusions and recapture only affected groups');

        $this->setHelp(
            'Replaces each entry with what its group reports now, but only where that'
            . "\n" . 'is no more permissive than what the entry already accepted. A group'
            . "\n" . 'that worsened is refused and its entry is written back unchanged.' . "\n\n"
            . 'An identity that no longer reports anything is left alone, because a'
            . "\n" . 'loosened threshold silences a finding just as a fix does. Once you have'
            . "\n" . 'checked which it was, remove single entries with'
            . "\n" . '`baseline:cleanup --remove=SELECTOR`, or every stale one in this run with'
            . "\n" . '--remove-stale. The run then prints how many of its entries each channel'
            . "\n" . 'lost; a channel that lost nearly all of them usually means looser settings.'
            . "\n" . 'Entries that were not compared or cannot be applied are never removed here.',
        );
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $baselinePath = CommandLineSpelling::requiredArgument($input, 'baseline');

        $invocation = BaselineUpdateInvocation::requested($input, CommandLineSpelling::options($input, BaselineUpdateInvocation::ACCEPT_NEW));
        $document = $this->documentReader->preflight($baselinePath);

        return $this->withPreparedTarget(
            $document->target,
            $output,
            fn(PreparedTarget $prepared, ?StagedSignalGuard $guard): int => $this->updatePrepared($input, $output, $baselinePath, $document, $invocation, $prepared, $guard),
        );
    }

    private function updatePrepared(InputInterface $input, OutputInterface $output, string $baselinePath, BaselineDocument $document, BaselineUpdateInvocation $invocation, PreparedTarget $prepared, ?StagedSignalGuard $guard): int
    {
        $measured = $invocation->recordsExclusions()
            ? new LoadedBaselineRun($this->baselineRun->measure($input, $output, self::refusingInputFile($document->target)), $this->loader->load($document))
            : $this->measureAgainstBaseline($this->baselineRun, $this->loader, $input, $output, $document);

        $context = $measured->context;

        $result = $invocation->update($this->updater, $measured, $this->ruleCoverage);
        if ($result->writeRefusal !== null) {
            self::report($result, $output);
            throw ConfigurationRefusal::aboutCommandLineInput('--record-exclusions', $result->writeRefusal->description());
        }

        self::report($result, $output);

        $invocation->summarize($result, $output);

        if (!$result->changed) {
            $output->writeln('<info>No entry moved; the baseline is unchanged.</info>');

            return self::SUCCESS;
        }

        $this->writer->write($result->baseline, $document->target, $context->projectRoot, $prepared, $guard === null ? null : $guard->assertNotInterrupted(...));

        $output->writeln(\sprintf('<info>Baseline updated: %s</info>', $baselinePath));

        return self::SUCCESS;
    }

    private static function report(BaselineUpdateResult $result, OutputInterface $output): void
    {
        $counts = [];

        foreach ($result->outcomes as $index => $outcome) {
            $counts[$outcome->disposition->value] = ($counts[$outcome->disposition->value] ?? 0) + 1;
            $output->writeln(self::outcomeLine($result, $index));
        }

        foreach ($result->channelNotes as $channel => $reason) {
            $output->writeln(\sprintf('0 accepted: %s (%s)', $channel, $reason));
        }
        $output->writeln(self::acceptanceSummary($counts));
        $output->writeln(self::dispositionSummary($counts));
    }

    /** @param array<string, int> $counts */
    private static function acceptanceSummary(array $counts): string
    {
        return \sprintf('%d accepted, %d re-recorded', $counts['accepted'] ?? 0, $counts['re-recorded'] ?? 0);
    }

    /** @param array<string, int> $counts */
    private static function dispositionSummary(array $counts): string
    {
        return \sprintf(
            '%d updated, %d unchanged, %d removed, %d not compared, %d refused, %d skipped',
            $counts[BaselineUpdateDisposition::Updated->value] ?? 0,
            $counts[BaselineUpdateDisposition::Unchanged->value] ?? 0,
            $counts[BaselineUpdateDisposition::Removed->value] ?? 0,
            $counts[BaselineUpdateDisposition::NotCompared->value] ?? 0,
            $counts[BaselineUpdateDisposition::Refused->value] ?? 0,
            $counts[BaselineUpdateDisposition::Skipped->value] ?? 0,
        );
    }

    private static function outcomeLine(BaselineUpdateResult $result, int $index): string
    {
        $outcome = $result->outcomes[$index];

        return match ($outcome->disposition) {
            BaselineUpdateDisposition::ReRecorded => self::reRecordedLine($result, $index),
            BaselineUpdateDisposition::Removed => self::removedLine($result, $index),
            BaselineUpdateDisposition::NotCompared => self::notComparedLine($result, $index),
            BaselineUpdateDisposition::Skipped => self::skippedLine($result, $index),
            BaselineUpdateDisposition::Refused => self::refusedLine($result, $index),
            default => \sprintf('  %s  %s', $outcome->disposition->value, $outcome->identity->describe()),
        };
    }

    private static function reRecordedLine(BaselineUpdateResult $result, int $index): string
    {
        $outcome = $result->outcomes[$index];
        return \sprintf(
            '  re-recorded  %s (exclusions changed: %s -> %s)',
            $outcome->identity->describe(),
            $outcome->previousLevel?->describe() ?? '',
            $outcome->currentLevel?->describe() ?? '',
        );
    }

    private static function removedLine(BaselineUpdateResult $result, int $index): string
    {
        $outcome = $result->outcomes[$index];
        return \sprintf(
            '  removed  %s [%s] (%s)',
            $outcome->identity->describe(),
            $outcome->selector === null ? '' : $outcome->selector->value,
            $outcome->reasonCode ?? 'unknown reason',
        );
    }

    private static function notComparedLine(BaselineUpdateResult $result, int $index): string
    {
        $outcome = $result->outcomes[$index];
        $status = match ($outcome->comparisonStatus) {
            'unmeasured' => 'unmeasured: ',
            'outside-coverage' => 'outside coverage: ',
            default => '',
        };
        return \sprintf('  not compared  %s (%s%s)', $outcome->identity->describe(), $status, $outcome->reasonCode ?? 'unknown reason');
    }

    private static function skippedLine(BaselineUpdateResult $result, int $index): string
    {
        $outcome = $result->outcomes[$index];
        return \sprintf('  skipped  %s (%s)', $outcome->identity->describe(), $outcome->reasonCode ?? 'stale: not reported by this run');
    }

    private static function refusedLine(BaselineUpdateResult $result, int $index): string
    {
        $outcome = $result->outcomes[$index];
        $reason = $outcome->refusalReason;
        $label = $reason?->value === 'worsened' ? 'worsened: ' : '';
        return \sprintf('<comment>  refused  %s (%s%s)</comment>', $outcome->identity->describe(), $label, $reason?->description() ?? 'no reason given');
    }
}
