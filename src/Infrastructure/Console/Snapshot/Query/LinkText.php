<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

/** Shared link and neighbor rendering for graph questions and fixed batches. */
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

    /**
     * Only a grouped answer carries assignment doubts, so their presence tells the two forms apart.
     *
     * @param array<string,mixed> $answer
     * @param 'dependencies'|'dependents' $subject
     *
     * @return iterable<string>
     */
    public static function neighbors(array $answer, string $subject): iterable
    {
        $grouped = \array_key_exists('uncertain', $answer);
        if ($answer['items'] === []) {
            yield "No $subject.";
        }
        foreach ($answer['items'] as $group) {
            if ($grouped) {
                yield PlainText::layer($group['name']);
            }
            yield from self::members($group, $grouped ? '  ' : '');
        }
        yield from PlainText::truncated($grouped ? 'groups' : 'classes', \count($answer['items']), $answer['omitted']);
        yield from PlainText::doubts($answer);
    }

    /**
     * @param array<string,mixed> $group
     *
     * @return iterable<string>
     */
    private static function members(array $group, string $indent): iterable
    {
        foreach ($group['members'] as $member) {
            yield from self::lines($member['sites'], $indent, $member['depth'] === 1 ? '' : '  depth ' . $member['depth']);
            yield from PlainText::truncated('sites', \count($member['sites']), $member['omitted'], $indent . '  ');
        }
        yield from PlainText::truncated('classes', \count($group['members']), $group['omitted'], $indent);
    }
}
