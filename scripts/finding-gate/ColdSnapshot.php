<?php

declare(strict_types=1);

namespace QmxFindingGate;

/** Check the live identity while the invocation still owns its isolated cache. */
final class ColdSnapshot
{
    public const string DOT_ID = '~\A(// )\d{4}-\d\d-\d\dT\d\d-\d\dZ-[a-f0-9]{12}-[a-f0-9]{32}(  (?:0|[1-9]\d*)s ago  refreshed: "missing"\n)~';

    public static function published(string $cache, string $id): bool
    {
        $files = glob($cache . '/snapshots/*/*.qmx');

        return preg_match('/\A\d{4}-\d\d-\d\dT\d\d-\d\dZ-[a-f0-9]{12}-[a-f0-9]{32}\z/', $id) === 1
            && \is_array($files) && \count($files) === 1 && is_file($files[0])
            && str_ends_with($files[0], '-Automatic-' . $id . '.qmx');
    }

    public static function verifyDot(string $stdout, string $cache, int $elapsed): void
    {
        if (preg_match('~\A// (\S+)  (0|[1-9]\d*)s ago  refreshed: "missing"\ndigraph ~', $stdout, $header) !== 1
            || !self::published($cache, $header[1]) || (int) $header[2] > $elapsed) {
            throw new GateError('Expected a cold snapshot DOT graph with its published ID, age and refresh reason.');
        }
    }
}
