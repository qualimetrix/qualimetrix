<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Maintenance;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;

use Qualimetrix\Analysis\Policy\Baseline\Contract\BaselineDocument;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\EntrySelector;
use Qualimetrix\Analysis\Policy\Baseline\DocumentAccess\BaselineDocumentReader;
use Qualimetrix\Analysis\Policy\Baseline\DocumentReading\BaselineLoader;
use Qualimetrix\Analysis\Policy\Baseline\DocumentWriting\BaselineWriter;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineCleaner;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineCleanupCandidate;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineCleanupReason;
use Qualimetrix\Analysis\Policy\Baseline\RunCoverage\RunRuleCoverage;
use Qualimetrix\Core\FileTarget\Publication\PreparedTarget;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineCommand;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineCommandDefinition;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineRunInterface;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `baseline:cleanup` — lists the entries nothing reports any more, and
 * removes exactly the ones a user names (ADR 0017).
 *
 * **Absence is not proof.** A loosened threshold, a changed `min_lines`, a
 * rewritten computed formula or an edited layer topology all silence a
 * finding without any code improving, and nothing cheap distinguishes them
 * from a repair. So removal is a user's assertion and never an inference:
 * with no `--remove` this command reports and writes nothing at all — not the
 * file, not its timestamp. This command has no bulk form: its list mixes stale
 * entries with ones the run did not measure or could not read. Stale entries
 * alone can be removed together, by `baseline:update --remove-stale`
 * (ADR 0170).
 *
 * Each candidate is printed with its **selector** — a digest of the complete
 * identity, edge included — because two forbidden edges out of one class on
 * one channel agree on every other component and could not otherwise be told
 * apart on a command line.
 */
#[AsCommand(
    name: 'baseline:cleanup',
    description: 'List baseline entries nothing reports any more, and remove the ones you name',
)]
/** @qmx-threshold coupling.instability 0.913045 -- This subject implements an owner-declared outward protocol with intentionally few incoming readers; the finite boundary preserves visibility of additional dependencies. */
final class BaselineCleanupCommand extends BaselineCommand
{
    private const array FIXED_REASON_DESCRIPTIONS = [
        BaselineCleanupReason::Stale->value => 'nothing reported for this identity',
        BaselineCleanupReason::ExclusionsRemovedPopulation->value => 'this identity belongs to a file newly excluded from analysis',
        BaselineCleanupReason::ProducerDidNotRun->value => 'not measured: this invocation did not run the rule for this channel at this level',
        BaselineCleanupReason::LevelNotDeclared->value => 'level not declared: this channel does not report at the level of this baseline entry',
        BaselineCleanupReason::ChannelNotDeclared->value => 'no rule declares this channel',
        BaselineCleanupReason::ChannelIsConfigurationError->value => 'this channel reports a configuration error and cannot be accepted as debt',
    ];

    public function __construct(
        private readonly BaselineRunInterface $baselineRun,
        private readonly BaselineLoader $loader,
        private readonly BaselineDocumentReader $documentReader,
        private readonly BaselineCleaner $cleaner,
        private readonly BaselineWriter $writer,
        private readonly ChannelDeclarationRegistryInterface $declarations,
        private readonly RunRuleCoverage $ruleCoverage,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        BaselineCommandDefinition::addBaselineFileArgument($this, 'Path of the baseline file to inspect');
        BaselineCommandDefinition::addMeasuredRunInput($this);

        $this->addOption(
            'remove',
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Selector of an entry to remove (repeat for more than one)',
            [],
        );

        BaselineCommandDefinition::addScopeOverrideOption($this);

        $this->setHelp(self::withDocsPointer(
            'Without --remove the command only reports: no entry is removed and the'
            . "\n" . 'file is not touched.' . "\n\n"
            . 'An entry is listed when the run reported nothing for its identity, or'
            . "\n" . 'when the run did not measure its channel at the level of its subject'
            . "\n" . '(--only-rule, --disable-rule, including a selector narrowed to one'
            . "\n" . 'level such as X:namespace, enabled: false, or a level switched off in'
            . "\n" . 'the rule\'s options), when the channel no longer declares the entry\'s'
            . "\n" . 'subject level, or when no rule declares its channel any more,'
            . "\n" . 'or when the entry could not be read at all. None of those proves the'
            . "\n" . 'debt is gone — a loosened threshold silences a finding just as'
            . "\n" . 'effectively as a fix — so removal is always yours to assert, one'
            . "\n" . 'selector at a time. To remove every stale entry after such a review,'
            . "\n" . 'use `baseline:update --remove-stale`.',
        ));
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $baselinePath = CommandLineSpelling::requiredArgument($input, 'baseline');
        // Spelled before the run, parsed after it: a value no command line can
        // write is refused before any work, and a malformed selector is
        // refused beside the candidates it should have been copied from.
        $written = CommandLineSpelling::options($input, 'remove');

        $document = $this->documentReader->preflight($baselinePath);

        return $this->withPreparedTarget(
            $document->target,
            $output,
            fn(PreparedTarget $prepared, ?StagedSignalGuard $guard): int => $this->cleanupPrepared($input, $output, $written, $document, $prepared, $guard),
        );
    }

    /** @param list<string> $written */
    private function cleanupPrepared(InputInterface $input, OutputInterface $output, array $written, BaselineDocument $document, PreparedTarget $prepared, ?StagedSignalGuard $guard): int
    {
        $measured = $this->measureAgainstBaseline($this->baselineRun, $this->loader, $input, $output, $document);

        $context = $measured->context;
        $baseline = $measured->baseline;

        $candidates = $this->cleaner->candidates(
            $baseline,
            $context->findings(),
            $this->declarations,
            $this->ruleCoverage->classify(array_map(
                static fn($entry) => $entry->identity,
                $baseline->entries,
            )),
            $context->coverage,
        );
        self::reportCandidates($candidates, $output);

        $selectors = self::readSelectors($written);

        if ($selectors === []) {
            $output->writeln('<info>Nothing removed: pass --remove=SELECTOR for each entry you want gone.</info>');

            return self::SUCCESS;
        }

        $removal = $this->cleaner->remove($baseline, $selectors);

        foreach ($removal->notFound as $selector) {
            $output->writeln(\sprintf('<comment>No entry with selector %s; nothing removed for it.</comment>', $selector->value));
        }

        foreach ($removal->ambiguous as $selector) {
            $output->writeln(\sprintf(
                '<comment>Selector %s matches more than one entry; left alone rather than guessed.</comment>',
                $selector->value,
            ));
        }

        if ($removal->removed === []) {
            $output->writeln('<info>Nothing removed; the baseline is unchanged.</info>');

            return self::SUCCESS;
        }

        $this->writer->write($removal->baseline, $document->target, $context->projectRoot, $prepared, $guard === null ? null : $guard->assertNotInterrupted(...));

        self::reportRemoval($baseline->totalCount() - $removal->baseline->totalCount(), $removal->baseline->count(), $removal->baseline->totalCount(), $output);

        return self::SUCCESS;
    }

    private static function reportRemoval(int $removed, int $remaining, int $includingInert, OutputInterface $output): void
    {
        $output->writeln(\sprintf(
            '<info>Removed %d entr%s; %d remain%s (%d including entries that cannot be applied).</info>',
            $removed,
            $removed === 1 ? 'y' : 'ies',
            $remaining,
            $remaining === 1 ? 's' : '',
            $includingInert,
        ));
    }

    /**
     * `false` when some `--remove` value is not a selector at all.
     *
     * A malformed selector aborts the whole invocation instead of being
     * skipped: the user asked for a set of removals, and silently performing
     * the subset that parsed is how a typo turns into "it worked" over a file
     * that lost the wrong lines.
     *
     * @param list<string> $raw the `--remove` values as written
     *
     * @return list<EntrySelector>
     */
    private static function readSelectors(array $raw): array
    {
        $selectors = [];
        $invalid = [];

        foreach ($raw as $value) {
            $selector = EntrySelector::tryFromString($value);

            if ($selector === null) {
                $invalid[] = $value;

                continue;
            }

            $selectors[] = $selector;
        }

        if ($invalid !== []) {
            throw ConfigurationRefusal::aboutCommandLineInput(
                '--remove',
                \sprintf(
                    'Not entry selectors (expected %d hexadecimal characters, as printed above): %s',
                    EntrySelector::LENGTH,
                    implode(', ', $invalid),
                ),
            );
        }

        return $selectors;
    }

    /**
     * @param list<BaselineCleanupCandidate> $candidates
     */
    private static function reportCandidates(array $candidates, OutputInterface $output): void
    {
        if ($candidates === []) {
            $output->writeln('<info>No entry is a removal candidate.</info>');

            return;
        }

        $output->writeln(\sprintf(
            '<info>%d entr%s could be removed:</info>',
            \count($candidates),
            \count($candidates) === 1 ? 'y' : 'ies',
        ));

        foreach ($candidates as $candidate) {
            $output->writeln(\sprintf(
                '  %s  %s  (%s)',
                $candidate->selector->value,
                $candidate->description,
                self::describeReason($candidate),
            ));
        }
    }

    private static function describeReason(BaselineCleanupCandidate $candidate): string
    {
        if ($candidate->reason === BaselineCleanupReason::Inert) {
            return 'cannot be applied: ' . ($candidate->inertReason?->description() ?? 'unreadable');
        }

        return self::FIXED_REASON_DESCRIPTIONS[$candidate->reason->value]
            ?? throw new LogicException('Unknown baseline cleanup reason.');
    }
}
