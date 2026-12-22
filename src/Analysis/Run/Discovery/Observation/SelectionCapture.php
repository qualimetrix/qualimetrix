<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use LogicException;
use Qualimetrix\Analysis\Run\Discovery\EntryKind;
use Qualimetrix\Analysis\Run\Discovery\WalkedEntryOutcome;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;

/** Scratch for a single discovery. Never refresh the realpath cache inside either selection pass. */
final class SelectionCapture
{
    /** @var list<array{string, EntryKind}> */
    public private(set) array $roots = [];

    /** @var array<int|string, EntryKind> */
    public private(set) array $skips = [];

    /** @var list<string>|null */
    private ?array $names = null;

    /** @var list<array{string, bool, string|false}> */
    private array $first = [];

    /** @var array<int, array{string, bool, string|false}> */
    private array $second = [];

    /** @var array<int, string> */
    private array $discarded = [];

    /** @var array<string, string> */
    private array $classes = [];

    private bool $finished = false;
    public private(set) bool $lost = false;

    public function __construct(private readonly ?ObservationBudget $budget = null, private readonly string $projectRoot = '') {}

    /** @phpstan-impure */
    private function reserve(int $entries, int $bytes, string|false ...$parts): bool
    {
        if ($this->lost) {
            return false;
        }
        if ($this->budget === null || $this->budget->reserve($entries, $bytes, ...$parts)) {
            return true;
        }
        $this->lost = true;
        $this->names = null;
        $this->roots = $this->skips = $this->first = $this->second = $this->discarded = $this->classes = [];

        return false;
    }

    /** @param list<array{AbsolutePath, EntryKind, ?RelativePath}> $roots */
    public function roots(array $roots): void
    {
        foreach ($roots as [$path, $kind]) {
            if (!$this->reserve(1, 0, $path->value())) {
                return;
            }
            $this->roots[] = [$path->value(), $kind];
        }
    }

    public function skipped(string $name, EntryKind $kind, string $input): void
    {
        // Two target probes and publications, plus the name and kind indexes.
        if ($this->reserve(12, 2 * \PHP_MAXPATHLEN, $name, $name, $name, $name, $input, $input)
            && $this->publication($input) && $this->publication($input)) {
            $this->skips[$name] ??= $kind;
        }
    }

    /** @phpstan-impure */
    private function publication(string $input): bool
    {
        // PathFactory::published resolves parent and root. The parent prefix,
        // join and relative prefix + result each need at most one more physical
        // width plus a leaf. Only parent "/" can introduce a double slash:
        // its split, resolved, imploded and absolute forms scale with the leaf.
        // Include dirname + basename and the two written names on refusal.
        $width = max(\PHP_MAXPATHLEN, \strlen($input));

        return $this->reserve(0, 2 * \PHP_MAXPATHLEN + 64, $input, $input, $input, $input, $this->projectRoot)
            && $this->reserve(0, $width) && $this->reserve(0, $width) && $this->reserve(0, $width);
    }

    public function walked(WalkedEntryOutcome $outcome): void
    {
        if ($this->lost) {
            return;
        }
        $this->names = [];
        foreach ($outcome->candidateNames() as $name) {
            if (!$this->reserve(1, 0, $name)) {
                return;
            }
            $this->names[] = $name;
        }
    }

    /** @param array{string, bool, string|false} $observation Lexical path, link flag, regular target */
    public function candidate(array $observation): void
    {
        $input = $observation[0];
        // First pass, two samples, the order index and one republication.
        if ($this->reserve(1, 2 * \PHP_MAXPATHLEN, $input, $observation[2], $input, $input, $input)
            && $this->publication($input)) {
            $this->first[] = $observation;
        }
    }

    /** @param array{string, bool, string|false} $observation Published name, link flag, link target */
    public function published(int $index, array $observation): void
    {
        // Second pass and compact winner row/bit, even for losers.
        if ($this->reserve(8, 1, $observation[0], $observation[2])) {
            $this->second[$index] = $observation;
        }
    }

    public function discard(int $index, string $reason): void
    {
        if ($this->reserve(1, 0, $reason)) {
            $this->discarded[$index] = $reason;
        }
    }

    public function classified(string $name, string $decision): void
    {
        if ($this->reserve(2, 0, $name, $decision, $name)) {
            $this->classes[$name] = $decision;
        }
    }

    /** @return list<SelectedCandidate> */
    public function finish(?string &$problem): array
    {
        if ($this->finished) {
            throw new LogicException('Selection capture already completed');
        }
        $this->finished = true;
        if ($this->names === null || \count($this->names) !== \count($this->first)
            || \count($this->second) !== \count($this->first) || !array_is_list($this->second)) {
            $problem ??= 'missing-pass';

            return [];
        }

        return $this->candidates($this->names, $problem);
    }

    /**
     * @param list<string> $names
     *
     * @return list<SelectedCandidate>
     */
    private function candidates(array $names, ?string &$problem): array
    {
        $rows = [];
        foreach ($this->first as $i => [$path, $link, $target]) {
            [$name, $secondLink, $secondTarget] = $this->second[$i];
            $decision = $this->discarded[$i] ?? $this->classes[$name] ?? 'missing';
            $row = new SelectedCandidate($path, $names[$i], $name, [$link, $secondLink], [$target, $secondTarget], $decision);
            $problem ??= $row->problem();
            $rows[] = $row;
        }

        return $rows;
    }
}
