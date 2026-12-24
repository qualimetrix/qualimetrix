<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RuntimePolicy;

use Qualimetrix\Analysis\Finding\Contract\Finding;

/**
 * Names the findings that fail a run when severities alone do not tell them
 * apart: under a policy naming channels, a failing warning stands in the
 * report beside any number of warnings that do not fail.
 */
final class FailingFindingList
{
    private const int LISTED = 20;

    /**
     * @param list<Finding> $failing
     *
     * @return list<string> plain-text lines
     */
    public static function lines(array $failing): array
    {
        if ($failing === []) {
            return [];
        }

        $count = \count($failing);
        $lines = [\sprintf('%d finding%s this run under fail_on:', $count, $count === 1 ? ' fails' : 's fail')];
        foreach (\array_slice($failing, 0, self::LISTED) as $finding) {
            $lines[] = self::line($finding);
        }
        if ($count > self::LISTED) {
            $lines[] = \sprintf('  ... and %d more', $count - self::LISTED);
        }

        return $lines;
    }

    private static function line(Finding $finding): string
    {
        $place = $finding->location->toString();

        return \sprintf(
            '  %s  %s  %s%s',
            $finding->code,
            $place === '' ? $finding->symbolPath->toString() : $place,
            preg_replace('/\s+/', ' ', $finding->message) ?? $finding->message,
            $finding->uncomparedReason === null ? '' : \sprintf(' (accepted entry not compared: %s)', self::reason($finding->uncomparedReason)),
        );
    }

    private static function reason(string $code): string
    {
        return $code === 'outside-coverage' ? 'narrow run' : $code;
    }
}
