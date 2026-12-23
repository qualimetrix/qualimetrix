<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention\Admission\Pressure;

use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryCategory;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\ProjectUsage;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Record;
use Qualimetrix\Analysis\Snapshot\Retention\Charge;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryAction;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryRetention;

/** The proposed record counts toward limits but never enters the eviction queue. */
final class ProjectQueue
{
    public readonly Usage $usage;
    private int $lastOrder = 0;
    private int $lastTime = 0;

    /** @var array<int, Record> */
    private array $automatic = [];

    public function __construct(public readonly ProjectUsage $project, Usage $root)
    {
        $this->usage = new Usage();
        $seen = [];
        foreach ($project->records as $record) {
            $entry = $record->entry;
            if (isset($seen[$entry->order])) {
                throw new InvalidArgumentException('Duplicate snapshot publication order.');
            }
            $seen[$entry->order] = true;
            $this->account($record, $root);
            if ($entry->order > $this->lastOrder) {
                $this->lastOrder = $entry->order;
                $this->lastTime = $entry->publishedAt;
            }
            if ($entry->category === HistoryCategory::Automatic) {
                $this->automatic[$entry->order] = $record;
            }
        }
        krsort($this->automatic);
        foreach ($project->reservations as $pending) {
            $this->account($pending, $root);
        }
    }

    public function propose(Record $record, Usage $root): void
    {
        if ($record->entry->order <= $this->lastOrder) {
            throw new InvalidArgumentException('Snapshot proposal must advance publication order.');
        }
        $this->account($record, $root);
    }

    private function account(Charge $charge, Usage $root): void
    {
        $this->usage->charge($charge);
        $root->charge($charge);
    }

    /** @return iterable<Record> */
    public function trim(Record $proposal): iterable
    {
        if ($proposal->entry->category !== HistoryCategory::Automatic) {
            return;
        }
        $entries = [$proposal->entry];
        foreach ($this->automatic as $record) {
            $entries[] = $record->entry;
        }
        foreach ((new HistoryRetention())->removals($entries, HistoryAction::Trim, 0) as $order) {
            $record = $this->automatic[$order];
            unset($this->automatic[$order]);
            yield $record;
        }
    }

    public function canReleaseDirectory(): bool
    {
        return $this->project->reclaimable && $this->project->reservations === [] && !$this->usage->hasProtected();
    }

    /** Empty directories precede even a publication at epoch zero. */
    public function directoryTime(): int
    {
        return $this->lastOrder === 0 ? -1 : $this->lastTime;
    }

    public function headTime(): ?int
    {
        $order = array_key_last($this->automatic);

        return $order === null ? null : $this->automatic[$order]->entry->publishedAt;
    }

    public function take(): ?Record
    {
        return array_pop($this->automatic);
    }
}
