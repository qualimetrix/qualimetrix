<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation;

use Qualimetrix\Analysis\Run\Configuration\ProjectScopeCoverage;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionChecks;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionEvidence;
use Qualimetrix\Analysis\Run\Preparation\CollectionEvidence;
use Qualimetrix\Analysis\Run\Preparation\DiscoveryResult;
use Qualimetrix\Analysis\Run\Preparation\PreparedSelection;

/** One preparation invocation. Never retain the files or the movement replay ledger. */
final class SelectionReconciliation
{
    private ?SelectionEvidence $selection = null;
    private bool $initialAgreement = false;

    public function __construct(private readonly RunConfiguration $run) {}

    public function discover(ProjectFilesInterface $files): DiscoveredProjectFiles
    {
        if (!$files instanceof ObservedProjectFilesInterface) {
            return $files->discover($this->run);
        }
        $this->initialAgreement = ProjectScopeCoverage::matches($this->run);
        $pair = $files->discoverObserved($this->run);
        $this->selection = $pair->evidence;

        return $pair->files;
    }

    public function finish(DiscoveryResult $result, ?CollectionEvidence $collection): PreparedSelection|CollectionEvidence|null
    {
        $selection = $this->selection;
        $this->selection = null;
        if ($selection === null) {
            return $collection;
        }
        $problem = $selection->problem;
        if (!$this->initialAgreement || !ProjectScopeCoverage::matches($this->run)) {
            $problem ??= 'changed-configuration';
        }
        $names = [];
        foreach ($result->skippedFailures as $failure) {
            $names[] = $failure->path->value();
        }
        $problem ??= (new SelectionChecks())->recheck($selection, $this->run->projectRoot, $this->run->paths, $names);

        return PreparedSelection::reconcile($this->run->generatedFilePolicy, $selection, $result, $collection, $problem);
    }
}
