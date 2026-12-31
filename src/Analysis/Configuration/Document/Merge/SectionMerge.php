<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Document\Merge;

use Closure;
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

    /** @param Closure(array<string, ResolvedValueInterface>): array<string, ResolvedValueInterface> $select */
    public function projectPrefix(Closure $select): self
    {
        $prefix = new self($this->root);
        $prefix->sections = $select($this->sections);
        $prefix->merge->maps->inheritHistory($this->merge->maps);

        return $prefix;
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
