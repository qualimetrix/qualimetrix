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
     * @param list<Finding> $findings
     *
     * @return list<string> plain-text lines
     */
    public static function configurationErrors(array $findings): array
    {
        return self::lines($findings, '%d configuration error%s this run, whatever fail_on says:');
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<string> plain-text lines
     */
    public static function underPolicy(array $findings): array
    {
        return self::lines($findings, '%d finding%s this run under fail_on:');
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<string>
     */
    private static function lines(array $findings, string $heading): array
    {
        if ($findings === []) {
            return [];
        }

        $count = \count($findings);
        $lines = [\sprintf($heading, $count, $count === 1 ? ' fails' : 's fail')];
        foreach (\array_slice($findings, 0, self::LISTED) as $finding) {
            $lines[] = self::printable(self::line($finding));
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
            $finding->message,
            $finding->uncomparedReason === null ? '' : \sprintf(' (accepted entry not compared: %s)', self::reason($finding->uncomparedReason)),
        );
    }

    /**
     * One finding stays one line: a path or a name may hold any byte, and a
     * line break or an escape sequence in it would let analysed code write
     * its own line, such as a workflow command, to a CI log. A line that is not
     * UTF-8 has no characters to judge, so everything but printable ASCII goes.
     */
    private static function printable(string $line): string
    {
        $encode = static fn(array $match): string => rawurlencode($match[0]);

        return preg_replace_callback('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\x{FFFE}\x{FFFF}]/u', $encode, $line)
            ?? preg_replace_callback('/[^\x20-\x7E]/', $encode, $line)
            ?? rawurlencode($line);
    }

    private static function reason(string $code): string
    {
        return $code === 'outside-coverage' ? 'narrow run' : $code;
    }
}
