<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotHistory;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\SourceText\SourceBytes;

/**
 * @phpstan-import-type Summary from SnapshotSelection
 * @phpstan-import-type Listing from SnapshotHistory
 * @phpstan-import-type Outcome from SnapshotHistory
 */
final class SnapshotPresenter
{
    /** @param Summary|Listing|Outcome $summary */
    public static function render(array $summary, string $format, int $limit): string
    {
        if (isset($summary['snapshots'])) {
            return self::listing($summary, $format, $limit);
        }
        if (isset($summary['removed'])) {
            return $format === 'json'
                ? self::json(['status' => 'pruned', 'removed' => $summary['removed'], 'skipped' => $summary['skipped']])
                : \sprintf("Pruned snapshot history.\nRemoved: %d\nSkipped: %d\n", $summary['removed'], $summary['skipped']);
        }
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

            $age = time() - $summary['created'];

            return self::json([
                'id' => $summary['id'],
                'ageSeconds' => max(0, $age),
                'status' => $summary['status'],
                'clockRegression' => $age < 0,
            ] + $summary + ['omitted' => $omitted]);
        }

        return self::text($summary, $omitted);
    }

    /** @param Listing $listing */
    private static function listing(array $listing, string $format, int $limit): string
    {
        $now = time();
        $omitted = $listing['total'] - \count($listing['snapshots']);
        if ($format === 'json') {
            foreach ($listing['snapshots'] as $index => $row) {
                $listing['snapshots'][$index]['ageSeconds'] = max(0, $now - $row['created']);
                $listing['snapshots'][$index]['clockRegression'] = $row['created'] > $now;
            }

            return self::json(['status' => 'listed', 'limit' => $limit] + $listing + ['omitted' => ['snapshots' => $omitted]]);
        }

        $lines = [\sprintf('Snapshots: %d (newest first, limit: %d)', $listing['total'], $limit)];
        foreach ($listing['snapshots'] as $row) {
            $age = $row['created'] > $now ? 'clock regression' : ($now - $row['created']) . 's ago';
            $pin = $row['pin'] === null ? '' : ' ' . self::label($row['pin']);
            $lines[] = \sprintf('%s  %s  %s%s  Scope: %s', $row['id'], $age, $row['category'], $pin, $row['scope']);
        }
        $lines[] = 'Skipped: ' . $listing['skipped'];
        if ($omitted > 0) {
            $lines[] = \sprintf('Truncated: snapshots omitted: %d.', $omitted);
        }

        return implode("\n", $lines) . "\n";
    }

    /** @param array<string, mixed> $answer */
    private static function json(array $answer): string
    {
        return json_encode(['meta' => ProductIdentity::meta(gmdate('c'))] + $answer, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES) . "\n";
    }

    /** @param Summary $summary */
    private static function status(array $summary): string
    {
        $age = time() - $summary['created'];

        return \sprintf('%s  %s  %s', $summary['id'], $age < 0 ? 'clock regression' : $age . 's ago', $summary['status'])
            . (isset($summary['reason']) ? ': ' . $summary['reason'] : '');
    }

    /**
     * @param Summary $summary
     * @param array{views:int, failures:int} $omitted
     */
    private static function text(array $summary, array $omitted): string
    {
        $lines = [
            self::status($summary),
            'Scope: ' . $summary['scope'],
            'Complete: ' . ($summary['complete'] ? 'yes' : 'no'),
            'Files: ' . $summary['files'],
            'Declarations: ' . $summary['declarations'],
            'Dependencies: ' . $summary['dependencies'],
            ...self::validation($summary),
        ];
        if (isset($summary['warning'])) {
            $lines[] = 'Warning: ' . $summary['warning'];
        }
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

    /**
     * @param Summary $summary
     *
     * @return list<string>
     */
    private static function validation(array $summary): array
    {
        if (!isset($summary['valid'])) {
            return [];
        }

        return [
            'Build: ' . $summary['build'],
            'Compatible: ' . ($summary['compatible'] ? 'yes' : 'no'),
            'Valid: ' . ($summary['valid'] ? 'yes' : 'no'),
        ];
    }

    private static function label(string $value): string
    {
        return json_encode(SourceBytes::escapeInvalid($value), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }
}
