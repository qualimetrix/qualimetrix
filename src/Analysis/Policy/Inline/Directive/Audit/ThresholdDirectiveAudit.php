<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Inline\Directive\Audit;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Finding\Contract\Threshold\LimitWatch;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveEffect;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveSweepScope;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveUnmeasurableReason;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveVerdict;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\ThresholdDirectiveAuditInput;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\ThresholdDirectiveAuditInterface;
use Qualimetrix\Analysis\Policy\Inline\Directive\RefusedDirectives;

/**
 * The threshold half of the inline-directive subject, answered by difference
 * of outcome.
 *
 * Each authored directive is removed on its own and the rules are executed
 * again over the context the run already prepared; what the two executions
 * produced is compared after removing Git change events from both sides.
 *
 * Outcome alone cannot tell a guard nothing has reached from a leftover, so
 * where the outcomes agree the limits the two executions judged the
 * directive's subjects against are compared too. Both executions are the ones
 * the outcome already needs; {@see LimitWatch} only listens to them.
 *
 * The method's own assumption — that re-executing the rules on an unchanged
 * context reproduces the run — is not taken on trust. A sweep begins and ends
 * with the full override set, and both control passes must reproduce the
 * baseline exactly; a drift between them is shared state in the rules, which
 * invalidates every verdict rather than any one directive.
 *
 * **A counterfactual executes only the rule the directive addresses**, unless
 * the caller asked for {@see DirectiveSweepScope::Full}. A directive names one
 * rule by exact name, so the other rules would be executed only to be compared
 * against themselves. Two things keep the narrowing honest and both are here
 * rather than in a comment: the baseline a counterfactual is compared against
 * is taken by the same narrowing ({@see reference()}), and a rule executed on
 * its own must reproduce what it produced inside the whole run
 * ({@see assertNarrowingChangedNothing()}). Neither sees a directive of one
 * rule moving a finding of another: a narrowed sweep never executes the other
 * rule, so no comparison here contains it. `Full` compares the two scopes
 * verdict for verdict, not finding for finding, and is silent exactly where a
 * moved finding does not cross a verdict's own category — see
 * `docs/adr/0040-narrow-directive-sweep.md` for what that bound does and does
 * not cover. What holds the claim up is structural, not measured: **a rule
 * cannot read another rule's directive.** Inside the rule layer,
 * {@see AnalysisContext::getThresholdOverride()} is the only accessor a rule
 * calls, and every call site passes the calling rule's own name — held by
 * `ThresholdOverrideOwnRuleNameGuardTest`, which reddens on a foreign name.
 * That guard also names this class as one of two legitimate direct readers of
 * the override map: it reads and rewrites `$input->baseline->thresholdOverrides`
 * below to build each counterfactual, which is the map's owning subject doing
 * its job, not a rule reading a neighbour's directive. The exception is
 * exercised, not stated — the guard sees this read and reddens on it the moment
 * the name is removed from its list.
 *
 * **This is the one caller that makes
 * {@see \Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface::execute()}'s
 * narrowing parameter safe by construction, not merely by contract.** Every
 * name this class passes as `$restrictToProducer` comes from an authored
 * `@qmx-threshold`'s own rule name ({@see narrowedTo()}), and a classless
 * producer of the computed-metric family can never own one —
 * `ComputedMetricChannelFamily::SUPPORTS_THRESHOLD_OVERRIDE` is `false` for
 * all seven, refused earlier by {@see RefusedDirectives::threshold()}
 * before a name ever reaches `execute()`. The execution publication
 * projection's own half of the narrowed result — the per-channel filter — is
 * likewise never read here: {@see without()} reads only `->produced`. A second caller
 * narrowing for a different reason would need to revisit both assumptions.
 */
final readonly class ThresholdDirectiveAudit implements ThresholdDirectiveAuditInterface
{
    private ThresholdDirectiveEligibility $eligibility;

    public function __construct(
        private RuleConfigurationInterface $ruleConfiguration,
        private RefusedDirectives $refused,
    ) {
        $this->eligibility = new ThresholdDirectiveEligibility($ruleConfiguration);
    }

    public function verdicts(ThresholdDirectiveAuditInput $input): array
    {
        $groups = self::groupByAuthoredSite($input->baseline->thresholdOverrides);

        $judged = [];
        $measurable = [];

        foreach ($groups as $group) {
            if ($this->refused->threshold($group->file, $group->bindings[0]) !== null) {
                continue;
            }
            $reason = $this->eligibility->reason(
                $group->bindings,
                $input->baselineResult->levelActivity,
            );

            if ($reason === null) {
                $measurable[] = $group;

                continue;
            }

            $judged[] = new MaskingOutcome($group, DirectiveEffect::Unmeasured, $reason, null);
        }

        if ($judged === [] && $measurable === []) {
            return [];
        }
        $produced = $this->auditable($input->baselineResult->produced);

        return self::report([...$judged, ...$this->sweep($input, $measurable, $produced)], $produced);
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    private function auditable(array $findings): array
    {
        $declarations = $this->ruleConfiguration->channelUniverse()->staticDeclarations();

        return array_values(array_filter(
            $findings,
            static fn(Finding $finding): bool => ($declarations[$finding->code] ?? null)?->isChangeEvent() !== true,
        ));
    }

    /**
     * One removal per authored directive, bracketed by the control that says
     * the removals mean anything at all.
     *
     * @param list<AuthoredDirectiveGroup> $measurable
     * @param list<Finding> $produced
     *
     * @return list<MaskingOutcome>
     */
    private function sweep(ThresholdDirectiveAuditInput $input, array $measurable, array $produced): array
    {
        if ($measurable === []) {
            return [];
        }

        $baseline = ExecutionFingerprint::of($produced);
        // A full sweep has no reference execution of its own: this pass is the
        // one that runs every rule with every directive in force.
        $everyLimit = AuthoredDirectiveGroup::watchOver($measurable);
        $this->assertReproducible($input, $baseline, 'before', $everyLimit);

        $references = [];
        $removals = [];
        foreach ($measurable as $group) {
            $references[$group->rule] ??= $input->sweep === DirectiveSweepScope::Full
                ? [$baseline, $everyLimit]
                : $this->reference($input, $group->rule, $measurable, $produced);
            $removals[] = $this->removal($input, $group, ...$references[$group->rule]);
        }

        $judged = [];
        foreach ($measurable as $index => $group) {
            [$effect, $comparison] = $removals[$index];
            $maskedBy = $effect === DirectiveEffect::Inert
                ? $this->maskedBy($input, $measurable, $index)
                : null;

            $judged[] = match (true) {
                $maskedBy !== null => new MaskingOutcome($group, DirectiveEffect::Unmeasured, DirectiveUnmeasurableReason::Masked, $maskedBy),
                $comparison !== null => self::unreached($group, $comparison, $measurable, $produced),
                default => new MaskingOutcome($group, $effect, null, null),
            };
        }

        $this->assertReproducible($input, $baseline, 'after');

        return $judged;
    }

    /**
     * What removing one directive did to the outcome, and to the limits where
     * the outcome stood still.
     *
     * @return array{DirectiveEffect, ?LimitComparison}
     */
    private function removal(
        ThresholdDirectiveAuditInput $input,
        AuthoredDirectiveGroup $group,
        ExecutionFingerprint $reference,
        LimitWatch $limits,
    ): array {
        $limitsWithout = AuthoredDirectiveGroup::watchOver([$group]);
        $effect = $reference->compareTo(
            ExecutionFingerprint::of($this->without($input, [$group], self::narrowedTo($input, $group->rule), $limitsWithout)),
        );

        return [$effect, $effect === DirectiveEffect::Inert ? LimitComparison::of($group, $limits, $limitsWithout) : null];
    }

    /**
     * A limit nothing has reached yet and a limit nothing needs any more leave
     * the same outcome; only the limits themselves separate them.
     *
     * @param list<AuthoredDirectiveGroup> $measurable
     * @param list<Finding> $produced
     */
    private static function unreached(
        AuthoredDirectiveGroup $group,
        LimitComparison $comparison,
        array $measurable,
        array $produced,
    ): MaskingOutcome {
        if (!$comparison->onlyTightens()) {
            return new MaskingOutcome($group, DirectiveEffect::Inert, null, null, $comparison->explain($group, $measurable));
        }

        // Where the rule publishes no boundary, "not reached" cannot be told
        // from "already passed", so the promise is not confirmed.
        return new MaskingOutcome(
            $group,
            self::boundaryObservable($group, $produced) ? DirectiveEffect::Guard : DirectiveEffect::Inert,
            null,
            null,
        );
    }

    /**
     * Every finding the rules produced with the given authored directives —
     * all of their bindings — taken out of the context.
     *
     * The context is rebuilt rather than mutated because it is `final
     * readonly`; everything expensive in it (metrics, graph, namespace tree) is
     * carried over by reference, so the copy costs nothing and the rules see
     * the same measured world with one annotation missing.
     *
     * @param list<AuthoredDirectiveGroup> $groups
     *
     * @return list<Finding>
     */
    private function without(
        ThresholdDirectiveAuditInput $input,
        array $groups,
        ?string $restrictToProducer = null,
        ?LimitWatch $watch = null,
    ): array {
        $overrides = $input->baseline->thresholdOverrides;

        foreach ($groups as $group) {
            // The map's own key, not a second spelling of it: every key the run
            // produced is already normalized, so the path the group holds
            // converts back to the bucket the run filled.
            $key = $group->file->value();
            $overrides[$key] = array_values(array_filter(
                $overrides[$key] ?? [],
                static fn(ThresholdOverride $override): bool => $override->line !== $group->line
                    || $override->rulePattern !== $group->rule,
            ));
        }

        $result = $input->executor->execute(new AnalysisContext(
            metrics: $input->baseline->metrics,
            dependencyGraph: $input->baseline->dependencyGraph,
            namespaceTree: $input->baseline->namespaceTree,
            thresholdOverrides: $overrides,
            // The counterfactual must be the same run with one directive
            // removed. A scope-conditioned channel that spoke in the baseline
            // and fell silent here would read as the directive's doing.
            projectScope: $input->baseline->projectScope,
            collectionComplete: $input->baseline->collectionComplete,
        ), $restrictToProducer, $watch);

        return $this->auditable($result->produced);
    }

    /**
     * The producer a counterfactual for this rule may execute, or null when
     * the sweep was asked for the full rule layer.
     */
    private static function narrowedTo(ThresholdDirectiveAuditInput $input, string $rule): ?string
    {
        return $input->sweep === DirectiveSweepScope::Narrow ? $rule : null;
    }

    /**
     * The run every narrowed counterfactual for this rule is compared against.
     *
     * **Both sides of a comparison must be measured the same way.** Under a
     * narrowed sweep the counterfactual executes one producer, so the baseline
     * it is compared against is that same producer executed the same way — not
     * the full run projected onto the rule's name. A projection would compare
     * a run against a filtered other run and read every difference in how the
     * two were produced as the work of a directive.
     *
     * Taken once per rule and reused across its directives: it is the same run
     * every time, and the sweep's whole point is to stop paying for executions
     * that answer nothing.
     *
     * @param list<AuthoredDirectiveGroup> $measurable
     * @param list<Finding> $produced
     *
     * @return array{ExecutionFingerprint, LimitWatch}
     */
    private function reference(
        ThresholdDirectiveAuditInput $input,
        string $rule,
        array $measurable,
        array $produced,
    ): array {
        // Watching the other rules costs nothing: they do not run here.
        $watch = AuthoredDirectiveGroup::watchOver($measurable);

        // Through the same narrowing the counterfactuals use, and not a second
        // expression that happens to spell it the same way: "both sides are
        // measured alike" has to be one decision, or it is two that can part.
        $narrowed = $this->without($input, [], self::narrowedTo($input, $rule), $watch);
        $this->assertNarrowingChangedNothing($produced, $narrowed, $rule);

        return [ExecutionFingerprint::of($narrowed), $watch];
    }

    /**
     * The third control, and the one that only a narrowed sweep needs: a rule
     * executed on its own produced what it produced inside the whole run.
     *
     * It is what stands between the narrowing and a silent lie. The narrowing
     * assumes a rule's output does not depend on its neighbours having run;
     * where that fails, every verdict for the rule is measured against a
     * baseline the run never had, and each one would still look perfectly
     * ordinary. The comparison costs nothing — the full baseline is already in
     * hand.
     *
     * **What it can and cannot see.** It sees a rule that behaves differently
     * in isolation. It does **not** see removing a directive of rule X moving
     * a finding of rule Y: a narrowed sweep never executes Y, so neither side
     * of that comparison contains it. That claim is measured by sweeping the
     * tree both ways and comparing verdicts — the control the `Full` scope
     * exists for.
     *
     * The names compared are those the narrowed run produced plus the
     * addressed rule itself, so a rule that produced nothing in isolation
     * while producing findings in the full run is caught rather than filtered
     * out of its own control.
     *
     * @param list<Finding> $produced
     * @param list<Finding> $narrowed
     */
    private function assertNarrowingChangedNothing(
        array $produced,
        array $narrowed,
        string $rule,
    ): void {
        $names = [$rule => true];
        foreach ($narrowed as $finding) {
            $names[$finding->ruleName] = true;
        }

        $expected = array_values(array_filter(
            $produced,
            static fn(Finding $finding): bool => isset($names[$finding->ruleName]),
        ));

        $narrowedFingerprint = ExecutionFingerprint::of($narrowed);
        $expectedFingerprint = ExecutionFingerprint::of($expected);

        if ($narrowedFingerprint->reproduces($expectedFingerprint)) {
            return;
        }

        throw new LogicException(\sprintf(
            'Executing "%s" on its own did not reproduce what it produced in the full run: %s.'
            . ' A threshold directive cannot be judged against a baseline the run never had, so the'
            . ' narrowed sweep is refused; the disagreement is shared state between rules, not a'
            . ' statement about any directive.',
            $rule,
            implode(', ', $expectedFingerprint->disagreementWith($narrowedFingerprint)),
        ));
    }

    /**
     * The control the whole method rests on: executing the rules again on the
     * unchanged context reproduces the run.
     *
     * Run twice per sweep, before the first removal and after the last one,
     * because a single control cannot see state a rule accumulates across the
     * executions between them.
     */
    private function assertReproducible(
        ThresholdDirectiveAuditInput $input,
        ExecutionFingerprint $baseline,
        string $pass,
        ?LimitWatch $watch = null,
    ): void {
        // Through `without()` with nothing removed, not through the original
        // context: the counterfactual passes execute against a rebuilt context,
        // and a control that skips the rebuilding controls a different path
        // from the one it is vouching for.
        $repeat = ExecutionFingerprint::of($this->without($input, [], watch: $watch));

        if ($repeat->reproduces($baseline)) {
            return;
        }

        throw new LogicException(\sprintf(
            'Re-executing the rules on the unchanged context did not reproduce the run (%s the sweep):'
            . ' %s. Threshold directives cannot be judged by difference of outcome while a rule carries'
            . ' state across executions.',
            $pass,
            implode(', ', $baseline->disagreementWith($repeat)),
        ));
    }

    /**
     * The verdicts, once every removal has been judged: boundary observability
     * read off the baseline, and the whole list in the order an author reads a
     * tree.
     *
     * @param list<MaskingOutcome> $judged
     * @param list<Finding> $produced
     *
     * @return list<DirectiveVerdict>
     */
    private static function report(array $judged, array $produced): array
    {
        $verdicts = [];

        foreach ($judged as $entry) {
            $verdicts[] = new DirectiveVerdict(
                site: $entry->group->site(),
                effect: $entry->effect,
                reason: $entry->reason,
                maskedBy: $entry->maskedBy?->site(),
                boundaryObservable: $entry->effect === DirectiveEffect::Overrun
                    || self::boundaryObservable($entry->group, $produced),
                limit: $entry->limit,
            );
        }

        usort(
            $verdicts,
            static fn(DirectiveVerdict $left, DirectiveVerdict $right): int
                => [$left->site->file->value(), $left->site->line, $left->site->form, $left->site->target]
                <=> [$right->site->file->value(), $right->site->line, $right->site->form, $right->site->target],
        );

        return $verdicts;
    }

    /**
     * The directive that makes this one's removal invisible, or null.
     *
     * The coalition reasoning — which neighbours overlap, whether the
     * coalition without them is inert, and which one of several is doing the
     * hiding — is a subject of its own, answered by {@see DirectiveMaskingCoalition}
     * rather than here. What stays here is the one thing that class cannot
     * do itself: execute a counterfactual against the run this sweep owns.
     *
     * Every masker is a directive of the same rule by construction
     * ({@see DirectiveMaskingCoalition}'s own overlap test), so the narrowing
     * that serves the directive serves the whole coalition.
     *
     * @param list<AuthoredDirectiveGroup> $measurable
     */
    private function maskedBy(
        ThresholdDirectiveAuditInput $input,
        array $measurable,
        int $index,
    ): ?AuthoredDirectiveGroup {
        $restrictToProducer = self::narrowedTo($input, $measurable[$index]->rule);

        $coalition = new DirectiveMaskingCoalition(
            fn(array $groups, ?string $forProducer): array => $this->without($input, $groups, $forProducer),
        );

        return $coalition->maskedBy($measurable, $index, $restrictToProducer);
    }

    /**
     * Whether an unfulfilled promise would have been visible here at all.
     *
     * False when the addressed rule reported on a subject this
     * directive covers and published no boundary with the finding: the
     * fingerprint of such a rule cannot move when only the boundary moves, so
     * an `Inert` verdict there is indistinguishable from a boundary the
     * measured value had already passed. Nine of the twenty-seven rule files
     * publish no boundary and four of those support overrides; the flag is
     * read off the findings rather than off a list of those four names, which
     * would drift from the tree without a word.
     *
     * A verdict of {@see DirectiveEffect::Overrun} overrides this to true at
     * the call site, and not as a courtesy: the boundary half of the
     * fingerprint carries the prose as well as the field, so a rule that
     * spells its boundary into a message or a recommendation can produce an
     * observed boundary difference while publishing no field. Answering "the
     * question could not be asked" beside an answer to it would be a report
     * contradicting itself.
     *
     * Beside an `Inert` verdict the flag is cautious rather than wrong. An
     * inert verdict already means the two runs produced the same findings, so
     * a rule that spells its boundary into prose has shown that boundary
     * standing still — there was no overrun to miss. The flag still warns,
     * because what it can read is the field, and the field is absent.
     *
     * **It is no longer free, and that is a deliberate trade.** The command
     * refuses to fail a build on an inert verdict carrying this flag, so a
     * genuinely dead directive on such a rule goes unenforced. The alternative
     * is worse in the direction that matters: failing on it demands the author
     * delete an annotation on the strength of a question the report itself
     * says was never asked. Cautious here means silent, not wrong.
     *
     * @param list<Finding> $produced
     */
    private static function boundaryObservable(AuthoredDirectiveGroup $group, array $produced): bool
    {
        foreach ($produced as $finding) {
            if (
                $finding->threshold === null
                && $finding->ruleName === $group->rule
                && $group->covers($finding->subject)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The bindings of one authored annotation, kept together.
     *
     * The key is the one {@see \Qualimetrix\Analysis\Policy\Inline\Directive\InlineDirectivePolicy::authoredThresholdOverrides()}
     * uses — line and rule name — because the unit an author edits is the tag
     * they wrote, not the declarations it was expanded onto. Removing the first
     * binding instead of the group would leave the annotation in force on every
     * other declaration it governs and call it inert.
     *
     * The bindings are gathered into a keyed map first and the groups built
     * from it afterwards, because gathering is incremental and the group is
     * not: a binding joins a site already seen, which an immutable object
     * cannot be asked to do.
     *
     * @param array<string, list<ThresholdOverride>> $byFile
     *
     * @return list<AuthoredDirectiveGroup>
     */
    private static function groupByAuthoredSite(array $byFile): array
    {
        /** @var array<string, array{file: string, line: int, rule: string, bindings: non-empty-list<ThresholdOverride>}> $gathered */
        $gathered = [];

        foreach ($byFile as $file => $overrides) {
            foreach ($overrides as $override) {
                $key = $file . "\0" . $override->line . "\0" . $override->rulePattern;
                $gathered[$key] = [
                    'file' => $file,
                    'line' => $override->line,
                    'rule' => $override->rulePattern,
                    'bindings' => [...$gathered[$key]['bindings'] ?? [], $override],
                ];
            }
        }

        return array_values(array_map(
            static fn(array $group): AuthoredDirectiveGroup => AuthoredDirectiveGroup::of(
                $group['file'],
                $group['line'],
                $group['rule'],
                $group['bindings'],
            ),
            $gathered,
        ));
    }
}
