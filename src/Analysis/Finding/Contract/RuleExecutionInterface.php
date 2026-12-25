<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract;

use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Threshold\LimitWatch;

/**
 * Executes analysis rules with runtime filtering.
 *
 * This interface decouples rule execution from the Analyzer,
 * allowing rules to be filtered at runtime based on configuration
 * (disabled_rules, only_rules) without affecting DI container setup.
 *
 * **A registered rule here is a producer, not a class.** {@see allRules()}
 * enumerates every name a finding can be published under, which is a larger
 * set than the rule classes the container instantiates: the computed-metric
 * family runs in one class and publishes under seven producer names.
 * Execution is still per instance — a producer without a class has nothing to
 * run — so only {@see execute()} is keyed by instance.
 */
interface RuleExecutionInterface
{
    /**
     * Executes all active rules and returns what happened.
     *
     * `$restrictToProducer` **narrows** the run's own selection and never
     * widens it: a producer the configuration disabled stays disabled even
     * when named here. It exists for the threshold audit, which asks what one
     * `@qmx-threshold` did and can only be answered about the single rule the
     * directive addresses by exact name — executing the other forty-eight
     * rules to compare them against themselves is the cost the narrowing
     * removes.
     *
     * One name is the whole subject: a directive addresses exactly one rule, by exact equality —
     * never the broader selector grammar `--only-rule` accepts (a glob, or a
     * match by channel code). The host of a classless producer still runs
     * when the narrowing names one of the producers it hosts, exactly as
     * `--only-rule` makes it run.
     *
     * The one production caller is the threshold audit. A built-in health
     * producer accepts `@qmx-threshold` without a rule class of its own, so the
     * audit does name classless producers. It reads only `->produced`; the
     * `published` half of a narrowed result has no reader today.
     *
     * `$watch` collects the boundaries the watched subjects were judged
     * against. It changes no finding, and it belongs to this one execution: a
     * watch passed twice would mix two runs.
     */
    public function execute(AnalysisContext $context, ?string $restrictToProducer = null, ?LimitWatch $watch = null): RuleExecutionResult;

    /**
     * Every registered producer, each carrying whether the resolved selection
     * leaves it enabled.
     *
     * One answer, not three: the enabled subset and the count were separate
     * operations that nothing outside tests ever asked for, and three
     * enumerations of "every registered rule" are three chances to disagree.
     * A caller that wants either filters or counts this list.
     *
     * @return list<RuleMetadata>
     */
    public function allRules(): array;
}
