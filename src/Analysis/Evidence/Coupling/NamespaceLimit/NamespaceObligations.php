<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** Reconcile the project's required checks against the invocation before filtering. */
final readonly class NamespaceObligations
{
    public const string MEASUREMENT = 'measurement';
    public const string LOCAL_MEASUREMENT = 'local:measurement';

    /** @param list<PolicyObligation> $items */
    public function __construct(public array $items = []) {}

    public static function resolve(string $producer, string $audit, ?NamespaceBand $project, ?NamespaceBand $effective): self
    {
        $required = self::pairs($project);
        $current = $project === $effective ? $required : self::pairs($effective);
        $items = [];
        foreach ($required + $current as $selector => $_) {
            $items[] = new PolicyObligation(
                $producer,
                'selector:' . $selector,
                new FindingChannel($audit),
                SymbolLevel::Project,
                'Witness for ' . $selector,
                local: !isset($required[$selector]),
                overrideReason: isset($current[$selector]) ? null : 'Invocation removed or disabled the selector.',
            );
        }
        $changed = $required !== $current || self::settings($project) !== self::settings($effective);
        if ($required !== []) {
            $items[] = new PolicyObligation(
                $producer,
                self::MEASUREMENT,
                new FindingChannel($producer),
                SymbolLevel::Namespace_,
                'Complete namespace measurements',
                overrideReason: $changed ? 'Invocation changed the namespace measurement policy.' : null,
            );
        }
        if ($changed && $current !== []) {
            $items[] = new PolicyObligation(
                $producer,
                self::LOCAL_MEASUREMENT,
                new FindingChannel($producer),
                SymbolLevel::Namespace_,
                'Local namespace measurements',
                local: true,
            );
        }
        return new self($items);
    }

    /** @return array<string, array{int, int}> */
    private static function pairs(?NamespaceBand $band): array
    {
        $pairs = [];
        if ($band !== null && $band->hasEnabledLimits()) {
            foreach ($band->limits->entries as $limit) {
                $pairs[$limit->pattern->definition->display()] = [$limit->warning, $limit->error];
            }
        }
        ksort($pairs);
        return $pairs;
    }

    /** @return array{string, int, int, ?int}|null */
    private static function settings(?NamespaceBand $band): ?array
    {
        if ($band === null || !$band->hasEnabledLimits()) {
            return null;
        }
        return [$band->limits->selection->mode, $band->warning, $band->error, $band->decisionBand()->minClassCount];
    }
}
