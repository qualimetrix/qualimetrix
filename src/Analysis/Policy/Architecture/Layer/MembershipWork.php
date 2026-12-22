<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;

/** Counts duplicate predicates and both sides even when evaluation short-circuits. */
final readonly class MembershipWork
{
    public function __construct(private AssignmentWork $work) {}

    public function criteria(MembershipSpec $spec, int $repetitions): void
    {
        foreach ([$spec, $spec->exclude] as $side) {
            if ($side === null) {
                continue;
            }
            $this->work->reserve(\count($side->namedTypes));
            foreach ([$side->patterns, $side->suffix, $side->attributes, $side->memberAttributes, $side->extends, $side->implements] as $values) {
                $this->work->reserve(\count($values), $repetitions);
                foreach ($values as $value) {
                    $this->work->bytes(\strlen($value));
                }
            }
        }
    }

    public function evaluation(LayerDefinition $layer, int $names): void
    {
        // Row, established shadow pair, explanation and each independent alternative.
        $this->work->reserve(3, $names);
        $this->criteria($layer->membership, 1 + $names * 3);
        $exposures = $layer->exposes() ?? [];
        $this->work->reserve(\count($exposures), 1 + $names * 2);
        foreach ($exposures as $pattern) {
            $this->work->bytes(\strlen($pattern->rawPattern));
        }
    }
}
