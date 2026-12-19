<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Core\Symbol\SymbolPath;

/** @phpstan-import-type SymbolSets from LayerEvidence */
final class EdgeEvidenceTally
{
    /** @var array<string, LayerDefinition> */
    private array $restricted = [];

    /** @var list<ForbiddenEdge> */
    private array $forbidden = [];

    /** @var list<ForbiddenEdge> */
    private array $internal = [];

    /** @var array<string, int> */
    private array $assignedHits = [];

    /** @var array<string, string> */
    private array $excludedNames = [];

    /** @var SymbolSets */
    private array $sets = [
        'matched' => [], 'excluded' => [], 'unanswered' => [],
        'undecided' => [], 'contended' => [], 'ownsIfExcluded' => [],
    ];

    /** @var array{sourceEdges: int, targetEdges: int, classes: array<string, string>, undecidable: array<string, string>, doubted: array<string, string>} */
    private array $coverage = ['sourceEdges' => 0, 'targetEdges' => 0, 'classes' => [], 'undecidable' => [], 'doubted' => []];

    public function __construct(private readonly ViewDefinition $view)
    {
        foreach ($view->layers() as $layer) {
            if ($layer->exposes() !== null) {
                $this->restricted[$layer->name()] = $layer;
            }
        }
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
        $registry = $this->view->registry();
        $canonical = $path->toCanonical();
        $display = $path->toString();
        $matches = $registry->resolveAll($path);
        $this->sets['matched'] = LayerEvidenceTally::matches($this->sets['matched'], $matches, $canonical);
        $excluded = $registry->excludedLayers($path);
        if ($excluded !== []) {
            $this->excludedNames[$canonical] = $display;
            $this->sets['excluded'] = LayerEvidenceTally::layers($this->sets['excluded'], $excluded, $canonical);
        }
        $this->sets['unanswered'] = LayerEvidenceTally::layers($this->sets['unanswered'], $registry->unansweredExcludeLayers($path), $canonical);
        $match = LayerEvidenceTally::edgeEnd($matches, $canonical, $display, $this->assignedHits, $this->coverage['classes'], $unmatched);
        $undecided = $registry->undecidedLayers($path);
        $this->sets['undecided'] = LayerEvidenceTally::layers($this->sets['undecided'], $undecided, $canonical);
        $this->sets['contended'] = LayerEvidenceTally::layers($this->sets['contended'], $registry->contenders($path), $canonical);
        if ($match === null) {
            $this->coverage['undecidable'] = LayerEvidenceTally::unanswered($this->coverage['undecidable'], $undecided, $canonical, $display);

            return null;
        }

        $this->coverage['doubted'] = LayerEvidenceTally::unanswered($this->coverage['doubted'], $undecided, $canonical, $display);
        $this->sets['ownsIfExcluded'] = LayerEvidenceTally::ownerIfExcluded(
            $this->sets['ownsIfExcluded'],
            $match,
            $registry->establishedMatches($path),
            $canonical,
        );

        return $match;
    }

    /** @param array<string, bool> $admitted */
    public function judge(Dependency $dependency, LayerMatch $from, LayerMatch $to, array $admitted): void
    {
        if (!$this->view->policy()->isAllowed($from->layerName, $to->layerName, $dependency->type)) {
            if ($admitted[ArchitectureChannels::PRODUCER_RULE_NAME]) {
                $this->forbidden[] = new ForbiddenEdge($dependency, $from, $to);
            }

            return;
        }

        $target = $this->restricted[$to->layerName] ?? null;
        if ($target === null || $from->layerName === $to->layerName || !$admitted[ArchitectureChannels::INTERNAL_ACCESS]) {
            return;
        }
        $context = $this->view->registry()->contextFactory()->build($dependency->targetLogical());
        if (!$target->exposesClass($context->fqn)) {
            $this->internal[] = new ForbiddenEdge($dependency, $from, $to);
        }
    }

    public function evidence(): EdgeWalkEvidence
    {
        return new EdgeWalkEvidence(
            forbiddenEdges: $this->forbidden,
            internalEdges: $this->internal,
            coverageState: $this->coverage,
            assignedHits: $this->assignedHits,
            symbolSets: $this->sets,
            excludedNames: $this->excludedNames,
        );
    }
}
