<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRoster;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionFacts;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Analysis\Run\Preparation\CollectionEvidence;
use Qualimetrix\Analysis\Run\Preparation\PreparedSelection;

/**
 * @phpstan-import-type Selection from SourceRoster
 */
final class SelectionProjection
{
    /** @var array<string, string> */
    public private(set) array $terminals = [];

    public function __construct(private readonly ObservationBudget $budget) {}

    /** @return Selection|null */
    public function capture(PreparedSelection $selection, CollectionEvidence $collection, ProjectScopeJudgement $scope): ?array
    {
        $facts = $selection->facts;
        $walk = $facts->scopeFacts;
        if (!$this->admitted($selection, $scope)) {
            return null;
        }
        $routes = $this->routes($facts);
        if ($routes === null) {
            return null;
        }
        $decisions = new CandidateDecisions($this->budget, $selection, $collection);
        $candidates = $decisions->capture();
        if ($candidates === null || !$this->exclusions($facts, $decisions->generated)) {
            return null;
        }
        $entries = $this->entries($facts, $decisions->headers);
        if ($entries === null) {
            return null;
        }

        return [
            'policy' => $selection->policy->name,
            'problem' => $selection->problem,
            'candidates' => $candidates,
            'winnerLinks' => $selection->winnerLinks,
            ...$routes,
            'skippedEntries' => $entries,
            'namedExcluded' => $facts->namedExcluded,
            'selectorVerdicts' => $facts->selectorVerdicts,
            'missingByPaths' => $walk->missingByPaths,
            'unlistableOutside' => $walk->unlistableOutside,
            'hiddenOutsideDirectories' => $walk->hiddenOutsideDirectories,
            'namedFilesOnly' => $walk->namedFilesOnly,
            'generatedExcluded' => $walk->generatedExcluded,
            'unlistableOutsideRoot' => $walk->beyondRoot->unlistable?->value(),
            'missingBeyondRoot' => $walk->beyondRoot->missingFiles,
            'removedCode' => $walk->removedCode,
        ];
    }

    /**
     * @return array{roots:list<array{string,string}>, addresses:?array<string,string>, links:?array<string,bool>, skips:list<array{string,string,bool,string|false}>}|null
     */
    private function routes(SelectionFacts $facts): ?array
    {
        $roots = $this->roots($facts);
        $skips = $this->skips($facts);
        if ($roots === null || $skips === null) {
            return null;
        }

        return [
            'roots' => $roots,
            'addresses' => $facts->addresses?->addresses,
            'links' => $facts->addresses?->links,
            'skips' => $skips,
        ];
    }

    private function admitted(PreparedSelection $selection, ProjectScopeJudgement $scope): bool
    {
        $facts = $selection->facts;

        return $facts->roots !== []
            && !\in_array($selection->problem, ['missing-pass', 'inconsistent-collection', 'missing-winner'], true)
            && $this->budget->row($selection->problem, $selection->winnerLinks)
            && (new ScopeAdmission($this->budget))->fits($facts, $scope);
    }

    /** @return list<array{string, string}>|null */
    private function roots(SelectionFacts $facts): ?array
    {
        $roots = [];
        foreach ($facts->roots as [$input, $kind]) {
            if (!$this->budget->row($input)) {
                return null;
            }
            $roots[] = [$input, $kind->name];
        }

        return $roots;
    }

    /** @return list<array{string, string, bool, string|false}>|null */
    private function skips(SelectionFacts $facts): ?array
    {
        $skips = [];
        foreach ($facts->walkSkips as $skip) {
            if (!$this->budget->row($skip['name'], $skip['target'] === false ? null : $skip['target'])) {
                return null;
            }
            $skips[] = [$skip['name'], $skip['kind']->name, $skip['link'], $skip['target']];
        }

        return $skips;
    }

    /**
     * @param list<array{string, string}> $headers
     *
     * @return list<array{string, string}>|null
     */
    private function entries(SelectionFacts $facts, array $headers): ?array
    {
        $offset = \count($facts->walkSkips);
        if ($offset + \count($headers) !== \count($facts->skippedEntries)) {
            return null;
        }
        $entries = [];
        foreach ($facts->skippedEntries as $index => $entry) {
            $input = $entry->path->value();
            $name = $facts->walkSkips[$index]['name'] ?? $headers[$index - $offset][1];
            if (!$this->budget->row($input) || isset($this->terminals[$name])) {
                return null;
            }
            if ($index >= $offset && (!$entry->reason->isUnreadableFile() || $input !== $headers[$index - $offset][0])) {
                return null;
            }
            $this->terminals[$name] = $entry->reason->value;
            $entries[] = [$input, $entry->reason->value];
        }

        return $entries;
    }

    /** @param array<string, string> $generated */
    private function exclusions(SelectionFacts $facts, array $generated): bool
    {
        $this->terminals = $generated;
        foreach ($facts->namedExcluded as $path) {
            if (!$this->budget->row($path->value()) || isset($this->terminals[$path->value()])) {
                return false;
            }
            $this->terminals[$path->value()] = 'excluded';
        }

        return true;
    }
}
