<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerViolation;

use Qualimetrix\Analysis\Finding\Contract\Rule\Attribute\CliAlias;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\LayerEdge\AbstractLayerEdgeRule;

/** Reports forbidden dependency edges against the prepared layer policy. */
#[CliAlias('layer-violation', 'enabled')]
#[CliAlias('layer-violation-severity', 'severity')]
final class LayerViolationRule extends AbstractLayerEdgeRule
{
    public const string NAME = ArchitectureChannels::PRODUCER_RULE_NAME;
    public const string DOCS_PAGE = 'rules/architecture/dependencies.md';
    public const int REMEDIATION_MINUTES = 15;

    public const string DESCRIPTION = 'Checks dependencies between declared layers against the allow list. For class cycles, see architecture.circular-dependency.';

    /**
     * @return class-string<LayerViolationOptions>
     */
    public static function getOptionsClass(): string
    {
        return LayerViolationOptions::class;
    }

    protected static function findingClass(): string
    {
        return LayerViolationFinding::class;
    }
}
