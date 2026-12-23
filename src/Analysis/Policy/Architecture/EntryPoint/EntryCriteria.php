<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\EntryPoint;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;

final class EntryCriteria
{
    /**
     * @param list<MembershipSpec> $clauses
     *
     * @return array<string, string> Ordered clause outcomes by declared logical FQN.
     */
    public static function live(ClassSet $classes, array $clauses, ReachWork $work): array
    {
        if ($clauses === [] || $classes->isEmpty()) {
            return [];
        }

        $declared = [];
        foreach ($classes as $class) {
            $declared[$class->toString()] = $class;
        }
        $work->charge(self::unitsPerName($clauses), \count($declared));
        ksort($declared, \SORT_STRING);

        $outcomes = [];
        foreach ($declared as $name => $class) {
            $outcomes[$name] = self::outcomes($classes->contextFor($class), $clauses);
        }

        return $outcomes;
    }

    /** @param list<MembershipSpec> $clauses */
    private static function unitsPerName(array $clauses): int
    {
        $units = \count($clauses);
        foreach ($clauses as $clause) {
            foreach ([$clause, $clause->exclude] as $side) {
                if ($side === null) {
                    continue;
                }
                $units += \count($side->suffix) + \count($side->attributes) + \count($side->memberAttributes);
                // Implicit Stringable can require another pass over both lists.
                $units += 2 * (\count($side->extends) + \count($side->implements));
                foreach ($side->patterns as $pattern) {
                    $units += intdiv(\strlen($pattern) + 31, 32);
                }
            }
        }

        return $units;
    }

    /** @param list<MembershipSpec> $clauses */
    public static function outcomes(ClassContext $context, array $clauses): string
    {
        $row = '';
        foreach ($clauses as $clause) {
            $row .= self::outcome($context, $clause);
        }

        return $row;
    }

    private static function outcome(ClassContext $context, MembershipSpec $clause): string
    {
        $positive = LayerCriteriaMatcher::evaluateMembership($context, $clause)->outcome($clause->mode);
        if ($positive === CriterionOutcome::DoesNotMatch) {
            return '0';
        }

        // A proven exclusion settles even an unanswered positive criterion.
        $exclude = $clause->exclude;
        $negative = $exclude === null
            ? CriterionOutcome::DoesNotMatch
            : LayerCriteriaMatcher::excludeOutcome($context, $exclude, $exclude->patterns);

        return match ($negative) {
            CriterionOutcome::Matches => '0',
            CriterionOutcome::Undecidable => '?',
            CriterionOutcome::DoesNotMatch => $positive === CriterionOutcome::Matches ? '1' : '?',
        };
    }
}
