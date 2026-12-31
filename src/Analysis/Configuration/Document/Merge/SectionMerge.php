<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Document\Merge;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedDocument;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;

/** The synthetic root has no writers. Delivery options cannot affect another section's history. */
final class SectionMerge
{
    private readonly LayerMerge $merge;

    /** @var array<string, ResolvedValueInterface> */
    private array $sections = [];

    public function __construct(private readonly NodeSchema $root)
    {
        $this->merge = new LayerMerge();
    }

    /** @return array<string, ResolvedValueInterface>|null A deletion requires replay to recover section-specific history. */
    public function reusableSections(): ?array
    {
        return $this->merge->maps->removals === [] ? $this->sections : null;
    }

    /** @param array<string, ResolvedValueInterface> $entries */
    public function append(array $entries): void
    {
        foreach ($entries as $key => $entry) {
            $section = $this->merge->merge($this->root->fields[$key], $this->sections[$key] ?? null, $entry);
            if ($section === null) {
                unset($this->sections[$key]);
            } else {
                $this->sections[$key] = $section;
            }
        }
    }

    public function document(?ResolvedDocument $project = null): ResolvedDocument
    {
        return new ResolvedDocument(
            $this->root,
            $this->sections,
            $this->merge->diagnostics(),
            $this->merge->maps->removals,
            $this->merge->maps->retiredWriters,
            $project,
        );
    }
}
