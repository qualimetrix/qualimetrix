<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterionKind;
use Qualimetrix\Analysis\Policy\Architecture\Layer\UnresolvedCriteria;

/** One class in one view. Zero denotes an operand seen in only one open list. */
final class RepeatedFacts implements UnresolvedCriteria
{
    private const int LIMIT = 8;
    /** @var array<string,array<string,int>> */
    private array $bits = [];
    private int $width = 0;
    private int $operands = 0;
    private int $operandBytes = 0;

    public function __construct(private readonly ExpansionWork $budget) {}

    public function alternatives(): int
    {
        if ($this->width === 0 || $this->width > self::LIMIT) {
            return 0;
        }
        $count = 1 << $this->width;
        $this->budget->work->reserve($this->operands, $count);
        $this->budget->work->bytes($this->operandBytes, $count);
        return $count;
    }

    public function disjunction(MatchedCriterionKind $kind, array $values): Closure
    {
        $this->observe($kind->value, $values);
        return fn(int $alternative): CriterionOutcome => $this->any($kind->value, $values, $alternative);
    }

    /** @param list<string> $values */
    private function observe(string $kind, array $values): void
    {
        $this->budget->work->reserve(\count($values), upcoming: 1024 + 128 * \count($values));
        $this->budget->work->bytes(128, \count($values));
        $this->operands += \count($values);
        $seen = [];
        foreach ($values as $value) {
            $this->budget->work->bytes(\strlen($value));
            $this->operandBytes += \strlen($value);
            if (isset($seen[$value])) {
                continue;
            }
            $this->budget->witnessGrowth(\count($seen), \count($this->bits[$kind] ?? []));
            $seen[$value] = true;
            if (!isset($this->bits[$kind][$value])) {
                $this->bits[$kind][$value] = 0;
            } elseif ($this->bits[$kind][$value] === 0 && $this->width <= self::LIMIT) {
                $this->bits[$kind][$value] = 1 << $this->width++;
            }
        }
    }

    /** @param list<string> $values */
    private function any(string $kind, array $values, int $alternative): CriterionOutcome
    {
        $result = CriterionOutcome::DoesNotMatch;
        foreach ($values as $value) {
            $bit = $this->bits[$kind][$value];
            if (($alternative & $bit) !== 0) {
                return CriterionOutcome::Matches;
            }
            if ($bit === 0) {
                $result = CriterionOutcome::Undecidable;
            }
        }
        return $result;
    }
}
