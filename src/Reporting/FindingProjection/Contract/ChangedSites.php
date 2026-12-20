<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\FindingProjection\Contract;

use Qualimetrix\Analysis\Finding\Contract\Finding;

/** Added lines in files whose exact right-side bytes were analysed. */
final readonly class ChangedSites
{
    /**
     * @param array<string, list<array{int, int}>> $intervals Sorted, disjoint, inclusive ranges per published path.
     * @param array<string, true> $configurationChannels
     */
    public function __construct(private array $intervals = [], private array $configurationChannels = []) {}

    public function contains(Finding $finding): bool
    {
        $site = $finding->location;
        if (!$site->precise || $site->file === null || $site->line === null || isset($this->configurationChannels[$finding->code])) {
            return false;
        }

        $ranges = $this->intervals[$site->file->value()] ?? [];
        $low = 0;
        $high = \count($ranges) - 1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            [$start, $end] = $ranges[$middle];
            if ($site->line < $start) {
                $high = $middle - 1;
            } elseif ($site->line > $end) {
                $low = $middle + 1;
            } else {
                return true;
            }
        }

        return false;
    }
}
