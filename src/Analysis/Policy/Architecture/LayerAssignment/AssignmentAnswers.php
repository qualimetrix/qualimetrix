<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriteriaEvaluation;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerShadowing;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterion;

/** Strip private match and explanation types at the observation boundary. */
final class AssignmentAnswers
{
    /** @return array<string,mixed> */
    public static function row(AssignmentView $view, ClassContext $context): array
    {
        $row = LayerRegistry::evaluate($view->layers, $context);
        $shadows = [];
        foreach (LayerShadowing::verdicts($row['established']) as $verdict) {
            $shadows[] = [
                'earlier' => $verdict->earlier->layerName,
                'later' => $verdict->later->layerName,
                'exemption' => $verdict->exemption?->value,
            ];
        }

        return [
            'matches' => array_map(self::match(...), $row['matches']),
            'established' => array_map(self::match(...), $row['established']),
            'shadowVerdicts' => $shadows,
        ] + $row;
    }

    /** @return array<string,mixed> */
    private static function match(LayerMatch $match): array
    {
        return [
            'layerName' => $match->layerName,
            'matchedCriteria' => array_map(self::criterion(...), $match->matchedCriteria),
            'ownsItsPatterns' => $match->ownsItsPatterns,
        ];
    }

    /** @return array{kind:string,value:string} */
    private static function criterion(MatchedCriterion $criterion): array
    {
        return ['kind' => $criterion->kind->value, 'value' => $criterion->value];
    }

    /** @return array<string,mixed> */
    public static function explanation(LayerExplanation $why): array
    {
        $alternatives = [];
        foreach ($why->alternatives() as $answer) {
            $alternatives[] = ['kind' => $answer['kind']->value, 'outcome' => $answer['outcome']->name] + $answer;
        }

        return [
            'layerName' => $why->layer->name,
            'matched' => $why->membership->matched,
            'matchedCriteria' => array_map(self::criterion(...), $why->membership->matchedCriteria),
            'excluded' => $why->membership->excluded,
            'undecided' => $why->membership->undecided,
            'positive' => $why->positive->name,
            'positiveCriteria' => self::evaluation($why->positiveCriteria),
            'exclusion' => $why->exclusion?->name,
            'exclusionCriteria' => $why->exclusionCriteria === null ? null : self::evaluation($why->exclusionCriteria),
            'exclusionApplied' => $why->exclusionApplied,
            'exposed' => $why->exposed,
            'alternatives' => $alternatives,
            'exposures' => iterator_to_array($why->exposures(), false),
        ];
    }

    /** @return array<string,mixed> */
    private static function evaluation(CriteriaEvaluation $evaluation): array
    {
        return [
            'matched' => array_map(self::criterion(...), $evaluation->matched),
            'undecidable' => array_map(static fn($kind): string => $kind->value, $evaluation->undecidable),
        ];
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return iterable<list<mixed>>
     */
    public static function records(array $row): iterable
    {
        yield ['assignment', $row['observedName'], $row['viewName'], $row['edgeEndOnly']];
        foreach (['matches', 'established'] as $kind) {
            foreach ($row[$kind] as $match) {
                yield [$kind, $match['layerName'], $match['ownsItsPatterns']];
                foreach ($match['matchedCriteria'] as $criterion) {
                    yield ['criterion', $criterion['kind'], $criterion['value']];
                }
            }
        }
        foreach ($row['shadowVerdicts'] as $shadow) {
            yield ['shadow', $shadow['earlier'], $shadow['later'], $shadow['exemption']];
        }
        foreach (['excluded', 'undecided', 'unansweredExcludes', 'contenders', 'chainStopsAt'] as $kind) {
            foreach ($row[$kind] as $name) {
                yield [$kind, $name];
            }
        }
    }
}
