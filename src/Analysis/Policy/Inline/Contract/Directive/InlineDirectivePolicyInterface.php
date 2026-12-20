<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Inline\Contract\Directive;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication;
use Qualimetrix\Analysis\Finding\Contract\Channel\LevelActivity;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\SubjectCoverageFacts;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression;
use Qualimetrix\Analysis\Policy\Inline\Contract\Threshold\ThresholdDiagnostic;
use Qualimetrix\Core\Path\RelativePath;

/**
 * The run state of this capability's own subject: the inline directives an
 * analysed run actually carried, and what became of them.
 *
 * Run prepares it once per run from the collection phase's controls, exactly
 * as it prepares the layer policy from the run's graph, and asks it once more
 * after rule execution for the half of the answer that only the produced
 * findings can give.
 *
 * **Why the names live on a contract.** Every channel below is emitted under
 * a `ruleName` of its own, none of which is any rule class's `NAME` — the
 * same arrangement the layer policy uses for its diagnostics. A
 * cross-owner consumer (the composition root, a fixture, a report) must be
 * able to name one without importing the rule, so the literals live here and
 * the rule refers to them.
 *
 * The channels answer the three states an authored directive can be in:
 *
 * - it does not address a unit this directive can address — a configuration
 *   error, reported on {@see UNRESOLVED_DIRECTIVE_NAME} or, when the name
 *   does resolve to a rule that simply cannot be retuned, on
 *   {@see UNSUPPORTED_THRESHOLD_NAME}. Malformed values are the same kind of
 *   mistake and keep {@see INVALID_THRESHOLD_NAME};
 * - it is well formed but did nothing this run — ordinary debt cleanup,
 *   reported on {@see UNUSED_DIRECTIVE_NAME};
 * - it is well formed and did something — silence.
 */
interface InlineDirectivePolicyInterface
{
    /**
     * The rule that owns all four channels. It is a producer name, not a
     * channel: nothing is ever emitted under it.
     */
    public const string PRODUCER_RULE_NAME = 'annotation.directive';

    /** Only while following an addressed rule whose evidence is available. */
    public const array GRAPH_ONLY_FOLLOWERS = [self::PRODUCER_RULE_NAME];

    /** A directive naming something this directive cannot address. */
    public const string UNRESOLVED_DIRECTIVE_NAME = 'annotation.unresolved-directive';

    /** A threshold directive naming a rule that declares no override support. */
    public const string UNSUPPORTED_THRESHOLD_NAME = 'annotation.unsupported-threshold';

    /** A threshold directive whose values do not parse or do not validate. */
    public const string INVALID_THRESHOLD_NAME = 'annotation.invalid-threshold';

    /** A well-formed suppression that suppressed nothing this run. */
    public const string UNUSED_DIRECTIVE_NAME = 'annotation.unused-directive';

    /**
     * Replaces the whole of the previous run's state, the reporting gate
     * included. There is no separate clearing operation: a run that prepares
     * nothing prepares an empty set through this same call, and a second way
     * to empty the store was only ever used to hide it from a caller.
     *
     * @param array<string, list<Suppression>> $suppressions file => directives
     * @param array<string, list<ThresholdOverride>> $thresholdOverrides file => directives
     * @param array<string, list<ThresholdDiagnostic>> $thresholdDiagnostics file => diagnostics
     */
    public function prepare(array $suppressions, array $thresholdOverrides, array $thresholdDiagnostics): void;

    /**
     * What each authored suppression did this run, as values rather than as
     * findings.
     *
     * The same accounting {@see auditDirectiveUsage()} projects into the
     * `annotation.unused-directive` channel, handed over whole. Two
     * computations of "did this annotation do anything" would be two chances
     * to disagree about one directive.
     *
     * Unlike the channel, this answer is not gated on the owning rule having
     * run at all: a channel is a rule's output, while a verdict is what a
     * caller asked for directly. Nor is it gated on the producer being
     * selected — the run prepares its directives either way, because what is
     * prepared is the author's own record and not the rule's state.
     *
     * `$producedFindings` carries what the rules produced. The channel a run
     * assembles *after* rule execution is deliberately not part of it: a
     * suppression may not address that channel at all, so adding it could only
     * widen the universe past anything a verdict is judged against.
     *
     * The threshold half of the same question costs one rule execution per
     * annotation and is answered by
     * {@see ThresholdDirectiveAuditInterface} instead.
     *
     * @param list<Finding> $producedFindings everything the rules produced this run, before the
     *                                        per-rule exclusion ledger and the channel selection
     *
     * @return list<DirectiveVerdict>
     */
    public function directiveVerdicts(array $producedFindings, LevelActivity $levelActivity, SubjectCoverageFacts $subjectCoverage): array;

    /**
     * The findings only the produced set can justify: suppressions that
     * addressed something real and still matched nothing.
     *
     * Answers an empty list unless the owning rule ran and was enabled — the
     * rule is the single switch, so `--disable-rule` and `enabled: false`
     * both silence this without a second one.
     *
     * @param list<Finding> $findings everything the rules produced this run
     *
     * @return array{findings: list<Finding>, population: JudgedPopulation, unmeasuredFiles: list<RelativePath>} When the audit is selected, every file with an unmeasured suppression, including disabled producers, regardless of the example limit. These gaps affect file counts only.
     */
    public function auditDirectiveUsage(array $findings, LevelActivity $levelActivity, SubjectCoverageFacts $subjectCoverage, ChannelPublication $publication): array;
}
