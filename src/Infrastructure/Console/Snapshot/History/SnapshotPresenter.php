<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSummary;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\SourceText\SourceBytes;

/** @phpstan-import-type Summary from SnapshotSummary */
final class SnapshotPresenter
{
    /** @param Summary $summary */
    public static function render(array $summary, string $format, int $limit): string
    {
        $views = $summary['views'];
        $failures = $summary['failures'];
        sort($views, \SORT_STRING);
        usort($failures, static function (array $a, array $b): int {
            $byPath = strcmp($a[1], $b[1]);

            return $byPath !== 0 ? $byPath : strcmp($a[0], $b[0]);
        });
        $omitted = [
            'views' => max(0, \count($views) - $limit),
            'failures' => max(0, \count($failures) - $limit),
        ];
        $summary['views'] = \array_slice($views, 0, $limit);
        $summary['failures'] = \array_slice($failures, 0, $limit);
        if ($format === 'json') {
            $summary['views'] = array_map(SourceBytes::escapeInvalid(...), $summary['views']);
            foreach ($summary['failures'] as $index => [$code, $path]) {
                $summary['failures'][$index] = [$code, SourceBytes::escapeInvalid($path)];
            }

            return json_encode(['meta' => ProductIdentity::meta(gmdate('c'))] + $summary + ['omitted' => $omitted], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES) . "\n";
        }

        return self::text($summary, $omitted);
    }

    /**
     * @param Summary $summary
     * @param array{views:int, failures:int} $omitted
     */
    private static function text(array $summary, array $omitted): string
    {
        $lines = [
            \sprintf('%s  %ds ago  %s', $summary['id'], max(0, time() - $summary['created']), $summary['status']),
            'Scope: ' . $summary['scope'],
            'Complete: ' . ($summary['complete'] ? 'yes' : 'no'),
            'Files: ' . $summary['files'],
            'Declarations: ' . $summary['declarations'],
            'Dependencies: ' . $summary['dependencies'],
        ];
        if ($summary['pin'] !== null) {
            $lines[] = 'Pin: ' . self::label($summary['pin']);
        }
        foreach ($summary['views'] as $name) {
            $lines[] = 'View: ' . self::label($name);
        }
        foreach ($summary['failures'] as [$code, $path]) {
            $lines[] = 'Failure: ' . self::label($code) . ' ' . self::label($path);
        }
        foreach ($omitted as $name => $count) {
            if ($count > 0) {
                $lines[] = \sprintf('Truncated: %s omitted: %d.', $name, $count);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    private static function label(string $value): string
    {
        return json_encode(SourceBytes::escapeInvalid($value), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }
}
