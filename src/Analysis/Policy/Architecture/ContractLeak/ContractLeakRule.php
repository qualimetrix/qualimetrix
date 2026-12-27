<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\ContractLeak;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\LayerEdge\AbstractLayerEdgeRule;

final class ContractLeakRule extends AbstractLayerEdgeRule
{
    public const string NAME = ArchitectureChannels::CONTRACT_LEAK;
    public const string DOCS_PAGE = 'rules/architecture/dependencies.md';
    public const int REMEDIATION_MINUTES = 15;

    public const string DESCRIPTION = 'Checks whether exposed classes depend on internal types of their own layer.';

    /**
     * @return class-string<ContractLeakOptions>
     */
    public static function getOptionsClass(): string
    {
        return ContractLeakOptions::class;
    }

    protected static function findingClass(): string
    {
        return ContractLeakFinding::class;
    }
}
