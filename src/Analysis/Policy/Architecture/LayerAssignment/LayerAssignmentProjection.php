<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerAssignment;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerAssignmentMatch;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerAssignments;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerAssignmentShadowVerdict;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\AnalysedDeclarations;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerShadowing;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Projects prepared layer state into the facts carried by a debug assignment. */
final readonly class LayerAssignmentProjection
{
    /**
     * @param list<SymbolPath> $analysedClasses
     *
     * @qmx-ignore code-smell.boolean-argument -- policyDisabled records the resolved producer selection for the entire subject.
     */
    public static function inspect(
        ViewSet $views,
        ClassContextFactory $contexts,
        array $analysedClasses,
        SymbolPath $subject,
        bool $policyDisabled,
    ): LayerAssignments {
        $spelling = $contexts->knownTypes()->observedSpellingOf(self::fqnFor($subject));
        $edgeEndOnly = $spelling !== null && !AnalysedDeclarations::of($analysedClasses)->contains($spelling);
        $observed = $spelling === null ? $subject : SymbolPath::fromClassFqn($spelling);
        $byView = [];
        foreach ($views->all() as $view) {
            $registry = $view->registry();
            $established = $registry->establishedMatches($observed);
            $byView[$view->name()] = new LayerAssignment(
                array_map(self::assignmentMatch(...), $registry->resolveAll($observed)),
                !$view->isEmpty(),
                $registry->undecidedLayers($observed),
                $registry->chainStopsAt($observed),
                $registry->contenders($observed),
                ($established[0] ?? null)?->layerName,
                array_map(
                    static fn($verdict): LayerAssignmentShadowVerdict => new LayerAssignmentShadowVerdict(
                        self::assignmentMatch($verdict->later),
                        $verdict->exemption,
                    ),
                    LayerShadowing::verdicts($established),
                ),
                $spelling,
                $policyDisabled,
                $edgeEndOnly,
            );
        }

        return new LayerAssignments($spelling, $edgeEndOnly, $policyDisabled, $byView);
    }

    private static function assignmentMatch(LayerMatch $match): LayerAssignmentMatch
    {
        $criteria = array_map(
            static fn($criterion): string => $criterion->describe(),
            $match->matchedCriteria,
        );
        if ($criteria === []) {
            throw new LogicException('A layer assignment match requires at least one criterion.');
        }

        return new LayerAssignmentMatch($match->layerName, $criteria);
    }

    private static function fqnFor(SymbolPath $symbol): string
    {
        return $symbol->namespace === null || $symbol->namespace === ''
            ? ($symbol->type ?? '')
            : $symbol->namespace . '\\' . ($symbol->type ?? '');
    }
}
