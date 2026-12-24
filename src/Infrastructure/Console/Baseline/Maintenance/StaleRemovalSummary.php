<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Maintenance;

use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdateDisposition;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdateResult;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What `--remove-stale` took from each channel, out of what the channel had.
 * Repairs take a few entries; a loosened threshold empties a channel, which no
 * single removed line shows.
 */
final class StaleRemovalSummary
{
    public static function write(BaselineUpdateResult $result, OutputInterface $output): void
    {
        $recorded = $removed = [];
        foreach ($result->outcomes as $outcome) {
            $recorded[] = $outcome->identity->channel->code;
            if ($outcome->disposition === BaselineUpdateDisposition::Removed) {
                $removed[] = $outcome->identity->channel->code;
            }
        }
        $recorded = array_count_values($recorded);
        $removed = array_count_values($removed);
        ksort($removed);
        foreach ($removed as $channel => $count) {
            $output->writeln(\sprintf('%s: removed %d of %d', $channel, $count, $recorded[$channel]));
        }

        $kept = self::keptInert(\count($result->baseline->inertEntries));
        if ($kept !== null) {
            $output->writeln('<comment>' . $kept . ' in the file; review with baseline:cleanup.</comment>');
        }
    }

    private static function keptInert(int $count): ?string
    {
        return match ($count) {
            0 => null,
            1 => '1 entry cannot be applied and stays',
            default => $count . ' entries cannot be applied and stay',
        };
    }
}
