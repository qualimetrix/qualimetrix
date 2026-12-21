<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention\Admission;

use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Pressure\ProjectQueue;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Pressure\Selection;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Pressure\Usage;

final class Admission
{
    /** @param list<ProjectUsage> $projects */
    public function decide(array $projects, Proposal $proposal, Limits $limits): Decision
    {
        $root = new Usage();
        $queues = $this->queues($projects, $root);
        $publisher = $queues[':' . $proposal->project] ??= new ProjectQueue(new ProjectUsage($proposal->project), $root);
        $publisher->propose($proposal->record, $root);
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

    /**
     * @param array<mixed> $projects
     *
     * @return array<string, ProjectQueue>
     */
    private function queues(array $projects, Usage $root): array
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
