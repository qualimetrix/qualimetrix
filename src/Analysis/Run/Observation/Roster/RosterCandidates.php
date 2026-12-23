<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Run\Contract\Observation\SourceRoster;
use Qualimetrix\Analysis\Run\Preparation\CollectionEvidence;
use UnexpectedValueException;

/**
 * Replay the two target passes from recorded samples only.
 *
 * @phpstan-import-type Candidate from SourceRoster
 * @phpstan-import-type Selection from SourceRoster
 */
final class RosterCandidates
{
    /** @var list<int|Candidate> */
    public private(set) array $candidates = [];
    public private(set) string $winnerLinks = '';
    /** @var list<array{string,string}> */
    public private(set) array $headers = [];
    /** @var array<string, string> */
    public private(set) array $generated = [];
    private int $index = 0;

    public function __construct(
        private readonly CollectionEvidence $collection,
        private readonly string $policy,
        private readonly ?string $problem,
    ) {}

    /**
     * Write each compact link bit with its index. A single bitmap row would
     * exceed the record limit for large projects.
     *
     * @param Selection $selection
     *
     * @return iterable<list<mixed>>
     */
    public static function encode(array $selection): iterable
    {
        foreach ($selection['candidates'] as $candidate) {
            if (\is_int($candidate)) {
                yield ['winner', $candidate, $selection['winnerLinks'][$candidate] ?? null];
                continue;
            }
            yield [
                'candidate', $candidate['input'], $candidate['walkName'], $candidate['published'],
                ...$candidate['linkFlags'], $candidate['regularTarget'], $candidate['linkTarget'], $candidate['decision'],
            ];
            $binding = $candidate['binding'];
            if ($binding !== null) {
                yield ['sample', $binding['canonicalPath'], $binding['device'], $binding['inode'], $binding['size'], $binding['mtime'], $binding['ctime']];
            }
        }
    }

    public function read(RosterStream $stream): void
    {
        if ($this->problem === null && !$this->collection->hasCompleteProof()) {
            throw new UnexpectedValueException('Missing collection proof.');
        }
        while ($stream->at('winner') || $stream->at('candidate')) {
            if ($stream->at('winner')) {
                [, $index, $bit] = $stream->take('winner', 3);
                $this->winner($index, $bit);
            } else {
                $this->raw(RosterCandidate::read($stream));
            }
        }
        if ($this->index !== \count($this->collection->outcomes)) {
            throw new UnexpectedValueException('Incomplete candidate roster.');
        }
        $this->checkDecisions();
    }

    /** Compact indices follow discovery order, independent of coverage sorting. */
    private function winner(int $index, string $bit): void
    {
        $proof = $this->collection->outcomes[$index]->proof ?? null;
        if ($this->problem !== null || $index !== $this->index || !\in_array($bit, ['0', '1'], true)
            || $proof === null || ($this->policy === 'Exclude' && $proof->generated)) {
            throw new UnexpectedValueException('Invalid winner.');
        }
        $this->winnerLinks .= $bit;
        $this->candidates[] = $this->index++;
    }

    /**
     * Only winners consume parser outcomes. An unreadable header instead
     * contributes a failure after the walk's own skipped entries.
     *
     * @param Candidate $row
     */
    private function raw(array $row): void
    {
        if ($this->problem === null) {
            RosterCandidate::requireStable($row);
        }
        $this->candidates[] = $row;
        $decision = $row['decision'];
        if (RosterCandidate::loss($decision) !== null) {
            return;
        }
        if ($decision === ($this->policy === 'Include' ? 'include' : 'eligible')) {
            $this->rawWinner($row);
            return;
        }
        $this->filtered($decision, $row['input'], $row['published']);
    }

    private function filtered(string $decision, string $input, string $published): void
    {
        if ($this->policy !== 'Exclude') {
            throw new UnexpectedValueException('Unexpected filter decision.');
        }
        if ($decision === 'generated') {
            $this->generated[$published] = 'generated';
        } elseif ($decision === 'unreadable' && $this->problem !== null) {
            $this->headers[] = [$input, $published];
        } else {
            throw new UnexpectedValueException('Unknown filter decision.');
        }
    }

    /**
     * After a retry, the last parser binding may differ from the walk
     * sample. Both observations still refer to the same named input.
     *
     * @param Candidate $row
     */
    private function rawWinner(array $row): void
    {
        $slot = $this->collection->outcomes[$this->index++]->slot ?? null;
        if ($this->problem === null || $slot === null || $slot->lexicalPath->value() !== $row['input']
            || $slot->publishedPath->value() !== $row['published']) {
            throw new UnexpectedValueException('Invalid raw winner.');
        }
    }

    private function checkDecisions(): void
    {
        $regular = $this->regularTargets();
        $links = $names = [];
        foreach ($this->candidates as $candidate) {
            [$target, $name, $recorded] = $this->secondPass($candidate);
            $loss = RosterCandidate::claim($target, $name, $regular, $links, $names);
            if ($recorded !== $loss) {
                throw new UnexpectedValueException('Inconsistent candidate loss.');
            }
        }
    }

    /**
     * @param int|Candidate $candidate
     *
     * @return array{string|false,string,?string}
     */
    private function secondPass(int|array $candidate): array
    {
        if (\is_int($candidate)) {
            return [$this->target($candidate, '1'), $this->collection->outcomes[$candidate]->slot->publishedPath->value(), null];
        }

        return [$candidate['linkTarget'], $candidate['published'], RosterCandidate::loss($candidate['decision'])];
    }

    /** @return array<string,true> */
    private function regularTargets(): array
    {
        $regular = [];
        foreach ($this->candidates as $candidate) {
            $target = \is_int($candidate) ? $this->target($candidate, '0') : $candidate['regularTarget'];
            if ($target !== false) {
                $regular[$target] = true;
            }
        }

        return $regular;
    }

    private function target(int $index, string $bit): string|false
    {
        return $this->winnerLinks[$index] === $bit ? ($this->collection->outcomes[$index]->slot->binding->canonicalPath ?? false) : false;
    }
}
