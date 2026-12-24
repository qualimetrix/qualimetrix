<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\LinkText;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\PlainText;

/** Static reach. An absent row proves something only without a gap, so every gap names its cause. */
final class ReachText
{
    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    public static function consumers(array $answer): iterable
    {
        yield \sprintf(
            'Consumers of %s by %s, %s.',
            PlainText::name($answer['class']),
            PlainText::name($answer['by']),
            $answer['transitive'] === true ? 'transitive' : 'direct',
        );
        yield from self::entries($answer);
        if ($answer['items'] === []) {
            yield 'No consumers found.';
        }
        foreach ($answer['items'] as $row) {
            yield from LinkText::route(PlainText::name($row['name']), $row['steps'], 0, self::membership($row));
        }
        yield from PlainText::truncated('classes', \count($answer['items']), $answer['omitted']);
        yield $answer['limitations'];
        yield from PlainText::doubts($answer);
    }

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    private static function entries(array $answer): iterable
    {
        $roots = $answer['provenRoots'] ?? null;
        $possible = $answer['possibleConsumers'] ?? 0;
        if ($roots !== null) {
            yield "Entry points: $roots proven. Possible consumers: $possible.";
        }
        if ($answer['gap'] === true) {
            yield 'Gap: ' . match (true) {
                $roots === 0 => 'no entry point is proven.',
                $possible > 0 => 'possible consumers are counted, not listed.',
                default => 'collection is incomplete.',
            };
        }
    }

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    public static function unreached(array $answer): iterable
    {
        $uncertain = $answer['uncertainDeclarations'];
        yield $answer['evidence'];
        yield "Entry points: {$answer['provenRoots']} proven, {$answer['possibleRoots']} possible. Uncertain declarations: $uncertain."
            . ($answer['view'] === null ? '' : ' View: ' . PlainText::name($answer['view']) . '.');
        yield match (true) {
            $answer['gap'] !== true => $answer['items'] === [] ? 'No unreached declarations.' : 'Unreached declarations:',
            $answer['provenRoots'] === 0 => 'List withheld: no entry point is proven.',
            $uncertain === 0 => 'List withheld: collection is incomplete.',
            default => 'Gap: uncertain declarations may be reached from possible entry points and are not listed.',
        };
        $sites = 0;
        foreach ($answer['items'] as $row) {
            $sites += \count($row['sites']);
            yield PlainText::name($row['name']) . '  ' . self::places($row['sites']) . self::membership($row);
        }
        yield from PlainText::truncated('classes', \count($answer['items']), $answer['omitted']);
        yield from PlainText::truncated('sites', $sites, $answer['omittedSites']);
        yield $answer['limitations'];
        yield from PlainText::doubts($answer);
    }

    /** @param list<array<string,mixed>> $sites */
    private static function places(array $sites): string
    {
        return $sites === []
            ? '(sites not shown)'
            : implode(', ', array_map(static fn(array $site): string => PlainText::name($site['file']) . ':' . $site['line'], $sites));
    }

    /** @param array<string,mixed> $row */
    private static function membership(array $row): string
    {
        return (isset($row['groups']) ? '  in ' . PlainText::layers($row['groups']) : '') . LinkText::notes($row);
    }
}
