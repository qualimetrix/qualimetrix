<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ShadowExemption;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerShadowing;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Core\Symbol\SymbolPath;

/** @phpstan-import-type SymbolSets from LayerEvidence */
final class ClassEvidenceTally
{
    private readonly bool $materializeUncovered;

    /** @var array<string, int> */
    private array $assignedHits = [];

    /** @var array<string, array<string, list<ShadowedClass>>> */
    private array $shadowEvidence = [];

    /** @var array<string, array<string, array<string, ShadowedClass>>> */
    private array $precedenceEvidence = [];

    /** @var array<string, array{display: string, layer: ?string, uncertain: bool}> */
    private array $assignments = [];

    /** @var array<string, string> */
    private array $uncoveredClasses = [];

    /** @var array<string, string> */
    private array $undecidableClasses = [];

    /** @var array<string, string> */
    private array $doubtedClasses = [];

    /** @var array<string, string> */
    private array $excludedNames = [];

    /** @var SymbolSets */
    private array $sets = [
        'matched' => [], 'excluded' => [], 'unanswered' => [],
        'undecided' => [], 'contended' => [], 'ownsIfExcluded' => [],
    ];

    public function __construct(private readonly ViewDefinition $view, RuleOptionsInterface $unassignedClass)
    {
        $this->materializeUncovered = $view->coverage() !== CoverageMode::Ignore || $unassignedClass->isEnabled();
        foreach ($view->registry()->layerNames() as $layer) {
            $this->assignedHits[$layer] = 0;
            $this->sets['matched'][$layer] = [];
            $this->sets['excluded'][$layer] = [];
            $this->sets['unanswered'][$layer] = [];
        }
    }

    public function observe(SymbolPath $path): void
    {
        $registry = $this->view->registry();
        $canonical = $path->toCanonical();
        $display = $path->toString();
        $matches = $registry->resolveAll($path);
        $excludedLayers = $registry->excludedLayers($path);
        $this->sets['excluded'] = LayerEvidenceTally::layers($this->sets['excluded'], $excludedLayers, $canonical);
        if ($excludedLayers !== []) {
            $this->excludedNames[$canonical] = $display;
        }
        $this->sets['unanswered'] = LayerEvidenceTally::layers(
            $this->sets['unanswered'],
            $registry->unansweredExcludeLayers($path),
            $canonical,
        );
        $undecidedLayers = $registry->undecidedLayers($path);
        $this->assignments[$canonical] = [
            'display' => $display,
            'layer' => $matches[0]->layerName ?? null,
            'uncertain' => $undecidedLayers !== [],
        ];
        $this->sets['undecided'] = LayerEvidenceTally::layers($this->sets['undecided'], $undecidedLayers, $canonical);
        $this->sets['contended'] = LayerEvidenceTally::layers($this->sets['contended'], $registry->contenders($path), $canonical);

        if ($matches === []) {
            if ($this->materializeUncovered) {
                $this->uncoveredClasses[$canonical] = $display;
            }
            $this->undecidableClasses = LayerEvidenceTally::unanswered(
                $this->undecidableClasses,
                $undecidedLayers,
                $canonical,
                $display,
            );

            return;
        }

        $assigned = $matches[0];
        $this->doubtedClasses = LayerEvidenceTally::unanswered(
            $this->doubtedClasses,
            $undecidedLayers,
            $canonical,
            $display,
        );
        $this->assignedHits[$assigned->layerName] = ($this->assignedHits[$assigned->layerName] ?? 0) + 1;
        $this->sets['matched'] = LayerEvidenceTally::matches($this->sets['matched'], $matches, $canonical);

        $established = $registry->establishedMatches($path);
        $this->sets['ownsIfExcluded'] = LayerEvidenceTally::ownerIfExcluded(
            $this->sets['ownsIfExcluded'],
            $assigned,
            $established,
            $canonical,
        );
        $this->recordShadows($established, $display, $canonical);
    }

    public function evidence(): ClassWalkEvidence
    {
        return new ClassWalkEvidence(
            assignedHits: $this->assignedHits,
            symbolSets: $this->sets,
            shadowEvidence: $this->shadowEvidence,
            uncoveredClasses: $this->uncoveredClasses,
            analysedDeclarations: \count($this->assignments),
            undecidableClasses: $this->undecidableClasses,
            doubtedClasses: $this->doubtedClasses,
            excludedNames: $this->excludedNames,
            precedenceEvidence: $this->precedenceEvidence,
            assignments: $this->assignments,
        );
    }

    /** @param list<LayerMatch> $established */
    private function recordShadows(array $established, string $display, string $canonical): void
    {
        foreach (LayerShadowing::verdicts($established) as $verdict) {
            $entry = new ShadowedClass(
                $display,
                $verdict->earlier->primaryCriterion(),
                $verdict->later->primaryCriterion(),
            );
            if ($verdict->exemption === null) {
                $this->shadowEvidence[$verdict->earlier->layerName][$verdict->later->layerName][] = $entry;
            } elseif ($verdict->exemption === ShadowExemption::NonPatternPrecedence) {
                $this->precedenceEvidence[$verdict->later->layerName][$verdict->earlier->layerName][$canonical] = $entry;
            }
        }
    }
}
