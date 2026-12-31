<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Explanation;

use Qualimetrix\Analysis\Finding\Contract\Rule\ChannelDeclarationReader;
use Qualimetrix\Analysis\Finding\Contract\Rule\HierarchicalRuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleDefinitionInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleNameReader;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdAwareOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Infrastructure\Rule\RuleRegistryInterface;
use Throwable;

/**
 * The `qmx.yaml` half of what `baseline:explain` prints: the warning boundary
 * each channel is configured with, keyed by channel name and then by the level
 * the number applies at.
 * Namespace controls with observed decisions use their own selected band
 * instead of this level-wide fallback.
 *
 * **Why this class reads what levels a channel declares.** A channel reports at
 * every level its declaration names, and the boundaries of two levels of one
 * hierarchical rule are separate numbers, so a map keyed by the channel alone
 * would have to pick one level and print the choice as a fact. The levels are
 * therefore taken from the declaration — the authority on them — and every
 * declared level gets its own row. Reading them here decides nothing about
 * authored text: this class enumerates configuration, and the one place that
 * rules on an authored `channel:level` pair is
 * {@see \Qualimetrix\Analysis\Finding\Contract\Rule\ChannelLevel\ChannelLevelAddressing}.
 * `ChannelLevelRefusalTopologyTest` holds that boundary, and pins this class as
 * a reader that refuses nothing.
 *
 * The delivery adapter reads Finding's ready options snapshot and hands
 * {@see \Qualimetrix\Analysis\Policy\Baseline\Explanation\BoundaryExplanationService} the
 * configured boundaries without making Baseline depend on rule construction.
 *
 * **The warning boundary, not the error one.** It is the number at which a
 * channel starts reporting, which is the boundary a user compares a baseline
 * entry against; the error threshold answers a different question
 * (`bin/qmx rules` and the finding's own message carry it). "Starts" is not
 * always "at or above": a channel declared `WorseDirection::Lower` — type
 * coverage, maintainability, data class — starts reporting at or below it.
 * The map carries the number, and the channel's own declaration carries the
 * direction.
 *
 * **The number is asked for, not guessed.** Every options class that holds a
 * boundary says which one it is through
 * {@see ThresholdAwareOptionsInterface::warningBoundary()}. The reader this
 * replaced tried three property names, a name derived from the channel's
 * suffix, and a count of `…Warning` properties to detect ambiguity — which
 * answered a different question (*how is the property spelled*) than the one
 * asked (*what does the object decide with*), and printed nothing for
 * `coupling.distance`, whose `maxDistanceWarning` was not on the list.
 *
 * **The value is what the object holds, and this class asks an object no
 * override has touched.** {@see RuleConfigurationInterface} exposes options built
 * from configuration alone, so "configured" is a property of who is asking rather
 * than of the method; on a copy from `withOverride()` the same call reports the
 * overridden number.
 *
 * **An unresolved boundary stays unresolved.** {@see \Qualimetrix\Analysis\Policy\Baseline\Explanation\EffectiveBoundary::$configuredThreshold}
 * is then `null`, which `explain` prints as "not resolvable" — distinct from a
 * configured `0`. Three shapes reach that outcome, and they are different
 * statements even though the column cannot show the difference:
 *
 * - the options are not {@see ThresholdAwareOptionsInterface} at all, which is
 *   every occurrence detector: severity there comes from "more than zero
 *   occurrences", a comparison no configuration moves;
 * - `duplication.clone` admits a block by its size, and its configured
 *   `error` changes severity rather than whether the channel reports, so it declares no configured warning boundary;
 * - the class answers
 *   {@see \Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\NoConfiguredBoundary::MoreThanOneBoundary},
 *   holding two and unable to tell which was applied. **A wrong number is
 *   worse than a missing one** — the user acts on it.
 *
 * A hierarchical rule's options hold one object per level, so the object of the
 * level being resolved is asked. The level always comes from the declaration,
 * never parsed back out of the channel code: the code spells the level today
 * and will not always, and a reader of the name fails by printing nothing
 * rather than by failing. For a hierarchical rule, keep a `null` row for
 * every unsupported or ambiguous level so a namespace cannot inherit the
 * class boundary. Other rules omit unresolved rows.
 *
  * @qmx-threshold coupling.instability 0.818183 -- This subject implements an owner-declared outward protocol with intentionally few incoming readers; the finite boundary preserves visibility of additional dependencies.
 */
final readonly class BaselineConfiguredThresholds
{
    public function __construct(
        private RuleRegistryInterface $rules,
        private RuleConfigurationInterface $configuration,
    ) {}

    /**
     * @return array<string, array<string, int|float|null>> channel key => level value => configured warning boundary
     */
    public function resolve(): array
    {
        $thresholds = [];

        foreach ($this->rules->getClasses() as $ruleClass) {
            foreach ($this->producerThresholds($ruleClass) as $channelKey => $levels) {
                foreach ($levels as $level => $threshold) {
                    $thresholds[$channelKey][$level] = $threshold;
                }
            }
        }

        return $thresholds;
    }

    /**
     * @param class-string<RuleDefinitionInterface> $ruleClass
     *
     * @return array<string, array<string, int|float|null>>
     */
    private function producerThresholds(string $ruleClass): array
    {
        $declarations = ChannelDeclarationReader::read($ruleClass);
        if ($declarations === []) {
            return [];
        }

        $options = $this->optionsFor($ruleClass);
        $rows = [];
        foreach ($declarations as $channelKey => $declaration) {
            if (!$declaration->usesProducerWarningBoundary) {
                continue;
            }
            foreach ($declaration->levels as $level) {
                $threshold = self::thresholdFor($options, $level);
                // Preserve an ambiguous level so an unresolved subject cannot inherit the class number.
                if ($threshold !== null || $options instanceof HierarchicalRuleOptionsInterface) {
                    $rows[$channelKey][$level->value] = $threshold;
                }
            }
        }

        return $rows;
    }

    /**
     * @param class-string<RuleDefinitionInterface> $ruleClass
     */
    private function optionsFor(string $ruleClass): RuleOptionsInterface
    {
        return $this->configuration->resolvedOptions()->for(RuleNameReader::read($ruleClass));
    }

    /**
     * The boundary one channel is judged against **at one level**.
     *
     * Resolved per level after the channel declares it uses the producer's
     * boundary. A hierarchical rule's levels hold separate numbers, so the
     * object at the declared level answers for itself.
     */
    private static function thresholdFor(RuleOptionsInterface $options, SymbolLevel $level): int|float|null
    {
        $target = $options instanceof HierarchicalRuleOptionsInterface
            ? self::levelOptions($options, $level)
            : $options;

        if (!$target instanceof ThresholdAwareOptionsInterface) {
            return null;
        }

        $boundary = $target->warningBoundary();

        return \is_int($boundary) || \is_float($boundary) ? $boundary : null;
    }

    private static function levelOptions(HierarchicalRuleOptionsInterface $options, SymbolLevel $level): ?LevelOptionsInterface
    {
        try {
            return $options->forLevel($level);
        } catch (Throwable) {
            // A rule declaring a channel for a level its options do not
            // support is a mismatch worth no more than a missing line here.
            return null;
        }
    }
}
