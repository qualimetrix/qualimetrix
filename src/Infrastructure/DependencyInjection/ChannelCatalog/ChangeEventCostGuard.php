<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\ChannelCatalog;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;

/** Validators can precede their rule and inherit its cost. Check the complete channel set. */
final class ChangeEventCostGuard
{
    /**
     * @param array<string, bool> $thresholdSupport
     * @param array<string, list<string>> $channels
     * @param array<string, ChannelDeclaration> $declarations
     * @param array<string, int> $minutes
     */
    public static function check(array $thresholdSupport, array $channels, array $declarations, array $minutes): void
    {
        foreach ($thresholdSupport as $producer => $overrides) {
            $keys = $channels[$producer] ?? [];
            if ($minutes[$producer] === 0) {
                if ($keys !== [$producer] || !$declarations[$producer]->isChangeEvent() || $overrides) {
                    throw new LogicException(\sprintf('Zero-cost producer "%s" must declare only its primary change event without threshold overrides.', $producer));
                }

                continue;
            }
            foreach ($keys as $key) {
                if ($declarations[$key]->isChangeEvent()) {
                    throw new LogicException(\sprintf('Change event "%s" requires zero remediation minutes.', $key));
                }
            }
        }
    }
}
