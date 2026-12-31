<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

use LogicException;

/** One authored named type that this run did not meet. */
final readonly class UnmatchedTypeOccurrence
{
    public function __construct(
        public NamedType $namedType,
        public ?string $suggestedSpelling,
    ) {}

    /**
     * The type and the authored path alone. `architecture.layers` is replaced
     * whole by its last writer, so one run's criteria all share one file and
     * the path names a single value of it: the file, its importers, its layer
     * index and line would only re-identify the finding when the criterion
     * moves into an imported file or a preset is added below it.
     *
     * @return array<string, string>
     */
    public function identityEvidence(): array
    {
        return [
            'fqn' => $this->namedType->fqn,
            'path' => json_encode($this->namedType->provenance->path ?? [], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES),
        ];
    }

    /**
     * Collapse expanded template copies back to the criterion the author can edit.
     *
     * @param list<LayerDefinition|TemplateLayerDefinition> $entries
     *
     * @return list<NamedType>
     */
    public static function declared(array $entries): array
    {
        $types = [];
        foreach ($entries as $entry) {
            $membership = $entry instanceof TemplateLayerDefinition ? $entry->membership : $entry->membership();
            foreach ([$membership->namedTypes, $membership->exclude->namedTypes ?? []] as $declared) {
                foreach ($declared as $type) {
                    $identity = self::identityOf($type);
                    if (isset($types[$identity]) && serialize($types[$identity]->provenance) !== serialize($type->provenance)) {
                        throw new LogicException(\sprintf('Two writes of "%s" share the authored path %s; an occurrence identity without the writer would merge them.', $type->fqn, $type->provenance->displayPath()));
                    }
                    $types[$identity] = $type;
                }
            }
        }

        return array_values($types);
    }

    public static function identityOf(NamedType $type): string
    {
        $occurrence = new self($type, null);

        return json_encode($occurrence->identityEvidence(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }
}
