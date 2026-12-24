<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\GroupCycle;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\LayerEdge\AbstractLayerEdgeRule;

final class GroupCycleRule extends AbstractLayerEdgeRule
{
    public const string NAME = ArchitectureChannels::GROUP_CYCLE;
    public const string DOCS_PAGE = 'rules/architecture/cycles.md';
    public const int REMEDIATION_MINUTES = 15;
    public const string DESCRIPTION = 'Reports allowed dependencies that form cycles between layers in an acyclic view.';

    /** @return class-string<GroupCycleOptions> */
    public static function getOptionsClass(): string
    {
        return GroupCycleOptions::class;
    }

    protected static function findingClass(): string
    {
        return GroupCycleFinding::class;
    }
}
