<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Cbo;

use Qualimetrix\Analysis\Evidence\Coupling\TopDependencies;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * The words of a `coupling.cbo` finding: which coupling direction dominates,
 * and the message and recommendation that name it. {@see CboRule} decides
 * whether there is a finding; this class only says it.
 */
final class CboFindingText
{
    private function __construct() {}

    /**
     * Determines coupling direction and builds a direction-aware finding message.
     *
     * When $isAppScope is true, labels the metric as "CBO_APP" and appends
     * framework exclusion count so users understand the decomposition.
     */
    public static function message(string $cbo, int $ca, int $ce, int $threshold, bool $isAppScope, ?int $ceFramework): string
    {
        $direction = self::direction($ca, $ce);
        $label = $isAppScope ? 'CBO_APP' : 'CBO';
        $frameworkSuffix = $isAppScope && $ceFramework !== null
            ? \sprintf(', framework: %d classes excluded', $ceFramework)
            : '';

        return match ($direction) {
            'efferent' => \sprintf(
                'Efferent coupling too high: depends on %d classes (%s: %s, threshold: %d%s)',
                $ce,
                $label,
                $cbo,
                $threshold,
                $frameworkSuffix,
            ),
            'afferent' => \sprintf(
                'Afferent coupling too high: %d classes depend on this (%s: %s, threshold: %d%s)',
                $ca,
                $label,
                $cbo,
                $threshold,
                $frameworkSuffix,
            ),
            default => \sprintf(
                'Coupling too high: %d inbound + %d outbound (%s: %s, threshold: %d%s)',
                $ca,
                $ce,
                $label,
                $cbo,
                $threshold,
                $frameworkSuffix,
            ),
        };
    }

    /**
     * Builds a direction-aware recommendation, prefixed with a class's top
     * dependencies when the run has a dependency graph.
     *
     * @param array{applicationScope: bool, frameworkCe: ?int, namespaceLevel: bool} $presentation
     */
    public static function recommendation(
        string $cbo,
        int $ca,
        int $ce,
        int $threshold,
        ?SymbolPath $symbolPath,
        AnalysisContext $context,
        array $presentation,
    ): string {
        $direction = self::direction($ca, $ce);
        $label = $presentation['applicationScope'] ? 'CBO_APP' : 'CBO';
        $subject = $presentation['namespaceLevel'] ? 'namespace' : 'class';

        $base = match ($direction) {
            'efferent' => \sprintf(
                '%s: %s (threshold: %d) — extract dependencies to reduce outbound coupling',
                $label,
                $cbo,
                $threshold,
            ),
            'afferent' => \sprintf(
                '%s: %s (threshold: %d) — this %s is a coupling magnet, consider if it is a healthy abstraction point',
                $label,
                $cbo,
                $threshold,
                $subject,
            ),
            default => \sprintf(
                '%s: %s (threshold: %d) — reduce both inbound and outbound coupling',
                $label,
                $cbo,
                $threshold,
            ),
        };

        $topDeps = TopDependencies::of($symbolPath, $context);
        if ($topDeps !== '') {
            return $topDeps . '. ' . $base;
        }

        return $base;
    }

    /**
     * Determines coupling direction: 'afferent', 'efferent', or 'balanced'.
     *
     * Uses a 2:1 ratio threshold: a direction dominates when it accounts
     * for more than twice the other direction.
     */
    private static function direction(int $ca, int $ce): string
    {
        if ($ca > $ce * 2) {
            return 'afferent';
        }

        if ($ce > $ca * 2) {
            return 'efferent';
        }

        return 'balanced';
    }
}
