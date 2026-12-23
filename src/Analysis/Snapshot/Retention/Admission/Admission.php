<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention\Admission;

use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\AdmissionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Decision;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\ProjectUsage;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Proposal;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Refusal;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Pressure\ProjectQueue;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Pressure\Selection;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Pressure\Usage;

final class Admission implements AdmissionInterface
{
    public function admit(array $projects, Proposal $proposal, Limits $limits): Decision
    {
        $root = new Usage();
        $queues = $this->queues($projects, $root, $proposal);
        if (!$this->committedFits($projects, $limits)) {
            return Decision::refused(Refusal::Unreconciled);
        }

        return $this->evaluate($queues, $root, $proposal, $limits);
    }

    /** @param list<ProjectUsage> $projects */
    public function decide(array $projects, Proposal $proposal, Limits $limits): Decision
    {
        $root = new Usage();

        return $this->evaluate($this->queues($projects, $root, $proposal), $root, $proposal, $limits);
    }

    /** @param array<string, ProjectQueue> $queues */
    private function evaluate(array $queues, Usage $root, Proposal $proposal, Limits $limits): Decision
    {
        $publisher = $queues[':' . $proposal->project];
        if ($proposal->record->bytes > $limits->maxRecordBytes) {
            return Decision::refused(Refusal::RecordSize);
        }
        $refusal = $this->protectedLimit($queues, $root, $limits);
        if ($refusal !== null) {
            return Decision::refused($refusal);
        }

        $selection = new Selection($root);
        if (!$selection->fitProject($publisher, $proposal->record, $limits->project)) {
            return Decision::refused(Refusal::ProjectPressure);
        }
        if (!$selection->fitDirectories($queues, $publisher, $limits->directories)) {
            return Decision::refused(Refusal::DirectoryPressure);
        }

        return $selection->fitRoot($queues, $limits->root);
    }

    /** @param list<ProjectUsage> $projects */
    private function committedFits(array $projects, Limits $limits): bool
    {
        $root = new Usage();
        $occupied = 0;
        $protected = 0;
        foreach ($projects as $project) {
            if ($project->records === []) {
                continue;
            }
            ++$occupied;
            $local = new Usage();
            foreach ($project->records as $record) {
                if ($record->bytes > $limits->maxRecordBytes) {
                    return false;
                }
                $local->charge($record);
                $root->charge($record);
            }
            if (!$local->fitsWithin($limits->project)) {
                return false;
            }
            if ($local->hasProtected()) {
                ++$protected;
            }
        }

        return $occupied <= $limits->directories && $protected <= $limits->protectedDirectories
            && $root->fitsWithin($limits->root);
    }

    /**
     * @param array<mixed> $projects
     *
     * @return array<string, ProjectQueue>
     */
    private function queues(array $projects, Usage $root, Proposal $proposal): array
    {
        if (!array_is_list($projects)) {
            throw new InvalidArgumentException('Expected a list of snapshot projects.');
        }
        $queues = [];
        foreach ($projects as $project) {
            if (!$project instanceof ProjectUsage || isset($queues[':' . $project->key])) {
                throw new InvalidArgumentException('Expected snapshot projects with distinct keys.');
            }
            // A common nonnumeric prefix makes heap ties bytewise even for decimal keys.
            $queues[':' . $project->key] = new ProjectQueue($project, $root);
        }

        $publisher = $queues[':' . $proposal->project] ??= new ProjectQueue(new ProjectUsage($proposal->project), $root);
        $publisher->propose($proposal->record, $root);

        return $queues;
    }

    /** @param array<string, ProjectQueue> $queues */
    private function protectedLimit(array $queues, Usage $root, Limits $limits): ?Refusal
    {
        $protected = 0;
        foreach ($queues as $queue) {
            if ($queue->usage->exceedsProtected($limits->project)) {
                return Refusal::ProtectedProject;
            }
            if ($queue->usage->hasProtected()) {
                ++$protected;
            }
        }
        if ($root->exceedsProtected($limits->root)) {
            return Refusal::ProtectedRoot;
        }

        return $protected > $limits->protectedDirectories ? Refusal::ProtectedDirectories : null;
    }
}
