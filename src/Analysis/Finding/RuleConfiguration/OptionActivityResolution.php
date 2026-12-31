<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\RuleConfiguration;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedWriteHistoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\OptionActivity;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;
use Qualimetrix\Analysis\Finding\Contract\EnablementDecision;
use Qualimetrix\Analysis\Finding\Contract\Rule\HierarchicalRuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\LevelGatedOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\ModeGatedOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\NamespaceLimitOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;

/** Resolves one cell's option activity and its latest authored cause. */
final class OptionActivityResolution
{
    public static function forCell(FindingConfiguration $configuration, EnablementDecision $decision, RuleOptionsInterface $option): OptionActivity
    {
        if ($option instanceof NamespaceLimitOptionsInterface && $decision->level === $option::AUDIT_LEVEL) {
            return self::limitAudit($configuration, $decision, $option);
        }
        $activity = self::activity($configuration, self::switchFor($decision, $option));
        if ($option instanceof NamespaceLimitOptionsInterface && $decision->level === $option::MEASUREMENT_LEVEL) {
            return self::measurement($configuration, $decision->producer, $activity);
        }
        return $activity;
    }

    private static function measurement(FindingConfiguration $configuration, string $producer, OptionActivity $activity): OptionActivity
    {
        if ($activity->active || $activity->decidedBy !== null || $configuration->document->get('rules', $producer, 'enabled')?->plain() === false) {
            return $activity;
        }
        return self::removed($configuration, $producer) ?? $activity;
    }

    private static function limitAudit(FindingConfiguration $configuration, EnablementDecision $decision, NamespaceLimitOptionsInterface $option): OptionActivity
    {
        $path = ['rules', $decision->producer, 'namespace'];
        if (!$option->namespaceLimitsEnabled()) {
            $switch = $configuration->document->get('rules', $decision->producer, 'enabled')?->plain() === false
                ? ['rules', $decision->producer, 'enabled'] : [...$path, 'enabled'];
            return $configuration->document->get(...$switch)?->plain() === false
                ? self::activity($configuration, [false, $switch])
                : self::removed($configuration, $decision->producer) ?? new OptionActivity(false, 'no namespace limits configured for ' . $decision->producer);
        }
        $writer = NamespaceLimitWrites::latestPair($configuration->document->get(...[...$path, 'limits']));
        return new OptionActivity(true, $writer?->displayPath(), $writer);
    }

    private static function removed(FindingConfiguration $configuration, string $producer): ?OptionActivity
    {
        $writer = NamespaceLimitWrites::deactivation(
            $configuration->document->get('rules', $producer, 'namespace', 'limits'),
            $producer,
            $configuration->document->removals,
        );
        return $writer === null ? null : new OptionActivity(false, self::authoredSwitch($writer, false), $writer);
    }

    /** @param array{bool, list<string>} $switch */
    private static function activity(FindingConfiguration $configuration, array $switch): OptionActivity
    {
        [$active, $path] = $switch;
        $node = $path === [] ? null : $configuration->document->get(...$path);
        $writes = $node instanceof ResolvedWriteHistoryInterface ? $node->writes() : [];
        $last = $writes === [] ? null : $writes[\count($writes) - 1];
        return new OptionActivity(
            $active,
            $last === null ? null : self::authoredSwitch($last['provenance'], $last['value']),
            $last['provenance'] ?? null,
        );
    }

    /** @return array{bool, list<string>} */
    private static function switchFor(EnablementDecision $decision, RuleOptionsInterface $option): array
    {
        $mechanisms = (int) ($option instanceof HierarchicalRuleOptionsInterface)
            + (int) ($option instanceof ModeGatedOptionsInterface)
            + (int) ($option instanceof LevelGatedOptionsInterface);
        if ($mechanisms > 1) {
            throw new LogicException(\sprintf('Rule options for "%s" declare conflicting activity mechanisms.', $decision->producer));
        }
        if ($option instanceof ModeGatedOptionsInterface) {
            return [!$option->isMuted(), ['rules', $decision->producer, 'mode']];
        }
        $level = $decision->level;
        if ($level !== null && $option instanceof HierarchicalRuleOptionsInterface) {
            return [$option->isLevelEnabled($level), ['rules', $decision->producer, $level->value, 'enabled']];
        }
        if ($level !== null && $option instanceof LevelGatedOptionsInterface) {
            $switch = $option->levelSwitch($level);
            if ($switch !== null) {
                return [$switch['enabled'], ['rules', $decision->producer, $switch['key']]];
            }
        }
        return [true, []];
    }

    private static function authoredSwitch(Provenance $writer, mixed $value): string
    {
        if (!\is_bool($value) && !\is_string($value)) {
            throw new LogicException('A decided rule option switch must be a scalar boolean or mode.');
        }
        $text = \is_bool($value) ? ($value ? 'true' : 'false') : $value;
        return $writer->path === null
            ? ($writer->origin->authoredExpression() ?? (($writer->origin->locator() ?? '--rule-opt') . '=' . $text))
            : $writer->displayPath() . ': ' . $text;
    }
}
