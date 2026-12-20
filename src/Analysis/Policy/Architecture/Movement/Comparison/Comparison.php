<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison;

use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementStatus;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingBasis;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingEntry;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingResult;

/** Counts gaps in the selected populations while retaining only bounded path examples. */
final class Comparison
{
    /** @var array<string, int> */
    private array $reasons = [];

    /** @var list<string> */
    private array $samples = [];

    /** @var list<MoveObservation> */
    private array $moves = [];

    /** @var list<NewObservation> */
    private array $additions = [];

    /** @var list<PairingEntry> */
    private array $ambiguous = [];

    /** @var list<string> */
    private readonly array $views;

    private function __construct(
        private readonly Assignments $base,
        private readonly Assignments $head,
    ) {
        $this->views = $head->names();
    }

    public static function duplicates(PairingResult $pairs): MovementStatus
    {
        $paths = [];
        foreach ([...$pairs->baseSamples, ...$pairs->headSamples] as $sample) {
            $paths[] = $sample->file->value();
        }

        return new MovementStatus('unavailable', array_filter([
            'duplicate-base-declaration' => $pairs->baseDuplicates,
            'duplicate-head-declaration' => $pairs->headDuplicates,
        ], static fn(int $count): bool => $count > 0), array_values(array_unique($paths)));
    }

    public static function judge(
        PairingResult $pairs,
        Assignments $base,
        Assignments $head,
        MovementSelection $selection,
    ): ComparisonResult {
        $comparison = new self($base, $head);
        foreach ($pairs->entries as $entry) {
            $comparison->observe($entry, $selection);
        }

        return new ComparisonResult(
            new MovementStatus(
                $comparison->reasons === [] ? 'complete' : 'partial',
                $comparison->reasons,
                $comparison->samples,
            ),
            $comparison->moves,
            $comparison->additions,
            $comparison->ambiguous,
        );
    }

    private function observe(PairingEntry $entry, MovementSelection $selection): void
    {
        if ($entry->basis->uncertain()) {
            $this->ambiguous[] = $entry;
            $this->gap($entry, $entry->basis->value);

            return;
        }

        if ($entry->basis === PairingBasis::NewDeclaration) {
            if ($selection !== MovementSelection::Moves) {
                $this->addition($entry);
            }

            return;
        }

        if ($selection !== MovementSelection::NewDeclarations) {
            $this->pair($entry);
        }
    }

    private function pair(PairingEntry $entry): void
    {
        $base = $entry->base ?? throw new LogicException('A movement pair requires a previous declaration.');
        foreach ($this->views as $view) {
            $move = new MoveObservation(
                $entry,
                $view,
                $this->base->previousOwner($view, $base->logical->symbolPath),
                $this->head->owner($view, $entry->head->logical->symbolPath),
            );
            $this->moves[] = $move;
            if ($move->uncertain) {
                $this->gap($entry, 'unknown-move-assignment');
            }
        }
    }

    private function addition(PairingEntry $entry): void
    {
        $assignments = [];
        foreach ($this->views as $view) {
            $assignments[$view] = $this->head->owner($view, $entry->head->logical->symbolPath);
        }
        $this->additions[] = new NewObservation($entry, $assignments);
        if (\in_array(false, $assignments, true)) {
            $this->gap($entry, 'unknown-new-assignment');
        }
    }

    private function gap(PairingEntry $entry, string $reason): void
    {
        $this->reasons[$reason] = ($this->reasons[$reason] ?? 0) + 1;
        $path = $entry->head->declaration->file->value();
        if (\count($this->samples) < 5 && !\in_array($path, $this->samples, true)) {
            $this->samples[] = $path;
        }
    }
}
