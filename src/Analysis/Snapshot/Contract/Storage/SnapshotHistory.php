<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryAction;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryEntry;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryRetention;
use UnexpectedValueException;

/**
 * @phpstan-import-type Descriptor from ProjectFilesInterface
 *
 * @phpstan-type Outcome array{removed:int, temporary:int, skipped:int}
 * @phpstan-type Snapshot array{id:string, created:int, scope:string, category:string, pin:?string}
 * @phpstan-type Listing array{snapshots:list<Snapshot>, total:int, skipped:int}
 */
final readonly class SnapshotHistory
{
    public function __construct(private ProjectFilesInterface $files) {}

    /**
     * Count every validated publication, retaining only the newest requested descriptors.
     * Publication order survives clock rollback. Body integrity is checked on fixed reads.
     *
     * @return Listing
     */
    public function listing(int $limit): array
    {
        $inventory = $this->files->inventory();
        $snapshots = [];
        $total = $skipped = 0;
        for ($row = end($inventory); $row !== false; $row = prev($inventory)) {
            $publication = $this->publication($row);
            if ($publication === null) {
                ++$skipped;
                continue;
            }
            ++$total;
            if ($total <= $limit) {
                $snapshots[] = [
                    'id' => $publication->id,
                    'created' => $publication->created,
                    'scope' => $publication->scope,
                    'category' => $publication->category->name,
                    'pin' => $publication->pin,
                ];
            }
        }

        return compact('snapshots', 'total', 'skipped');
    }

    /** @return Outcome */
    public function trim(): array
    {
        return $this->apply(HistoryAction::Trim, 0);
    }

    /** @return Outcome */
    public function prune(): array
    {
        return $this->apply(HistoryAction::Prune, 0);
    }

    /** @return Outcome */
    public function clear(int $now): array
    {
        return $this->apply(HistoryAction::Clear, $now);
    }

    /** @return Outcome */
    public function age(int $now): array
    {
        return $this->apply(HistoryAction::Age, $now);
    }

    /** @return Outcome */
    private function apply(HistoryAction $action, int $now): array
    {
        $inventory = $this->files->inventory();
        $entries = [];
        foreach ($inventory as $order => $row) {
            $publication = $this->publication($row);
            if ($publication !== null) {
                $entries[] = new HistoryEntry($order, $publication->scope, $publication->category, $publication->created);
            }
        }
        $orders = (new HistoryRetention())->removals($entries, $action, $now);
        $removed = $this->files->remove(array_intersect_key($inventory, array_flip($orders)));
        $skipped = \count($inventory) - \count($entries) + \count($orders) - $removed;
        $temporary = 0;
        if ($action === HistoryAction::Age || $action === HistoryAction::Clear) {
            $sweep = $this->files->sweepTemporary($now);
            $temporary = $sweep['removed'];
            $skipped += $sweep['skipped'];
        }

        return compact('removed', 'temporary', 'skipped');
    }

    /** @param Descriptor $row */
    private function publication(array $row): ?Publication
    {
        if ($row['terminal'] === null) {
            return null;
        }
        try {
            $publication = Publication::read($row['terminal'], null);
        } catch (UnexpectedValueException) {
            return null;
        }
        if ($publication->project !== $this->files->projectKey() || $publication->suffix() !== $row['suffix']) {
            return null;
        }

        return $publication;
    }
}
