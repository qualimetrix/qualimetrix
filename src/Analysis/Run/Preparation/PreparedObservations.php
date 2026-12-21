<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

/** Custom discovery may supply collection evidence alone. Never pair indices with a different roster. */
final readonly class PreparedObservations
{
    public ?CollectionEvidence $collection;
    public ?PreparedSelection $selection;

    public function __construct(CollectionEvidence|PreparedSelection|null $evidence)
    {
        $this->selection = $evidence instanceof PreparedSelection ? $evidence : null;
        $this->collection = $evidence instanceof PreparedSelection ? $evidence->collection : $evidence;
    }
}
