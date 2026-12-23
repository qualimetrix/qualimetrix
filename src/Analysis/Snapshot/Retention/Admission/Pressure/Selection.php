<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention\Admission\Pressure;

use LogicException;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Budget;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Decision;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Refusal;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Record;
use SplMinHeap;

/** A tentative removal sequence, visible to the caller only if every deficit is met. */
final class Selection
{
    /** @var list<array{string, int}> */
    private array $removals = [];
    /** @var list<string> */
    private array $directories = [];

    public function __construct(private readonly Usage $root) {}

    public function fitProject(ProjectQueue $publisher, Record $proposal, Budget $budget): bool
    {
        foreach ($publisher->trim($proposal) as $record) {
            $this->credit($publisher, $record);
        }
        while ($publisher->usage->exceeds($budget)) {
            $record = $publisher->take();
            if ($record === null) {
                return false;
            }
            $this->credit($publisher, $record);
        }

        return true;
    }

    /** @param array<string, ProjectQueue> $projects */
    public function fitDirectories(array $projects, ProjectQueue $publisher, int $limit): bool
    {
        $needed = \count($projects) - $limit;
        if ($needed <= 0) {
            return true;
        }
        $eligible = [];
        foreach ($projects as $queue) {
            if ($queue !== $publisher && $queue->canReleaseDirectory()) {
                $eligible[] = $queue;
            }
        }
        if (\count($eligible) < $needed) {
            return false;
        }
        usort($eligible, static function (ProjectQueue $a, ProjectQueue $b): int {
            $time = $a->directoryTime() <=> $b->directoryTime();

            return $time === 0 ? strcmp($a->project->key, $b->project->key) : $time;
        });
        foreach (\array_slice($eligible, 0, $needed) as $queue) {
            while (($record = $queue->take()) !== null) {
                $this->credit($queue, $record);
            }
            $this->directories[] = $queue->project->key;
        }

        return true;
    }

    /** @param array<string, ProjectQueue> $projects */
    public function fitRoot(array $projects, Budget $budget): Decision
    {
        /** @var SplMinHeap<array{int, string}> $heads */
        $heads = new SplMinHeap();
        foreach ($projects as $key => $queue) {
            $time = $queue->headTime();
            if ($time !== null) {
                $heads->insert([$time, $key]);
            }
        }
        while ($this->root->exceeds($budget)) {
            if ($heads->isEmpty()) {
                return Decision::refused(Refusal::RootPressure);
            }
            [, $key] = $heads->extract();
            $queue = $projects[$key];
            $this->credit($queue, $queue->take() ?? throw new LogicException('Empty snapshot queue in heap.'));
            $time = $queue->headTime();
            if ($time !== null) {
                $heads->insert([$time, $key]);
            }
        }

        return Decision::accepted($this->removals, $this->directories);
    }

    private function credit(ProjectQueue $queue, Record $record): void
    {
        $queue->usage->credit($record->bytes);
        $this->root->credit($record->bytes);
        $this->removals[] = [$queue->project->key, $record->entry->order];
    }
}
