<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorVerdict;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\SkippedEntry;
use Qualimetrix\Analysis\Run\Discovery\EntryKind;
use Qualimetrix\Analysis\Run\Discovery\Scope\ScopeFacts;
use Qualimetrix\Analysis\Run\Discovery\Selection\CandidateAddress;
use Qualimetrix\Analysis\Run\Discovery\Selection\RootAddresses;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;

/** Walk and scope decisions retained independently of the raw candidate samples. */
final readonly class SelectionFacts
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
     * @param list<array{name: string, kind: EntryKind, link: bool, target: string|false}> $walkSkips
     */
    public function __construct(
        private AbsolutePath $root,
        public array $roots,
        public ?RootAddresses $addresses,
        public array $walkSkips,
        DiscoveredProjectFiles $files,
    ) {
        $this->skippedEntries = $files->skippedEntries;
        $this->namedExcluded = $files->namedExcluded;
        $this->selectorVerdicts = $files->selectorVerdicts;
        $this->scopeFacts = $files->scopeFacts;
    }

    public function publicationMatches(SelectedCandidate $candidate): bool
    {
        try {
            return CandidateAddress::published($candidate->input, $this->root)->value() === $candidate->published;
        } catch (LogicException) {
            return false;
        }
    }
}
