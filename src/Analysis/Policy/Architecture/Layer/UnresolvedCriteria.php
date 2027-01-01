<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

use Closure;

/** Per-class answers to an open disjunction. Register all lists before asking about an alternative. */
interface UnresolvedCriteria
{
    /**
     * @param list<string> $values
     *
     * @return Closure(int):CriterionOutcome
     */
    public function disjunction(MatchedCriterionKind $kind, array $values): Closure;
}
