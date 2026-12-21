<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorVerdict;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\SkippedEntry;
use Qualimetrix\Analysis\Run\Discovery\EntryKind;
use Qualimetrix\Analysis\Run\Discovery\ScopeFacts;
use Qualimetrix\Analysis\Run\Discovery\Selection\RootAddresses;
use Qualimetrix\Core\Path\RelativePath;

/** Private decisions only. A consistent walk establishes neither parser agreement nor freshness. */
final readonly class SelectionEvidence
{
    /** @var list<SkippedEntry> */
    public array $skippedEntries;

    /** @var list<RelativePath> */
    public array $namedExcluded;

    /** @var list<ExcludeSelectorVerdict> */
    public array $selectorVerdicts;

    public ScopeFacts $scopeFacts;

    /**
     * @param list<array{string, EntryKind}> $roots
     * @param list<SelectedCandidate> $candidates
     * @param list<array{name: string, kind: EntryKind, link: bool, target: string|false}> $walkSkips
     */
    public function __construct(
        public array $roots,
        public ?RootAddresses $addresses,
        public array $candidates,
        public array $walkSkips,
        DiscoveredProjectFiles $files,
        public ?string $problem,
    ) {
        $this->skippedEntries = $files->skippedEntries;
        $this->namedExcluded = $files->namedExcluded;
        $this->selectorVerdicts = $files->selectorVerdicts;
        $this->scopeFacts = $files->scopeFacts;
    }
}
