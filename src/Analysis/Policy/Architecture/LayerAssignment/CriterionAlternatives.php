<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Generator;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterionKind;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;

/** Ask the membership matcher about each value, even after the first hit. */
final class CriterionAlternatives
{
    /** @return Generator<int, array{kind: MatchedCriterionKind, position: int, value: string, outcome: CriterionOutcome}> */
    public static function evaluate(ClassContext $context, MembershipSpec|ExcludeSpec $spec): Generator
    {
        $lists = [
            [MatchedCriterionKind::Pattern, $spec->patterns],
            [MatchedCriterionKind::Suffix, $spec->suffix],
            [MatchedCriterionKind::Attribute, $spec->attributes],
            [MatchedCriterionKind::MemberAttribute, $spec->memberAttributes],
            [MatchedCriterionKind::Implements, $spec->implements],
            [MatchedCriterionKind::Extends, $spec->extends],
        ];
        foreach ($lists as $index => [$kind, $values]) {
            foreach ($values as $position => $value) {
                $single = [[], [], [], [], [], []];
                $single[$index] = [$value];
                yield [
                    'kind' => $kind,
                    'position' => $position,
                    'value' => $value,
                    'outcome' => LayerCriteriaMatcher::evaluate($context, ...$single)->outcome($spec->mode),
                ];
            }
        }
    }
}
