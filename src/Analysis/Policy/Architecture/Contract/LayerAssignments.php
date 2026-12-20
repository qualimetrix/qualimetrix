<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract;

/** A subject remains observable even when no architecture views are configured. */
final readonly class LayerAssignments
{
    /** @param array<string, LayerAssignment> $byView Assignments in view declaration order. */
    public function __construct(
        public ?string $declaredSpelling,
        public bool $edgeEndOnly,
        public bool $policyDisabled,
        public array $byView,
    ) {}
}
