<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\EntryKind;
use Qualimetrix\Core\Path\AbsolutePath;

/** A consistent walk establishes neither parser agreement nor freshness. */
final readonly class SelectionEvidence
{
    public SelectionFacts $facts;

    /**
     * @param list<array{string, EntryKind}> $roots
     * @param list<array{name: string, kind: EntryKind, link: bool, target: string|false}> $skips
     * @param list<SelectedCandidate> $candidates
     */
    public function __construct(
        AbsolutePath $root,
        DiscoveredProjectFiles $files,
        array $roots,
        array $skips,
        public array $candidates,
        public ?string $problem,
    ) {
        $this->facts = new SelectionFacts($root, $roots, $files->candidates->sources?->roots->addresses(), $skips, $files);
    }
}
