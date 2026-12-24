<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;

/**
 * Output of {@see LayerExpansionStage::expand()}.
 *
 * Carries four observations per view:
 *
 * 1. {@see expandedLayers} — the fully resolved declaration-order list of
 *    {@see LayerDefinition} instances that {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry}
 *    should use. Static (non-template) entries pass through verbatim;
 *    each {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition}
 *    is replaced by one concrete {@see LayerDefinition} per observed binding
 *    tuple, inserted at the template's position in lexicographic order of
 *    captured values.
 *
 * 2. {@see emptyTemplateNames} — name templates that matched zero classes
 *    during expansion. {@see \Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule}
 *    drains this list into one {@code architecture.empty-template} warning
 *    diagnostic per template name at the end of the run.
 *
 * 3. {@see hasProvisionalTuples} — at least one instance lacks a certain
 *    witness, so movement comparison cannot rely on this view's precedence.
 *
 * 4. {@see appliedExcludes} — templates whose `exclude:` removed a class before
 *    its binding could produce a layer. No concrete layer remains to count it.
 *
 * Consumed by
 * {@see \Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy::prepare()}
 * which folds the result into the prepared configuration; the rule layer
 * reads the post-expansion state through
 * {@see \Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy::getPreparedConfiguration()}.
 *
 * @qmx-threshold health.cohesion 40.0 -- Independent immutable observations or stateless declaration operations intentionally have no shared instance-field graph; this finite class boundary keeps a further cohesion loss visible.
 */
final readonly class LayerExpansionResult
{
    public bool $hasProvisionalTuples;

    /**
     * @param list<LayerDefinition> $expandedLayers
     * @param list<string> $emptyTemplateNames
     * @param array<string,true> $provisionalLayers Concrete names lacking a certain witness.
     * @param array<string,true> $appliedExcludes Name templates whose `exclude:` removed a class during observation.
     */
    public function __construct(
        public array $expandedLayers,
        public array $emptyTemplateNames,
        public array $provisionalLayers = [],
        public array $appliedExcludes = [],
    ) {
        $this->hasProvisionalTuples = $provisionalLayers !== [];
    }

    /**
     * Convenience factory for the empty-expansion case (e.g. no templates in
     * configuration, or the rule short-circuits).
     */
    public static function empty(): self
    {
        return new self([], []);
    }

    /**
     * @return list<LayerDefinition>
     */
    public function expandedLayers(): array
    {
        return $this->expandedLayers;
    }

    /**
     * @return list<string>
     */
    public function emptyTemplateNames(): array
    {
        return $this->emptyTemplateNames;
    }
}
