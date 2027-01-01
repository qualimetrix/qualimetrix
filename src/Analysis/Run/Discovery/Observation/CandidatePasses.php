<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Analysis\Run\Discovery\Scope\DirectionSources;
use Qualimetrix\Analysis\Run\Source\SourceStat;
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

    private ?SelectedCandidate $unreadable = null;

    public private(set) ?DirectionSources $direction = null;

    public function __construct(private readonly AssignmentBudget $work) {}

    public function observeDirections(): void
    {
        $budget = new InventoryBudget(storageBytes: 134_217_728);
        $this->direction = new DirectionSources($budget->admit(...));
    }

    /** @param iterable<string> $names */
    public function walked(iterable $names): void
    {
        foreach ($names as $name) {
            if (!$this->reserve($this->work->walk, '', $name)) {
                return;
            }
            $this->walked[] = $name;
        }
    }

    /** @param array{string, bool, string|false} $choice */
    public function candidate(array $choice): void
    {
        [$input, $link, $target] = $choice;
        if (!$this->reserve($this->work->choice, $input, (string) $target)) {
            return;
        }
        $sample = SelectedCandidate::firstSample($choice);
        if ($sample === null) {
            $this->fail('Unstable regular target during candidate selection.');
            return;
        }
        $this->first[] = [$input, $link, $sample];
    }

    /** @param array{string, bool, string|false} $choice */
    public function published(int $index, string $input, array $choice): void
    {
        [$name, $link, $target] = $choice;
        if (!$this->reserve($this->work->publication, $name, (string) $target)) {
            return;
        }
        $row = $this->first[$index] ?? null;
        if (!SelectedCandidate::sameRoute($row, $input, $choice)) {
            $this->fail('Candidate route changed between selection passes.');
            return;
        }
        if ($link) {
            $this->first[$index][2]['canonicalPath'] = (string) $target;
        }
        $expected = $this->first[$index][2];
        if (!SelectedCandidate::matchesChoice($input, $expected, $choice)) {
            $this->fail('Candidate identity changed between selection passes.');
            return;
        }
        $this->names[$index] = $name;
    }

    public function discard(int $index, string $reason): void
    {
        if (isset($this->names[$index])) {
            $this->discarded[$index] = $reason;
        }
    }

    /** @param array<string, SplFileInfo> $files */
    public function seal(array $files): void
    {
        try {
            if ($this->sealed || \count($this->first) !== \count($this->walked)) {
                $this->fail('A candidate was lost before selection.');
                return;
            }
            $this->confirmWinners($files);
            if (!$this->sealed) {
                $this->fail('The selected candidate list is incomplete.');
            }
        } finally {
            $this->walked = $this->first = $this->names = $this->discarded = [];
        }
    }

    /** @param array<string, SplFileInfo> $files */
    private function confirmWinners(array $files): void
    {
        foreach ($this->first as $index => $first) {
            $input = $first[0];
            $name = $this->names[$index] ?? '';
            if (!$this->reserve($this->work->retention, $input, $name)) {
                return;
            }
            $decision = $this->discarded[$index] ?? 'winner';
            $row = SelectedCandidate::confirmed($this->work->project, $this->walked[$index], $name, $first, $decision);
            if ($row === null) {
                $this->fail('Candidate selection could not be confirmed.');
                return;
            }
            if ($decision === 'winner') {
                if (!isset($files[$name]) || !$row->winnerMatches($files[$name]->getPathname(), $this->direction)) {
                    $this->fail('Candidate winner differs from the selected input.');
                    return;
                }
                $this->winners[$name] = $row;
            }
            $this->routes[] = $row;
        }
        $this->sealed = \count($files) === \count($this->winners);
    }

    public function unreadable(string $name, string $input): void
    {
        $row = $this->winners[$name] ?? null;
        if ($row?->input === $input) {
            $this->unreadable ??= $row;
            if ($this->direction !== null) {
                $this->direction->fail($this->missing($row));
                unset($this->winners[$name]);
            }
        }
    }

    public function missing(SelectedCandidate $row): string
    {
        return $this->unreadable === $row
            ? 'The generated header could not be read or classified for a selected input.'
            : 'The delivered inputs differ from the selected candidates.';
    }

    public function confirmed(): bool
    {
        return $this->checkRoutes($this->work->delivery);
    }

    public function finalConfirmation(): bool
    {
        return $this->checkRoutes($this->work->final);
    }

    private function checkRoutes(InventoryBudget $pass): bool
    {
        if (!$this->sealed) {
            return false;
        }
        foreach ($this->routes as $row) {
            if (!$pass->confirm($row->input, $row->published) || !$row->confirmedRoute($this->work->project, $this->direction)) {
                $this->fail($pass->explain($pass->stage, 'A candidate route changed after selection.'));

                return false;
            }
        }

        return true;
    }

    private function reserve(InventoryBudget $pass, string $path, string $name): bool
    {
        if ($this->problem !== null) {
            return false;
        }
        if (!$pass->admit($path, $name)) {
            $this->fail($pass->stage . ': ' . $pass->refusal);

            return false;
        }

        return true;
    }

    public function fail(string $reason): void
    {
        $this->problem ??= $reason;
        $this->walked = $this->first = $this->names = $this->discarded = [];
        $this->winners = $this->routes = [];
        $this->unreadable = null;
        $this->sealed = false;
    }
}
