<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;

final class EntryPointRequirement
{
    public static function assertSatisfied(FindingConfiguration $configuration): void
    {
        if ($configuration->enablement?->runs(ArchitectureChannels::UNREACHED_DECLARATION) !== true) {
            return;
        }
        $criteria = $configuration->document->get('architecture', 'entry_points');
        if ($criteria === null || $criteria->plain() === []) {
            throw ConfigurationRefusal::atResolvedKey(
                RefusedPosition::open(['architecture', 'entry_points'], 'entry_points'),
                'Rule "architecture.unreached-declaration" requires non-empty architecture.entry_points.',
                'architecture.entry_points',
            );
        }
    }
}
