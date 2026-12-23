<?php

declare(strict_types=1);

namespace QmxFindingGate;

/** Check the live identity while the invocation still owns its isolated cache. */
final class ColdSnapshot
{
    public static function published(string $cache, string $id, int $started, int $finished, int $age = 0): bool
    {
        $files = glob(addcslashes($cache, '\\*?[]') . '/snapshots/*/*.qmx');
        if (!\is_array($files) || \count($files) !== 1 || !is_file($files[0]) || is_link($files[0])
            || !str_ends_with($files[0], '-Automatic-' . $id . '.qmx')
            || preg_match('/\A\d{4}-\d\d-\d\dT\d\d-\d\dZ-[a-f0-9]{12}-[a-f0-9]{32}\z/', $id) !== 1) {
            return false;
        }

        // Only the terminal record carries the publication time. Never load the graph here.
        $file = $files[0];
        $size = filesize($file);
        if ($size === false) {
            return false;
        }
        $tail = file_get_contents($file, offset: max(0, $size - 1024), length: 1024);
        if ($tail === false || !str_ends_with($tail, "\n")) {
            return false;
        }
        $lines = explode("\n", $tail);
        $record = json_decode($lines[\count($lines) - 2]);
        if (!\is_array($record)) {
            return false;
        }
        $created = $record[5] ?? null;

        return ($record[0] ?? null) === 'end' && ($record[4] ?? null) === $id
            && ($record[6] ?? null) === 'Automatic' && \is_int($created)
            && $created >= $started && $age >= 0 && $age <= $finished - $created
            && str_starts_with($id, gmdate('Y-m-d\TH-i\Z-', $created));
    }

    public static function dotBody(string $stdout, string $cache, int $started, int $finished): string
    {
        if (preg_match('~\A// (\S+)  (0|[1-9]\d*)s ago  refreshed: "missing"\n(?=digraph )~', $stdout, $header) !== 1
            || !self::published($cache, $header[1], $started, $finished, (int) $header[2])) {
            throw new GateError('Expected a cold snapshot DOT graph with its published ID, age and refresh reason.');
        }

        return substr($stdout, \strlen($header[0]));
    }

    public static function incomplete(string $stderr, string $cache, int $started, int $finished): string
    {
        if (preg_match('~\AAnalysis incomplete: 1 of 2 discovered entries failed; policy results are not authoritative\. Snapshot (\S+) is incomplete\. Inspect it with snapshot:show\.\nsrc/linked: directory-symlink\n~', $stderr, $match, \PREG_OFFSET_CAPTURE) !== 1
            || !self::published($cache, $match[1][0], $started, $finished)) {
            throw new GateError('Expected an incomplete snapshot diagnostic identifying the published file and directory symlink.');
        }

        return substr_replace($stderr, Normalization::REDACTED, $match[1][1], \strlen($match[1][0]));
    }
}
