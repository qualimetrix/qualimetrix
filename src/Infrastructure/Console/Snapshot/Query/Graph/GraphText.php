<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\LinkText;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\PlainText;

/** Recorded dependencies: neighbours, paths, links and cycles. */
final class GraphText
{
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
            yield from LinkText::lines($member['sites'], $indent, $member['depth'] === 1 ? '' : '  depth ' . $member['depth']);
            yield from PlainText::truncated('sites', \count($member['sites']), $member['omitted'], $indent . '  ');
        }
        yield from PlainText::truncated('classes', \count($group['members']), $group['omitted'], $indent);
    }

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    public static function paths(array $answer): iterable
    {
        $shown = \count($answer['items']);
        if ($shown === 0) {
            yield 'No path.';
        }
        $needed = $shown + $answer['omitted'];
        foreach ($answer['items'] as $path) {
            // One limit bounds both the paths and the steps of each.
            $needed = max($needed, \count($path['steps']) + $path['omitted']);
            yield from LinkText::route(LinkText::endpoints($path), $path['steps'], $path['omitted']);
        }
        if ($answer['lowerBound'] === true) {
            yield \sprintf('Truncated: paths omitted at least %d.', $answer['omitted']);
        } elseif ($answer['omitted'] > 0) {
            yield \sprintf('Truncated: paths omitted %d; use --max-paths=%d --limit=%d.', $answer['omitted'], $shown + $answer['omitted'], $needed);
        }
    }

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    public static function edges(array $answer): iterable
    {
        if ($answer['items'] === []) {
            yield 'No links.';
        }
        yield from LinkText::lines($answer['items']);
        yield from PlainText::truncated('links', \count($answer['items']), $answer['omitted']);
        yield from PlainText::doubts($answer);
    }

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    public static function cycles(array $answer): iterable
    {
        if (isset($answer['cutScope'])) {
            yield from self::proposal($answer);
            yield from PlainText::countingDoubts($answer);

            return;
        }
        if ($answer['items'] === []) {
            yield 'No cycles.';
        }
        foreach ($answer['items'] as $cycle) {
            $shown = \count($cycle['members']);
            yield \sprintf('Cycle of %d: %s', $shown + $cycle['omitted'], PlainText::layers($cycle['members']));
            yield from PlainText::truncated('members', $shown, $cycle['omitted'], '  ');
            yield from self::directions($cycle['crossings'] ?? ['items' => [], 'omitted' => 0], '  ');
        }
        yield from PlainText::truncated('cycles', \count($answer['items']), $answer['omitted']);
        yield from PlainText::countingDoubts($answer);
    }

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    private static function proposal(array $answer): iterable
    {
        yield 'Scope: unmarked observed references. The ordinary cycle list includes marked references.';
        $component = $answer['component'];
        if ($component === null) {
            yield 'No observed group cycle containing ' . PlainText::name($answer['member']) . '.';

            return;
        }
        yield 'Original component: ' . PlainText::layers($component['members']);
        yield from PlainText::truncated('members', \count($component['members']), $component['omitted']);
        yield "References excluded by allow_cycle: {$answer['excludedReferences']}.";
        yield from self::directions($answer['excluded'], '  ');
        if ($answer['outcome'] === 'nothing_to_propose') {
            yield 'Nothing to propose: no cycle remains after excluding marked references.';

            return;
        }
        $incomplete = $answer['cut']['omitted'] > 0 || array_any($answer['cut']['items'], static fn(array $item): bool => $item['kindsOmitted'] > 0);
        yield $incomplete ? 'Proposed cut (incomplete preview):' : 'Proposed cut:';
        yield from self::directions($answer['cut'], '  ');
        yield "Total cost: pairs {$answer['cost']['classPairs']}, references {$answer['cost']['references']}. Minimality: {$answer['minimality']}.";
        if (isset($answer['lowerBound'])) {
            yield "Lower bound: pairs {$answer['lowerBound']['classPairs']}, references {$answer['lowerBound']['references']} at equal pair count.";
            yield $answer['restorationComplete'] === true ? 'Restoration complete.' : 'Restoration budget exhausted; redundant cuts may remain.';
        }
    }

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    public static function matrix(array $answer): iterable
    {
        if ($answer['crossings']['items'] === []) {
            yield 'No links between groups.';
        }
        yield from self::directions($answer['crossings'], '');
        if ($answer['externalReferences'] > 0) {
            yield "References to external classes, not counted: {$answer['externalReferences']}.";
        }
        if ($answer['unassignedClasses'] > 0) {
            yield "Classes without an established layer, links not counted: {$answer['unassignedClasses']}.";
        }
        yield from PlainText::countingDoubts($answer);
    }

    /**
     * @param array<string,mixed> $crossings
     *
     * @return iterable<string>
     */
    private static function directions(array $crossings, string $indent): iterable
    {
        foreach ($crossings['items'] as $crossing) {
            $title = $indent . LinkText::endpoints($crossing) . "  pairs {$crossing['classPairs']}, references {$crossing['references']}";
            yield from LinkText::lines([$crossing['example']], $title . '  ');
            if (isset($crossing['kinds'])) {
                yield $indent . '  Kinds: ' . implode(', ', $crossing['kinds']);
                yield from PlainText::truncated('kinds', \count($crossing['kinds']), $crossing['kindsOmitted'], $indent . '  ');
            }
        }
        yield from PlainText::truncated('directions', \count($crossings['items']), $crossings['omitted'], $indent);
    }
}
