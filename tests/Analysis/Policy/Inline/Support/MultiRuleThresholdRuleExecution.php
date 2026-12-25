<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Inline\Support;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication;
use Qualimetrix\Analysis\Finding\Contract\Channel\LevelActivity;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\RuleExclusionStats;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionResult;
use Qualimetrix\Analysis\Finding\Contract\Threshold\LimitWatch;

/**
 * Several rules, each honestly narrowing itself, run together.
 *
 * {@see ScriptedThresholdRuleExecution} models one rule and already refuses to
 * run when `$restrictToProducer` names someone else — the claim under test is
 * whether a *tree of several rules* is judged the same way whether the sweep
 * asks one producer at a time or all of them at once, and a single-rule
 * fixture cannot pose that question. This one poses it by delegating to each
 * named sub-executor and trusting its own narrowing, exactly as
 * {@see \Qualimetrix\Analysis\Finding\RuleExecution} delegates to whichever of
 * its rule instances the selection leaves active.
 */
final class MultiRuleThresholdRuleExecution implements RuleExecutionInterface
{
    /** @param array<string, ScriptedThresholdRuleExecution> $byRule rule name => the rule that answers for it */
    public function __construct(private readonly array $byRule) {}

    public function execute(AnalysisContext $context, ?string $restrictToProducer = null, ?LimitWatch $watch = null): RuleExecutionResult
    {
        $produced = [];
        $published = [];

        foreach ($this->byRule as $rule) {
            $result = $rule->execute($context, $restrictToProducer, $watch);
            $produced = [...$produced, ...$result->produced];
            $published = [...$published, ...$result->published];
        }

        return new RuleExecutionResult($produced, $published, new RuleExclusionStats(), LevelActivity::empty());
    }

    /**
     * Nothing is assembled after execution in these scenarios; the run's
     * selection publishes whatever it is handed, unfiltered.
     *
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    public function publishable(array $findings): array
    {
        return $findings;
    }

    /**
     * A scripted executor answers about the rules it was scripted with, and
     * nothing here is switched off by configuration: an empty snapshot
     * declares no pair, which the audit reads as "not a disablement" rather
     * than as "disabled".
     */
    public function levelActivity(): LevelActivity
    {
        return LevelActivity::empty();
    }

    public function allRules(): array
    {
        return [];
    }

    public function publication(): ChannelPublication
    {
        throw new LogicException('The threshold audit never asks a scripted executor what a run publishes.');
    }
}
