<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Live inputs for comparison only. Never retain this object in a report or snapshot.
 *
 * @phpstan-type Schedule array{prepared: bool, queried: bool, paths: list<SymbolPath>|null}
 */
final readonly class RunEvidence
{
    /** @param array{binding: object, prepared: bool, queried: bool, paths: list<SymbolPath>|null} $assignment */
    public function __construct(
        public SourceRoster $roster,
        public DependencyGraphInterface $graph,
        public GraphInputEvidence $input,
        public LayerPolicyPreparationInterface $policy,
        public array $assignment,
    ) {}

    /** @return list<array{string, ?string}>|null Ordered spelling answers while the binding is current. */
    public function graphLookups(): ?array
    {
        return $this->isCurrent() ? $this->input->lookups : null;
    }

    public function isCurrent(): bool
    {
        return $this->policy->isCurrentBinding($this->assignment['binding']);
    }
}
