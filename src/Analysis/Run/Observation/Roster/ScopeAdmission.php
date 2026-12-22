<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorVerdict;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionFacts;

/** Charge shared immutable scope facts before retaining them alongside the roster. */
final readonly class ScopeAdmission
{
    public function __construct(private RosterBudget $budget) {}

    public function fits(SelectionFacts $facts, ProjectScopeJudgement $scope): bool
    {
        foreach ($scope->installedConfigurationSources() as $source) {
            if (!$this->budget->row($source)) {
                return false;
            }
        }

        return $this->routes($facts) && $this->outside($facts)
            && $this->selectors($facts->selectorVerdicts) && $this->selectors($scope->excludeSelectors());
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

        return $this->budget->row($walk->unlistableOutsideRoot?->value());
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
                for ($current = $origin; $current !== null; $current = $current->importer()) {
                    if (!$this->budget->row($current->locator(), $current->authoredExpression())) {
                        return false;
                    }
                }
            }
        }

        return true;
    }
}
