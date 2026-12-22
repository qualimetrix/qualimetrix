<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;

/**
 * Custom discovery may supply collection evidence alone. Never pair indices with a different roster.
 *
 * @phpstan-import-type AssignmentFacts from \Qualimetrix\Analysis\Run\Observation\ObservedPreparation
 */
final readonly class PreparedObservations
{
    public ?CollectionEvidence $collection;
    public ?PreparedSelection $selection;
    public ?GraphInputEvidence $graphInput;
    /** @var AssignmentFacts|null */
    public ?array $assignment;

    /** @param AssignmentFacts|null $assignment */
    public function __construct(CollectionEvidence|PreparedSelection|null $evidence, ?GraphInputEvidence $graphInput = null, ?array $assignment = null)
    {
        $this->selection = $evidence instanceof PreparedSelection ? $evidence : null;
        $this->collection = $evidence instanceof PreparedSelection ? $evidence->collection : $evidence;
        $this->graphInput = $this->collection === null ? null : $graphInput;
        $this->assignment = $this->graphInput === null ? null : $assignment;
    }
}
