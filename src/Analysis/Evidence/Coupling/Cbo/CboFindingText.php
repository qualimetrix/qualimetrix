<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Cbo;

use Qualimetrix\Analysis\Evidence\Coupling\TopDependencies;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Keep the judged union separate from the observed counts in each direction. */
final class CboFindingText
{
    private function __construct() {}

    /**
     * @param array{applicationScope: bool, frameworkCe: ?int, namespaceLevel: bool} $presentation
     */
    public static function message(int $cbo, int $ca, int $ce, int $threshold, array $presentation): string
    {
        $directions = \sprintf('%d incoming (Ca), %d outgoing (Ce)', $ca, $ce);
        if ($presentation['namespaceLevel']) {
            $unit = $cbo === 1 ? 'namespace' : 'namespaces';
            return \sprintf('CBO: %d %s (threshold: %d); outside classes linked to own declarations: %s', $cbo, $unit, $threshold, $directions);
        }

        $value = \sprintf('%d distinct %s (threshold: %d)', $cbo, $cbo === 1 ? 'class' : 'classes', $threshold);
        if (!$presentation['applicationScope']) {
            return "CBO: {$value}; observed for this class name: {$directions}";
        }

        $framework = $presentation['frameworkCe'];
        $message = "CBO_APP: {$value}, framework excluded; unfiltered graph for this class name: {$directions}";
        return $framework === null ? $message : $message . \sprintf(', %d outgoing framework %s', $framework, $framework === 1 ? 'target' : 'targets');
    }

    /**
     * @param array{applicationScope: bool, frameworkCe: ?int, namespaceLevel: bool} $presentation
     */
    public static function recommendation(SymbolPath $symbolPath, AnalysisContext $context, array $presentation): ?string
    {
        if ($presentation['namespaceLevel']) {
            return 'Subnamespaces count as separate namespaces.';
        }

        $top = TopDependencies::of($symbolPath, $context);
        if ($top === '') {
            return null;
        }

        return ($presentation['applicationScope'] ? 'Unfiltered graph. ' : '') . $top . '.';
    }
}
