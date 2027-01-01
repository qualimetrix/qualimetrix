<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Analysis\Run\Source\SourceStat;
use Qualimetrix\Core\Path\AbsolutePath;
use SplFileInfo;

/**
 * Observe arbitration without refreshing realpaths until both passes have finished.
 *
 * @phpstan-import-type Sample from SourceStat
 */
final class CandidatePasses
{
    /** @var list<string> */
    private array $walked = [];
    /** @var list<array{string, bool, Sample}> */
    private array $first = [];
    /** @var array<int, string> */
    private array $names = [];
    /** @var array<int, string> */
    private array $discarded = [];
    /** @var list<SelectedCandidate> */
    private array $routes = [];
    /** @var array<string, SelectedCandidate> */
    public private(set) array $winners = [];
    public private(set) ?string $problem = null;
    private bool $sealed = false;

    public function __construct(private readonly AbsolutePath $root, private readonly InventoryBudget $budget) {}

    /** @param iterable<string> $names */
    public function walked(iterable $names): void
    {
        foreach ($names as $name) {
            if (!$this->reserve('', $name)) {
                return;
            }
            $this->walked[] = $name;
        }
    }

    /** @param array{string, bool, string|false} $choice */
    public function candidate(array $choice): void
    {
        [$input, $link, $target] = $choice;
        if (!$this->reserve($input, (string) $target)) {
            return;
        }
        $sample = SourceStat::duringSelection($input, (string) $target);
        if ($sample === null || (!$link && $target === false) || SourceStat::observedLink($input) !== $link) {
            $this->problem = 'Unstable regular target during candidate selection.';
            return;
        }
        $this->first[] = [$input, $link, $sample];
    }

    /** @param array{string, bool, string|false} $choice */
    public function published(int $index, string $input, array $choice): void
    {
        [$name, $link, $target] = $choice;
        if (!$this->reserve($name, (string) $target)) {
            return;
        }
        $row = $this->first[$index] ?? null;
        if ($row === null || $row[0] !== $input || $row[1] !== $link) {
            $this->problem = 'Candidate route changed between selection passes.';
            return;
        }
        if ($link) {
            $this->first[$index][2]['canonicalPath'] = (string) $target;
        }
        $expected = $this->first[$index][2];
        if (!self::matchesChoice($input, $expected, $choice)) {
            $this->problem = 'Candidate identity changed between selection passes.';
            return;
        }
        $this->names[$index] = $name;
    }

    /**
     * @param Sample $expected
     * @param array{string, bool, string|false} $choice
     */
    private static function matchesChoice(string $input, array $expected, array $choice): bool
    {
        return $expected['canonicalPath'] !== ''
            && SourceStat::duringSelection($input, $expected['canonicalPath']) === $expected
            && SourceStat::observedLink($input) === $choice[1];
    }

    public function discard(int $index, string $reason): void
    {
        if ($this->problem === null) {
            $this->discarded[$index] = $reason;
        }
    }

    /** @param array<string, SplFileInfo> $files */
    public function seal(array $files): void
    {
        try {
            if (\count($this->first) !== \count($this->walked)) {
                $this->problem ??= 'A candidate was lost before selection.';
                return;
            }
            $this->confirmWinners($files);
        } finally {
            $this->walked = $this->first = $this->names = $this->discarded = [];
            if (!$this->sealed) {
                $this->winners = $this->routes = [];
            }
        }
    }

    /** @param array<string, SplFileInfo> $files */
    private function confirmWinners(array $files): void
    {
        foreach ($this->first as $index => $first) {
            $input = $first[0];
            $name = $this->names[$index] ?? '';
            if (!$this->reserve($input, $name)) {
                return;
            }
            $decision = $this->discarded[$index] ?? 'winner';
            $row = SelectedCandidate::confirmed($this->root, $this->walked[$index], $name, $first, $decision);
            if ($row === null) {
                $this->problem = 'Candidate selection could not be confirmed.';
                return;
            }
            if ($decision === 'winner') {
                if (!isset($files[$name]) || $files[$name]->getPathname() !== $input) {
                    $this->problem = 'Candidate winner differs from the selected input.';
                    return;
                }
                $this->winners[$name] = $row;
            }
            $this->routes[] = $row;
        }
        $this->sealed = \count($files) === \count($this->winners);
    }

    public function confirmed(): bool
    {
        if (!$this->sealed || $this->problem !== null) {
            return false;
        }
        foreach ($this->routes as $row) {
            if (!$this->reserve($row->input, $row->published) || !$row->stillMatches() || !$row->publishedAsExpected($this->root)) {
                $this->problem ??= 'A candidate route changed after selection.';

                return false;
            }
        }

        return true;
    }

    private function reserve(string $path, string $name): bool
    {
        if ($this->problem === null && $this->budget->admit($path, $name)) {
            return true;
        }
        $this->problem ??= 'Candidate selection exceeded the assignment evidence budget.';

        return false;
    }
}
