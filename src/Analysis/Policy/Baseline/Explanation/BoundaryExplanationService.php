<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Baseline\Explanation;

use InvalidArgumentException;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelIdentityInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;

use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\Baseline;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineIdentity;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertBaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\RunCoverage\RunRuleCoverage;

/**
 * Builds a {@see BoundaryExplanation} for `bin/qmx baseline:explain`:
 * the effective boundary for a symbol, and where
 * every part of it comes from.
 *
 * Annotation ownership is resolved by exact typed subject. A current
 * finding is the first source even when its occurrence or dependency edge
 * differs from the baseline identity; the repository supplies the same exact
 * subject when no current finding does. Logical projections never invent a
 * declaration subject. Which identities and which subject those are is
 * {@see ExplainedSubject}'s answer, not this class's.
 *
 * @phpstan-import-type SubjectRecord from ExplainedSubject
 *
  * @qmx-threshold coupling.instability 0.894738 -- This subject implements an owner-declared outward protocol with intentionally few incoming readers; the finite boundary preserves visibility of additional dependencies.
 */
final readonly class BoundaryExplanationService
{
    /**
     * @param ChannelIdentityInterface $channels the registry edge from a channel to the rule
     *                                           that produces it — a channel is one name now,
     *                                           and `@qmx-threshold` addresses the producing
     *                                           rule, so the two are joined here rather than
     *                                           read off two halves of a key
     */
    public function __construct(
        private ChannelIdentityInterface $channels,
        private RunRuleCoverage $ruleCoverage,
        private ChannelDeclarationRegistryInterface $declarations,
    ) {}

    /** Impossible subjects can still address stored rows, but never a synthetic boundary. */
    public function inertOnly(string $key, ?FindingChannel $channel, ?Baseline $baseline, BoundaryRunFacts $run): ?BoundaryExplanation
    {
        if (SubjectSpelling::possible($key)) {
            return null;
        }
        $entries = array_values(array_filter($baseline->inertEntries ?? [], static fn(InertBaselineEntry $entry): bool =>
            $entry->subjectKey === $key && ($channel === null || $entry->channelKey === $channel->code)));
        if ($entries === []) {
            $candidate = self::knownSpelling($key, $baseline, $run);
            throw new InvalidArgumentException($candidate === null
                ? \sprintf('"%s" is not a canonical metric subject.', $key)
                : \sprintf('Unknown subject "%s". Canonical spelling: %s.', $key, $candidate));
        }
        return new BoundaryExplanation($key, [], BoundaryExplanationStatus::BaselineOnly, $entries);
    }

    public function explain(
        string $subjectKey,
        ?FindingChannel $channelFilter,
        ?Baseline $baseline,
        BoundaryThresholdSources $thresholds,
        BoundaryRunFacts $run,
    ): BoundaryExplanation {
        $measuredFindings = $run->measuredFindings;
        $identities = ExplainedSubject::identities($subjectKey, $channelFilter, $baseline, $measuredFindings, $run->controls);
        $subjects = ExplainedSubject::index($run->symbolLocations);
        $repositoryRecord = ExplainedSubject::recordFor($subjectKey, $subjects);
        $groups = self::groupsByIdentity($measuredFindings);
        $evidence = (new CurrentBoundaryMeasurement($this->ruleCoverage))->measure($baseline, $identities, $groups, $measuredFindings, $this->declarations, $run->coverage);
        $identityExplanation = new IdentityBoundaryExplanation($this->channels);
        $boundaries = [];
        foreach ($identities as $index => $identity) {
            [$now, $baselineSource] = $evidence[$index];
            $subject = ExplainedSubject::subjectFor($identity, $measuredFindings, $repositoryRecord);
            $boundaries[] = $identityExplanation->explain(
                $identity,
                $groups[$identity->key()] ?? [],
                $subject,
                $thresholds->thresholdOverridesByFile,
                $thresholds->configuredThresholds,
                $now,
                $baselineSource,
            );
        }

        $status = self::statusFor($subjectKey, $baseline, $measuredFindings, $repositoryRecord);
        return new BoundaryExplanation(
            $subjectKey,
            $boundaries,
            $status,
            ExplainedSubject::unidentifiedEntries($subjectKey, $channelFilter, $baseline),
            $status === BoundaryExplanationStatus::Unknown ? self::knownSpelling($subjectKey, $baseline, $run, $subjects) : null,
        );
    }

    /** @param array<string, SubjectRecord>|null $subjects */
    private static function knownSpelling(string $key, ?Baseline $baseline, BoundaryRunFacts $run, ?array $subjects = null): ?string
    {
        $candidate = SubjectSpelling::literal($key);
        if ($candidate === null) {
            return null;
        }
        $record = ExplainedSubject::recordFor($candidate, $subjects ?? ExplainedSubject::index($run->symbolLocations));
        return self::statusFor($candidate, $baseline, $run->measuredFindings, $record) === BoundaryExplanationStatus::Unknown
            ? null : $candidate;
    }

    /**
     * @param list<Finding> $measuredFindings
     * @param ?SubjectRecord $repositoryRecord
     */
    private static function statusFor(
        string $symbolKey,
        ?Baseline $baseline,
        array $measuredFindings,
        ?array $repositoryRecord,
    ): BoundaryExplanationStatus {
        if ($repositoryRecord !== null || array_any(
            $measuredFindings,
            static fn(Finding $finding): bool => $finding->subject->toCanonical() === $symbolKey,
        )) {
            return BoundaryExplanationStatus::Current;
        }

        if ($baseline !== null && (array_any(
            $baseline->entries,
            static fn(BaselineEntry $entry): bool => $entry->identity->subjectKey === $symbolKey,
        ) || array_any(
            $baseline->inertEntries,
            static fn(InertBaselineEntry $entry): bool => $entry->subjectKey === $symbolKey,
        ))) {
            return BoundaryExplanationStatus::BaselineOnly;
        }

        return BoundaryExplanationStatus::Unknown;
    }

    /**
     * The measured findings of each identity, in run order. Built once per
     * explanation: a block of N duplicate copies is N identities, and
     * filtering the whole measured set for each would cost N² identity keys.
     *
     * @param list<Finding> $measuredFindings
     *
     * @return array<string, list<Finding>>
     */
    private static function groupsByIdentity(array $measuredFindings): array
    {
        $groups = [];
        foreach ($measuredFindings as $finding) {
            $groups[BaselineIdentity::forFinding($finding)->key()][] = $finding;
        }

        return $groups;
    }

}
