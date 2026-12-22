<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRoster;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectedCandidate;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Analysis\Run\Preparation\CollectionEvidence;
use Qualimetrix\Analysis\Run\Preparation\PreparedSelection;

/**
 * Walk decisions in discovery order. Only admitted winners consume a parser slot.
 *
 * @phpstan-import-type Candidate from SourceRoster
 */
final class CandidateDecisions
{
    /** @var list<array{string, string}> */
    public private(set) array $headers = [];
    /** @var array<string, string> */
    public private(set) array $generated = [];
    private int $index = 0;
    private readonly string $winner;

    public function __construct(
        private readonly ObservationBudget $budget,
        private readonly PreparedSelection $selection,
        private readonly CollectionEvidence $collection,
    ) {
        $this->winner = $selection->policy === GeneratedFilePolicy::Include ? 'include' : 'eligible';
    }

    /** @return list<int|Candidate>|null */
    public function capture(): ?array
    {
        $rows = [];
        foreach ($this->selection->candidates as $candidate) {
            $row = \is_int($candidate) ? $this->compact($candidate) : $this->raw($candidate);
            if ($row === null) {
                return null;
            }
            $rows[] = $row;
        }
        $bits = $this->selection->problem === null ? $this->index : 0;
        if ($this->index !== \count($this->collection->outcomes) || \strlen($this->selection->winnerLinks) !== $bits
            || \count($this->generated) !== $this->selection->facts->scopeFacts->generatedExcluded) {
            return null;
        }

        return $rows;
    }

    private function compact(int $index): ?int
    {
        if (!$this->budget->row() || $this->selection->problem !== null || $index !== $this->index) {
            return null;
        }

        return $this->index++;
    }

    /** @return Candidate|null */
    private function raw(SelectedCandidate $row): ?array
    {
        if (!$this->budget->row(
            $row->input,
            $row->walkName,
            $row->published,
            $row->decision,
            $row->binding['canonicalPath'] ?? null,
            $row->regularTarget === false ? null : $row->regularTarget,
            $row->linkTarget === false ? null : $row->linkTarget,
        )) {
            return null;
        }
        $valid = $row->decision === $this->winner ? $this->admitted($row) : $this->discarded($row);
        if (!$valid) {
            return null;
        }

        return [
            'input' => $row->input, 'walkName' => $row->walkName, 'published' => $row->published,
            'linkFlags' => $row->linkFlags, 'regularTarget' => $row->regularTarget, 'linkTarget' => $row->linkTarget,
            'decision' => $row->decision, 'binding' => $row->binding,
        ];
    }

    private function admitted(SelectedCandidate $row): bool
    {
        $slot = $this->collection->outcomes[$this->index++]->slot ?? null;

        return $this->selection->problem !== null && $slot !== null
            && $slot->lexicalPath->value() === $row->input && $slot->publishedPath->value() === $row->published;
    }

    private function discarded(SelectedCandidate $row): bool
    {
        if (\in_array($row->decision, ['regular-target', 'earlier-link', 'published-collision'], true)) {
            return true;
        }
        if ($this->selection->policy === GeneratedFilePolicy::Include || isset($this->generated[$row->published])) {
            return false;
        }
        if ($row->decision === 'unreadable') {
            $this->headers[] = [$row->input, $row->published];

            return true;
        }
        if ($row->decision !== 'generated') {
            return false;
        }
        $this->generated[$row->published] = 'generated';

        return true;
    }
}
