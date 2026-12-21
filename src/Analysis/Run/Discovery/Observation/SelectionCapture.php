<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use LogicException;
use Qualimetrix\Analysis\Run\Discovery\EntryKind;
use Qualimetrix\Analysis\Run\Discovery\WalkedEntryOutcome;
use Qualimetrix\Analysis\Run\Source\SourceStat;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;

/** Scratch for a single discovery. Never refresh the realpath cache inside either selection pass. */
final class SelectionCapture
{
    /** @var list<array{string, EntryKind}> */
    public private(set) array $roots = [];

    /** @var array<string, EntryKind> */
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

    /** @param list<array{AbsolutePath, EntryKind, ?RelativePath}> $roots */
    public function roots(array $roots): void
    {
        foreach ($roots as [$path, $kind]) {
            $this->roots[] = [$path->value(), $kind];
        }
    }

    public function walked(WalkedEntryOutcome $outcome): void
    {
        [$this->names, $this->skips] = $outcome->decisions();
    }

    /** @param array{string, bool, string|false} $observation Lexical path, link flag, regular target */
    public function candidate(array $observation): void
    {
        $this->first[] = $observation;
    }

    /** @param array{string, bool, string|false} $observation Published name, link flag, link target */
    public function published(int $index, array $observation): void
    {
        $this->second[$index] = $observation;
    }

    public function discard(int $index, string $reason): void
    {
        $this->discarded[$index] = $reason;
    }

    public function classified(string $name, string $decision): void
    {
        $this->classes[$name] = $decision;
    }

    /** @return list<SelectedCandidate> */
    public function finish(?string &$problem): array
    {
        if ($this->finished) {
            throw new LogicException('Selection capture already completed');
        }
        $this->finished = true;
        if ($this->names === null || \count($this->names) !== \count($this->first) || array_keys($this->second) !== array_keys($this->first)) {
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
            $row = new SelectedCandidate($path, $names[$i], $name, [$link, $secondLink], $link ? $secondTarget : $target, $decision, SourceStat::capture($path));
            $problem ??= $row->problem();
            $rows[] = $row;
        }

        return $rows;
    }
}
