<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerEdge;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Analysis\Policy\Architecture\Observation\EdgeEvidenceWalk;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;

abstract class AbstractLayerEdgeRule extends AbstractRule
{
    public const ChannelShape SHAPE = ChannelShape::Occurrence;

    public function __construct(
        RuleOptionsInterface $options,
        private readonly LayerEvidenceCollector $evidence,
    ) {
        parent::__construct($options);
    }

    /** @return class-string<LayerEdgeFinding> */
    abstract protected static function findingClass(): string;

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [static::NAME => EdgeEvidenceWalk::channelDeclaration(static::NAME)];
    }

    /** @return list<Finding> */
    public function analyze(AnalysisContext $context): array
    {
        // An edge is one occurrence; its severity has no numeric threshold.
        $severity = $this->options->getSeverity(1);
        if ($severity === null) {
            return [];
        }

        $class = static::findingClass();
        $verdict = $class::verdict();
        $findings = [];
        $ownedTargets = null;
        foreach ($this->evidence->collect($context, static::NAME) as $evidence) {
            $advice = new LayerEdgeAdvice($evidence, $class, $verdict === 'forbidden');
            foreach ($evidence->edges[$verdict] as $edge) {
                if ($class::COUNT_OWNED_TARGETS) {
                    $ownedTargets ??= OwnedLayerTargets::fromDeclarations($context->metrics->allDeclarations());
                }
                $finding = new $class(
                    edge: $edge,
                    ownedTargets: $ownedTargets?->forLogical($edge->dependency->targetLogical()) ?? [],
                    ruleName: static::NAME,
                    severity: $severity,
                    recommendation: $advice->forEdge($edge),
                );
                array_push($findings, ...$finding->toFindings($evidence->architecture->name(), $evidence->message('')));
            }
        }

        return $findings;
    }
}
