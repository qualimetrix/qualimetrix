<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;

/**
 * Output of {@see LayerExpansionStage::expand()}.
 *
 * Carries observations per view:
 *
 * 1. {@see expandedLayers} — the fully resolved declaration-order list of
 *    {@see LayerDefinition} instances that {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry}
 *    should use. Static (non-template) entries pass through verbatim;
 *    each {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition}
 *    is replaced by one concrete {@see LayerDefinition} per binding tuple
 *    that owns a class, inserted at the template's position in lexicographic
 *    order of captured values.
 *
 * 2. {@see templates} — what the templates observed that no concrete layer
 *    carries.
 *
 * 3. {@see hasProvisionalTuples} — at least one instance lacks a certain
 *    witness, so movement comparison cannot rely on this view's precedence.
 * 4. {@see conditionalOwners} — only for root placement, the instance a class
 *    itself guarantees if it reaches that template.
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
     * @param array<string,true> $provisionalLayers Concrete names lacking a certain witness.
     * @param array<string,string> $conditionalOwners Class FQN => concrete instance name.
     */
    public function __construct(
        public array $expandedLayers,
        public TemplateEvidence $templates = new TemplateEvidence(),
        public array $provisionalLayers = [],
        public array $conditionalOwners = [],
    ) {
        $this->hasProvisionalTuples = $provisionalLayers !== [];
    }

    /**
     * Convenience factory for the empty-expansion case (e.g. no templates in
     * configuration, or the rule short-circuits).
     */
    public static function empty(): self
    {
        return new self([]);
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
        return $this->templates->emptyTemplates;
    }
}
