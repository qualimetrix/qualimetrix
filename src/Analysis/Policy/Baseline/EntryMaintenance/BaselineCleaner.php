<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Policy\Baseline\Ceiling\BaselineCeilingStage;
use Qualimetrix\Analysis\Policy\Baseline\Contract\CeilingOutcome;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\Baseline;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineIdentity;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\EntrySelector;

use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertBaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertEntryReason;
use Qualimetrix\Analysis\Policy\Baseline\Contract\RunCoverage;
use Qualimetrix\Analysis\Policy\Baseline\RunCoverage\RunCoverageGap;
use Qualimetrix\Analysis\Policy\Baseline\RunCoverage\RunRuleCoverage;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Time\ClockInterface;

/**
 * `baseline:cleanup`'s two halves: listing removal candidates, and removing
 * exactly the ones a user named.
 *
 * **`cleanup` never removes on its own.** {@see candidates()} only reports;
 * calling it changes nothing. Only {@see remove()}, given an explicit,
 * non-empty list of selectors, writes anything — and it removes precisely
 * those selectors and nothing else. There is no "remove everything listed"
 * method, because the list {@see candidates()} returns mixes stale entries
 * with ones that were not measured or cannot be read, and only the first kind
 * has been compared with the code. Removing every stale entry at once is
 * {@see BaselineUpdater::updateRemovingStale()}.
 *
  * @qmx-threshold coupling.instability 0.88889 -- This subject implements an owner-declared outward protocol with intentionally few incoming readers; the finite boundary preserves visibility of additional dependencies.
 */
final readonly class BaselineCleaner
{
    public function __construct(
        private ClockInterface $clock,
    ) {}

    /**
     * Every entry `cleanup` would offer to remove, with its reason and
     * selector. A valid entry is offered when absent from a measured run,
     * when its channel-level pair was not measured or is no longer declared,
     * when its channel is no longer declared, or when its channel reports a
     * configuration error and may never be accepted. An invocation filter
     * cannot make a namespace outside the configured selection a candidate.
     * Every inert entry
     * is offered too, since it already has a selector and the user is
     * entitled to delete an unreadable line.
     *
     * A valid entry whose channel is no longer declared is reported as
     * {@see BaselineCleanupReason::ChannelNotDeclared} rather than
     * {@see BaselineCleanupReason::Stale}, even though such an entry is
     * always stale too — a channel no rule declares can never produce a
     * measured finding. The two reasons are not independent for that entry,
     * and the more specific, more permanent cause is the more useful answer.
     *
     * @param list<Finding> $measured the run's measured set
     * @param array<string, RunCoverageGap> $coverageGaps identities this run
     *                                                    could not publish, as {@see RunRuleCoverage} answers them
     *
     * @return list<BaselineCleanupCandidate>
     */
    public function candidates(
        Baseline $baseline,
        array $measured,
        ChannelDeclarationRegistryInterface $declarations,
        array $coverageGaps,
        RunCoverage $coverage,
    ): array {
        $judgement = (new BaselineCeilingStage($baseline, $declarations, $coverage, $coverageGaps))->judgeAll($measured);

        $candidates = [];

        foreach ($baseline->entries as $entry) {
            $reason = self::candidateReason($entry, $baseline, $declarations, $judgement, $coverage);
            if ($reason === BaselineCleanupReason::ProducerDidNotRun
                && ($coverageGaps[$entry->identity->key()] ?? null)?->outsideSelection() === true) {
                continue;
            }
            if ($reason !== null) {
                $candidates[] = self::candidate($entry, $reason);
            }
        }

        foreach ($baseline->inertEntries as $inert) {
            $candidates[] = new BaselineCleanupCandidate(
                $inert->selector,
                $inert->describe(),
                BaselineCleanupReason::Inert,
                $inert->reason,
            );
        }

        return $candidates;
    }

    private static function candidate(BaselineEntry $entry, BaselineCleanupReason|InertEntryReason $reason): BaselineCleanupCandidate
    {
        return new BaselineCleanupCandidate(
            $entry->selector(),
            $entry->identity->describe(),
            $reason instanceof InertEntryReason ? BaselineCleanupReason::Inert : $reason,
            $reason instanceof InertEntryReason ? $reason : null,
        );
    }

    private static function candidateReason(BaselineEntry $entry, Baseline $baseline, ChannelDeclarationRegistryInterface $declarations, CeilingOutcome $judgement, RunCoverage $coverage): BaselineCleanupReason|InertEntryReason|null
    {
        $declaration = $declarations->declarationFor($entry->identity->channel);
        if ($declaration === null) {
            return BaselineCleanupReason::ChannelNotDeclared;
        }
        if ($declaration->isChangeEvent()) {
            return InertEntryReason::ChangeEventChannel;
        }
        if ($declaration->isConfigurationError()) {
            return BaselineCleanupReason::ChannelIsConfigurationError;
        }
        if (!\in_array(MetricSubject::levelOfCanonical($entry->identity->subjectKey), $declaration->levels, true)) {
            return BaselineCleanupReason::LevelNotDeclared;
        }
        if (\in_array($judgement->reasonFor($entry->identity), ['outside-coverage', 'exclusions-differ'], true)
            && ExclusionRemovedPopulation::proves($entry, $baseline, $coverage)) {
            return BaselineCleanupReason::ExclusionsRemovedPopulation;
        }

        return match ($judgement->statusFor($entry->identity)) {
            'stale' => BaselineCleanupReason::Stale,
            'unmeasured' => BaselineCleanupReason::ProducerDidNotRun,
            default => null,
        };
    }

    /**
     * Removes exactly the named entries — valid or inert — and reports which
     * selectors matched one removable identity, which matched none, and which
     * matched unrelated entries and were therefore left alone. An empty
     * `$selectors` list changes nothing but still stamps a fresh `generated`
     * — callers implementing "no `--remove` given" as "report and change
     * nothing" do so by not calling this method at all, not by calling
     * it with an empty list.
     *
     * @param list<EntrySelector> $selectors
     */
    public function remove(Baseline $baseline, array $selectors): BaselineCleanupRemoval
    {
        $bySelector = $this->indexBySelector($baseline);

        $toRemoveEntries = [];
        $toRemoveInert = [];
        $removed = [];
        $notFound = [];
        $ambiguous = [];
        /** @var array<string, true> $seenSelectors */
        $seenSelectors = [];

        foreach ($selectors as $selector) {
            if (isset($seenSelectors[$selector->value])) {
                continue;
            }

            $seenSelectors[$selector->value] = true;
            $matches = $bySelector[$selector->value] ?? [];

            if ($matches === []) {
                $notFound[] = $selector;

                continue;
            }

            if (\count($matches) > 1 && !self::oneDuplicateIdentity($matches, $selector)) {
                $ambiguous[] = $selector;

                continue;
            }

            foreach ($matches as $match) {
                if ($match instanceof BaselineEntry) {
                    $toRemoveEntries[] = $match;
                } else {
                    $toRemoveInert[] = $match;
                }
            }

            $removed[] = $selector;
        }

        $entries = array_values(array_filter(
            $baseline->entries,
            static fn(BaselineEntry $entry): bool => !\in_array($entry, $toRemoveEntries, true),
        ));

        $inertEntries = array_values(array_filter(
            $baseline->inertEntries,
            static fn(InertBaselineEntry $entry): bool => !\in_array($entry, $toRemoveInert, true),
        ));

        $updated = new Baseline(
            generated: $this->clock->now(),
            scope: $baseline->scope,
            entries: $entries,
            exclusions: $baseline->exclusions,
            inertEntries: $inertEntries,
            sourceContentHash: $baseline->sourceContentHash,
        );

        return new BaselineCleanupRemoval($updated, $removed, $notFound, $ambiguous);
    }

    /** @param list<BaselineEntry|InertBaselineEntry> $matches */
    private static function oneDuplicateIdentity(array $matches, EntrySelector $selector): bool
    {
        $identity = $matches[0] instanceof InertBaselineEntry ? $matches[0]->identity : null;
        if ($identity === null || $identity->selector()->value !== $selector->value) {
            return false;
        }

        foreach ($matches as $match) {
            if (!self::sameDuplicateContender($match, $identity, $selector)) {
                return false;
            }
        }

        return true;
    }

    private static function sameDuplicateContender(BaselineEntry|InertBaselineEntry $match, BaselineIdentity $identity, EntrySelector $selector): bool
    {
        // A retired closure entry was relabelled after its duplicate verdict,
        // so retired contenders of one identity are still duplicates.
        return $match instanceof InertBaselineEntry
            && \in_array($match->reason, [InertEntryReason::DuplicateIdentity, InertEntryReason::RetiredClosureIdentity], true)
            && $match->identity !== null
            && $match->identity->equals($identity)
            && $match->selector->value === $selector->value;
    }

    /**
     * Every entry — valid or inert — keyed by its selector, built on demand
     * for this call only. `Baseline` itself no longer carries this index: on
     * the `check` path nothing reads it, yet building it still hashes every
     * entry's identity, so it lived as pure per-run cost for callers that
     * never removed anything.
     *
     * Returns lists, not single entries, because the digest is not a proof of
     * uniqueness (see {@see EntrySelector}).
     *
     * @return array<string, list<BaselineEntry|InertBaselineEntry>>
     */
    private function indexBySelector(Baseline $baseline): array
    {
        $bySelector = [];

        foreach ($baseline->entries as $entry) {
            $bySelector[$entry->selector()->value][] = $entry;
        }

        foreach ($baseline->inertEntries as $inert) {
            $bySelector[$inert->selector->value][] = $inert;
        }

        return $bySelector;
    }
}
