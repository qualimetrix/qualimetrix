<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriteriaEvaluation;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerShadowing;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterion;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ShadowExemption;

/**
 * Strip private match and explanation types at the observation boundary.
 *
 * @phpstan-import-type AssignmentAnswer from \Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead
 * @phpstan-import-type AssignmentMatch from \Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead
 */
final class AssignmentAnswers
{
    /**
     * @param (Closure(int):void)|null $checkpoint
     *
     * @return AssignmentAnswer
     */
    public static function row(AssignmentView $view, ClassContext $context, ?Closure $checkpoint = null): array
    {
        // One result, answer pair and possible match per layer, plus the merged ancestry cuts.
        $checkpoint?->__invoke(1024 * \count($view->layers) + 144 * (\count($context->ancestryCuts['parentChain']) + \count($context->ancestryCuts['interfaces'])));
        $row = LayerRegistry::evaluate($view->layers, $context);
        $checkpoint?->__invoke(192 * \count($row['established']));
        $shadows = [];
        foreach (LayerShadowing::verdicts($row['established']) as $verdict) {
            $checkpoint?->__invoke(32 * \count($shadows));
            $shadows[] = [
                'earlier' => $verdict->earlier->layerName,
                'later' => $verdict->later->layerName,
                'exemption' => $verdict->exemption?->value,
            ];
        }

        return [
            'matches' => self::matches($row['matches'], $checkpoint),
            'established' => self::matches($row['established'], $checkpoint),
            'shadowVerdicts' => $shadows,
        ] + $row;
    }

    /**
     * @param list<LayerMatch> $matches
     * @param (Closure(int):void)|null $checkpoint
     *
     * @return list<AssignmentMatch>
     */
    private static function matches(array $matches, ?Closure $checkpoint): array
    {
        $result = [];
        foreach ($matches as $match) {
            $checkpoint?->__invoke(32 * \count($result));
            $result[] = self::match($match);
        }

        return $result;
    }

    /** @return AssignmentMatch */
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

    /**
     * @param list<array{name:string,template:string,takenBy:list<string>}> $bindings
     *
     * @return iterable<list<mixed>>
     */
    public static function absorbed(array $bindings): iterable
    {
        yield ['absorbed', \count($bindings)];
        foreach ($bindings as $binding) {
            yield ['binding', $binding['template'], $binding['name'], \count($binding['takenBy'])];
            foreach ($binding['takenBy'] as $owner) {
                yield ['value', $owner];
            }
        }
    }

    public static function validExemption(string $value): bool
    {
        return ShadowExemption::tryFrom($value) !== null;
    }

    public static function hasUnknown(ClassContext $context, MembershipSpec|ExcludeSpec $spec): bool
    {
        return (!$context->declarationAnalysed && ($spec->attributes !== [] || $spec->memberAttributes !== []))
            || (!$context->parentChainKnown() && $spec->extends !== [])
            || (!$context->interfacesKnown() && $spec->implements !== [])
            || (!$context->implicitStringableKnown && self::asksStringable($spec));
    }

    private static function asksStringable(MembershipSpec|ExcludeSpec $spec): bool
    {
        return \in_array('Stringable', $spec->extends, true) || \in_array('Stringable', $spec->implements, true);
    }
}
