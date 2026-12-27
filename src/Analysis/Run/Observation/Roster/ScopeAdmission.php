<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorVerdict;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionFacts;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;

/** Charge shared immutable scope facts before retaining them alongside the roster. */
final readonly class ScopeAdmission
{
    public function __construct(private ObservationBudget $budget) {}

    public function fits(SelectionFacts $facts, ProjectScopeJudgement $scope): bool
    {
        foreach ($scope->installedConfigurationSources() as $source) {
            if (!$this->budget->row($source)) {
                return false;
            }
        }

        return $this->judgement($facts, $scope) && $this->routes($facts) && $this->outside($facts)
            && $this->selectors($facts->selectorVerdicts) && $this->selectors($scope->excludeSelectors());
    }

    private function namespaceHeads(ProjectScopeJudgement $scope): bool
    {
        foreach (array_keys($scope->namespaceHeads['available'] ?? []) as $head) {
            if (!$this->budget->reserve(1, 1, $head)) {
                return false;
            }
        }
        return true;
    }

    private function judgement(SelectionFacts $facts, ProjectScopeJudgement $scope): bool
    {
        foreach ([$scope->withheldBy(), $scope->selectorDoors()] as $doors) {
            foreach ($doors as $door) {
                if (!$this->budget->row($door->value)) {
                    return false;
                }
            }
        }
        $removed = $scope->removedCode();
        $walk = $facts->scopeFacts->removedCode;

        return $this->namespaceHeads($scope) && $this->names($removed->recordedNames())
            && ($walk === null || $walk === $removed || $this->names($walk->recordedNames()));
    }

    /** @param iterable<string> $names */
    private function names(iterable $names): bool
    {
        foreach ($names as $name) {
            if (!$this->budget->row($name)) {
                return false;
            }
        }

        return true;
    }

    private function routes(SelectionFacts $facts): bool
    {
        foreach ($facts->addresses->addresses ?? [] as $input => $address) {
            if (!$this->budget->row($input, $address)) {
                return false;
            }
        }
        foreach ($facts->addresses->links ?? [] as $input => $_) {
            if (!$this->budget->row($input)) {
                return false;
            }
        }

        return true;
    }

    private function outside(SelectionFacts $facts): bool
    {
        $walk = $facts->scopeFacts;
        foreach ([$walk->missingByPaths, $walk->unlistableOutside, $walk->hiddenOutsideDirectories] as $paths) {
            foreach ($paths as $path) {
                if (!$this->budget->row($path->value())) {
                    return false;
                }
            }
        }

        return $this->budget->row($walk->beyondRoot->unlistable?->value());
    }

    /** @param list<ExcludeSelectorVerdict> $selectors */
    private function selectors(array $selectors): bool
    {
        foreach ($selectors as $selector) {
            if (!$this->budget->row($selector->display, $selector->phpEvidence, $selector->coveredBy, $selector->blockedAt)) {
                return false;
            }
            foreach ($selector->removedEntries as $entry) {
                if (!$this->budget->row($entry)) {
                    return false;
                }
            }
            if (!$this->origins($selector)) {
                return false;
            }
        }

        return true;
    }

    private function origins(ExcludeSelectorVerdict $selector): bool
    {
        foreach ([$selector->sources, $selector->coveredBySources] as $origins) {
            foreach ($origins as $origin) {
                if (!$this->chain($origin)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function chain(ConfigurationOrigin $origin): bool
    {
        for ($current = $origin; $current !== null; $current = $current->importer()) {
            if (!$this->budget->row($current->locator(), $current->authoredExpression())) {
                return false;
            }
        }

        return true;
    }
}
