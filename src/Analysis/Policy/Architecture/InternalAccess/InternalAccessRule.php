<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\InternalAccess;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\LayerEdge\AbstractLayerEdgeRule;

final class InternalAccessRule extends AbstractLayerEdgeRule
{
    public const string NAME = ArchitectureChannels::INTERNAL_ACCESS;
    public const string DOCS_PAGE = 'rules/architecture/dependencies.md';
    public const int REMEDIATION_MINUTES = 15;

    public const string DESCRIPTION = 'Checks that allowed cross-layer dependencies use classes exposed by the target layer.';

    /**
     * @return class-string<InternalAccessOptions>
     */
    public static function getOptionsClass(): string
    {
        return InternalAccessOptions::class;
    }

    protected static function findingClass(): string
    {
        return InternalAccessFinding::class;
    }
}
