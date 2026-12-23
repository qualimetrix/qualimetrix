<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterRecords;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedSelection;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionChecks;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterScope;
use RuntimeException;
use UnexpectedValueException;

/** @phpstan-import-type Projection from RosterRecords */
final readonly class CurrentSelection
{
    public function __construct(
        private RunConfiguration $run,
        private bool $verify,
        private int $maxEntries,
        private int $maxBytes,
    ) {}

    /**
     * @param Projection $roster
     *
     * @return array{?string,?string}
     */
    public function compare(ProjectFilesInterface $files, array $roster): array
    {
        $scope = new SelectionScope($this->run, ['maxEntries' => $this->maxEntries, 'maxBytes' => $this->maxBytes]);
        $current = $this->discover($scope, $files);
        if ($current === null) {
            return ['discovery', null];
        }
        if ($this->run->generatedFilePolicy->name !== $roster['selection']['policy']) {
            return ['scope', null];
        }
        $sources = new CurrentSources($this->verify);
        [$reason, $example] = $sources->compare($current->evidence, $roster);
        if ($reason !== null) {
            return [$reason, $example];
        }
        if (!CurrentCoverage::matches($current, $roster)) {
            return ['coverage', null];
        }

        return [$this->finish($scope, $current, $roster), null];
    }

    private function discover(SelectionScope $scope, ProjectFilesInterface $files): ?ObservedSelection
    {
        if (!$files instanceof ObservedProjectFilesInterface || $this->run->sourceVersions !== []) {
            return null;
        }
        try {
            $current = $scope->discover($files);
        } catch (RuntimeException|LogicException) {
            return null;
        }

        return $current instanceof ObservedSelection && $current->evidence->problem === null ? $current : null;
    }

    /** @param Projection $roster */
    private function finish(SelectionScope $scope, ObservedSelection $current, array $roster): ?string
    {
        $measured = $this->run->projectScope->withDiscoveredFiles($current->files);
        $selection = $current->evidence;
        try {
            if (!RosterScope::matches($selection->facts, $measured->judgement(), $roster, $this->maxEntries, $this->maxBytes)) {
                return 'scope';
            }
        } catch (UnexpectedValueException) {
            return 'limits';
        }
        $names = array_column($selection->facts->walkSkips, 'name');
        $problem = (new SelectionChecks())->recheck($selection, $this->run->projectRoot, $this->run->paths, $names);

        return $problem === null && $scope->confirmed() ? null : 'unstable';
    }
}
