<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Population;

use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** Rules and configuration validators declare eligibility on the same coordinates. */
trait DeclaresPopulationGates
{
    protected static function projectContextGate(string $id, FindingChannel|string $channel, string $unit, string $fact, string $reason): PopulationGate
    {
        return self::populationGate($id, $channel, SymbolLevel::Project, $unit, new ContextGuard($fact), $reason);
    }

    protected static function populationGate(string $id, FindingChannel|string $channel, SymbolLevel $level, string $unit, GatePredicate $predicate, string $reason, ?string $failureUnit = null): PopulationGate
    {
        return new PopulationGate($id, \is_string($channel) ? new FindingChannel($channel) : $channel, $level, $unit, $predicate, $reason, $failureUnit);
    }
}
