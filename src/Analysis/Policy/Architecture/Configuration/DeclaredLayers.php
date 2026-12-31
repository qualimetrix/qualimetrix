<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Configuration;

use InvalidArgumentException;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;

/** Templates can be referenced before expansion but cannot yet own declarations. */
final readonly class DeclaredLayers
{
    /** @var list<string> */
    public array $names;
    public LayerRegistry $registry;

    /** @param list<LayerDefinition|TemplateLayerDefinition> $entries */
    public function __construct(array $entries, SectionSpot $layers)
    {
        $names = $static = [];
        foreach ($entries as $entry) {
            if ($entry instanceof LayerDefinition) {
                $static[] = $entry;
                $names[] = $entry->name();
            } else {
                $names[] = $entry->nameTemplate();
            }
        }
        $this->names = $names;
        try {
            $this->registry = new LayerRegistry($static);
        } catch (InvalidArgumentException $e) {
            throw $layers->refusal(\sprintf('%s: %s', $layers->display(), $e->getMessage()));
        }
    }
}
