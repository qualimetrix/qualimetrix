<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

/** One line per class pair and file: endpoints, then every line with its dependency kind. */
final class LinkText
{
    /**
     * Sites arrive ordered by endpoints, file and line. Repeated sites stay repeated.
     *
     * @param list<array<string,mixed>> $sites
     *
     * @return iterable<string>
     */
    public static function lines(array $sites, string $indent = '', string $suffix = ''): iterable
    {
        $current = null;
        $line = '';
        foreach ($sites as $site) {
            $notes = self::notes($site) . $suffix;
            $key = [$site['from'], $site['to'], $site['file'], $notes];
            $place = $site['line'] . ' ' . $site['kind'];
            if ($key === $current) {
                $line .= ', ' . $place;
                continue;
            }
            if ($current !== null) {
                yield $line . $current[3];
            }
            $current = $key;
            $line = $indent . self::endpoints($site) . '  ' . PlainText::name($site['file']) . ':' . $place;
        }
        if ($current !== null) {
            yield $line . $current[3];
        }
    }

    /** @param array<string,mixed> $link */
    public static function endpoints(array $link): string
    {
        return PlainText::name($link['from']) . ' -> ' . PlainText::name($link['to']);
    }

    /**
     * A single hop is its own summary.
     *
     * @param list<array<string,mixed>> $steps
     *
     * @return iterable<string>
     */
    public static function route(string $summary, array $steps, int $omitted, string $suffix = ''): iterable
    {
        if (\count($steps) === 1 && $omitted === 0) {
            yield from self::lines($steps, suffix: $suffix);

            return;
        }
        yield $summary . '  ' . (\count($steps) + $omitted) . ' steps' . $suffix;
        foreach ($steps as $step) {
            yield from self::lines([$step], '  ');
        }
        yield from PlainText::truncated('steps', \count($steps), $omitted, '  ');
    }

    /** @param array<string,mixed> $row */
    public static function notes(array $row): string
    {
        return (($row['uncertain'] ?? false) === true ? '  uncertain' : '')
            . (($row['provisional'] ?? false) === true ? '  provisional' : '');
    }
}
