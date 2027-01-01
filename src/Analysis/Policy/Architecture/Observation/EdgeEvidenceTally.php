<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Explanation\ViewCycles;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology\GroupGraph;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Core\Symbol\SymbolPath;

/** @phpstan-import-type SymbolSets from LayerEvidence */
final class EdgeEvidenceTally
{
    private readonly ?GroupGraph $observed;
    private readonly ?GroupGraph $allowed;
    public readonly bool $checkAllowedCycles;

    /** @var list<LayerEdge> */
    private array $leaks = [];

    /** @var list<LayerEdge> */
    private array $publicSites = [];

    /** @var array<string, LayerDefinition> */
    private readonly array $restricted;

    /** @var list<LayerEdge> */
    private array $forbidden = [];

    /** @var list<LayerEdge> */
    private array $internal = [];

    /** @var array<string, int> */
    private array $assignedHits = [];

    /** @var array<string, LayerMatch|null> First assignment per symbol in this view and walk. */
    private array $assignments = [];

    /** @var array<string, string> */
    private array $excludedNames = [];

    /** @var SymbolSets */
    private array $sets = [
        'matched' => [], 'excluded' => [], 'unanswered' => [],
        'undecided' => [], 'contended' => [], 'ownsIfExcluded' => [],
    ];

    /** @var array{sourceEdges: int, targetEdges: int, classes: array<string, string>, undecidable: array<string, string>, doubted: array<string, string>} */
    private array $coverage = ['sourceEdges' => 0, 'targetEdges' => 0, 'classes' => [], 'undecidable' => [], 'doubted' => []];

    /** @param list<string> $producers */
    public function __construct(private readonly ViewDefinition $view, array $producers)
    {
        $observe = \in_array(ArchitectureChannels::PRODUCER_RULE_NAME, $producers, true);
        $allowed = \in_array(ArchitectureChannels::INTERNAL_ACCESS, $producers, true) || \in_array(ArchitectureChannels::GROUP_CYCLE, $producers, true);
        $this->checkAllowedCycles = $allowed && $view->needsAllowedCycleCheck();
        $this->observed = $observe && $view->acyclic() ? new GroupGraph() : null;
        $this->allowed = $this->checkAllowedCycles ? new GroupGraph() : null;
        $this->restricted = array_column(array_filter($view->layers(), static fn($layer): bool => $layer->exposes() !== null), null, 'name');
    }

    /** @return array{?LayerMatch, ?LayerMatch} */
    public function endpoints(Dependency $dependency): array
    {
        return [
            $this->observe($dependency->sourceLogical(), $this->coverage['sourceEdges']),
            $this->observe($dependency->targetLogical(), $this->coverage['targetEdges']),
        ];
    }

    private function observe(SymbolPath $path, int &$unmatched): ?LayerMatch
    {
        $canonical = $path->toCanonical();
        if (!\array_key_exists($canonical, $this->assignments)) {
            $this->assignments[$canonical] = $this->recordSymbol($path, $canonical);
        }

        // Coverage counts both ends of every physical edge, including self-edges.
        $match = $this->assignments[$canonical];
        LayerEvidenceTally::countEdgeEnd($match, $this->assignedHits, $unmatched);

        return $match;
    }

    private function recordSymbol(SymbolPath $path, string $canonical): ?LayerMatch
    {
        $registry = $this->view->registry();
        $display = $path->toString();
        $matches = $registry->resolveAll($path);
        LayerEvidenceTally::matches($this->sets['matched'], $matches, $canonical);
        $excluded = $registry->excludedLayers($path);
        if ($excluded !== []) {
            $this->excludedNames[$canonical] = $display;
            LayerEvidenceTally::layers($this->sets['excluded'], $excluded, $canonical);
        }
        LayerEvidenceTally::layers($this->sets['unanswered'], $registry->unansweredExcludeLayers($path), $canonical);
        $match = $matches[0] ?? null;
        $undecided = $registry->undecidedLayers($path);
        LayerEvidenceTally::layers($this->sets['undecided'], $undecided, $canonical);
        LayerEvidenceTally::layers($this->sets['contended'], $registry->contenders($path), $canonical);
        if ($match === null) {
            $this->coverage['classes'][$canonical] = $display;
            LayerEvidenceTally::unanswered($this->coverage['undecidable'], $undecided, $canonical, $display);

            return null;
        }

        LayerEvidenceTally::unanswered($this->coverage['doubted'], $undecided, $canonical, $display);
        LayerEvidenceTally::ownerIfExcluded(
            $this->sets['ownsIfExcluded'],
            $match,
            $registry->establishedMatches($path),
            $canonical,
        );

        return $match;
    }

    /** @return array<string, LayerMatch|null> First observations, including unresolved endpoints. */
    public function assignments(): array
    {
        return $this->assignments;
    }

    public function transitionDecided(Dependency $dependency, ?LayerMatch $from, ?LayerMatch $to): bool
    {
        if ($this->observed === null && $this->allowed === null) {
            return true;
        }
        $registry = $this->view->registry();

        $sourceKnown = $registry->undecidedLayers($dependency->sourceLogical()) === [];
        $targetKnown = $registry->undecidedLayers($dependency->targetLogical()) === [];

        // A definitely unassigned endpoint rules out every inter-group transition.
        return ($sourceKnown && $targetKnown) || ($from === null && $sourceKnown) || ($to === null && $targetKnown);
    }

    /** @param array<string, bool> $admitted */
    public function judge(LayerEdge $edge, array $admitted): void
    {
        $from = $edge->fromMatch->layerName;
        $to = $edge->toMatch->layerName;
        if ($edge->joinsCycles) {
            $this->observed?->add($from, $to, $edge->dependency);
        }
        if (!$this->view->policy()->isAllowed($from, $to, $edge->dependency->type)) {
            if ($admitted[ArchitectureChannels::PRODUCER_RULE_NAME] ?? false) {
                $this->forbidden[] = $edge;
            }

            return;
        }

        if ($edge->joinsCycles) {
            $this->allowed?->add($from, $to, $edge->dependency);
        }
        $this->recordAllowedSite($edge, $admitted);
    }

    public function recordLeak(LayerEdge $edge): void
    {
        if ($edge->leaksContract($this->restricted, $this->view->registry())) {
            $this->leaks[] = $edge;
        }
    }

    /** @param array<string, bool> $admitted */
    private function recordAllowedSite(LayerEdge $edge, array $admitted): void
    {
        $internal = $admitted[ArchitectureChannels::INTERNAL_ACCESS] ?? false;
        $cycle = $admitted[ArchitectureChannels::GROUP_CYCLE] ?? false;
        if (!$internal && !$cycle) {
            return;
        }
        if ($edge->isInternalTarget($this->restricted, $this->view->registry())) {
            if ($internal) {
                $this->internal[] = $edge;
            }
        } elseif ($cycle && $edge->joinsCycles) {
            $this->publicSites[] = $edge;
        }
    }

    public function evidence(): EdgeWalkEvidence
    {
        $cycles = $this->observed !== null || $this->allowed !== null ? new ViewCycles(
            $this->view->name(),
            $this->allowed?->components(),
            $this->observed?->components(),
        ) : null;
        $cyclic = [];
        foreach ($this->publicSites as $edge) {
            if ($cycles?->containsAllowed($edge->fromMatch->layerName, $edge->toMatch->layerName) === true) {
                $cyclic[] = $edge;
            }
        }
        return new EdgeWalkEvidence(
            edges: ['forbidden' => $this->forbidden, 'internal' => $this->internal, 'cyclic' => $cyclic, 'leak' => $this->leaks],
            coverageState: $this->coverage,
            assignedHits: $this->assignedHits,
            symbolSets: $this->sets,
            excludedNames: $this->excludedNames,
            cycles: $cycles,
        );
    }
}
