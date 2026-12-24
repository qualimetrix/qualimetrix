<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Views;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\LinkText;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\PlainText;

/** One line per class and view. Anything that weakens the assignment gets its own line below it. */
final class AssignmentText
{
    private const array DOUBTS = [
        'undecided' => 'undecided layers',
        'contenders' => 'possible owners',
        'chainStopsAt' => 'chain stops at',
        'unansweredExcludes' => 'unanswered excludes',
        'excluded' => 'excluded from',
    ];

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    public static function answer(array $answer): iterable
    {
        ['items' => $items, 'omitted' => $omitted] = $answer['assignments'];
        if ($items === []) {
            yield $answer['hasViews'] === true ? 'No observed names.' : 'No views declared.';
        }
        $name = null;
        foreach ($items as $row) {
            if ($row['fqn'] !== $name) {
                $name = $row['fqn'];
                yield PlainText::name($name);
            }
            yield from self::row($row);
        }
        yield from PlainText::truncated('assignments', \count($items), $omitted);
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return iterable<string>
     */
    public static function row(array $row): iterable
    {
        $assigned = $row['assigned'];
        yield '  ' . PlainText::name($row['view']) . '  ' . ($assigned === null ? PlainText::layer(null) : self::match($assigned))
            . ($row['hasLayers'] === true ? '' : '  view declares no layers')
            . ($row['edgeEndOnly'] === true ? '  edge end only' : '')
            . LinkText::notes($row);
        if ($assigned !== null && $row['firstEstablished'] !== $assigned['layer']) {
            yield '    ' . ($row['firstEstablished'] === null
                ? 'no layer is established: every match has an unanswered exclude'
                : 'first established layer: ' . PlainText::name($row['firstEstablished']));
        }
        yield from self::otherMatches($row);
        foreach (self::DOUBTS as $field => $label) {
            ['items' => $names, 'omitted' => $omitted] = $row[$field];
            if ($names !== []) {
                yield "    $label: " . PlainText::layers($names);
            }
            yield from PlainText::truncated($label, \count($names), $omitted, '    ');
        }
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return iterable<string>
     */
    private static function otherMatches(array $row): iterable
    {
        $contending = $row['contendingMatches'];
        $shadowed = $row['shadowed'];
        // Two lists hide the declaration order that decides between them.
        $ordered = $contending['items'] !== [] && $shadowed['items'] !== [];
        $position = static fn(array $match): string => $ordered ? '  position ' . $match['position'] : '';
        foreach ($contending['items'] as $match) {
            yield '    also matches ' . self::match($match) . $position($match);
        }
        yield from PlainText::truncated('other matches', \count($contending['items']), $contending['omitted'], '    ');
        foreach ($shadowed['items'] as $match) {
            yield '    also matches ' . self::match($match) . $position($match)
                . '  shadowed by ' . PlainText::name($row['shadowedBy'])
                . ($match['exemption'] === null ? '' : '  exempt: ' . $match['exemption']);
        }
        yield from PlainText::truncated('shadowed matches', \count($shadowed['items']), $shadowed['omitted'], '    ');
    }

    /** @param array<string,mixed> $match */
    private static function match(array $match): string
    {
        ['items' => $criteria, 'omitted' => $omitted] = $match['criteria'];

        return PlainText::name($match['layer']) . '  ' . self::criteria($criteria)
            . ($omitted === 0 ? '' : \sprintf('  (Truncated: criteria omitted %d; use --limit=%d)', $omitted, \count($criteria) + $omitted));
    }

    /** @param list<array<string,mixed>> $criteria */
    public static function criteria(array $criteria): string
    {
        return implode(', ', array_map(static fn(array $item): string => $item['kind'] . ' ' . PlainText::name($item['value']), $criteria));
    }
}
