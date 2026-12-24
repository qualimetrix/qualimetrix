<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Views;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\PlainText;

/** One line per layer that turns on membership alone; exclusions and declared exposure add their own lines. */
final class ExplanationText
{
    private const array OUTCOMES = ['Matches' => 'matches', 'DoesNotMatch' => 'does not match', 'Undecidable' => 'undecided'];

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    public static function answer(array $answer): iterable
    {
        yield PlainText::name($answer['assignment']['fqn']);
        yield from AssignmentText::row($answer['assignment']);
        ['items' => $templates, 'omitted' => $hidden] = $answer['emptyTemplates'];
        if ($templates !== []) {
            yield 'Templates without a layer: ' . PlainText::layers($templates);
        }
        yield from PlainText::truncated('templates', \count($templates), $hidden);
        yield from self::absorbed($answer['absorbedBindings']);
        ['items' => $layers, 'omitted' => $omitted] = $answer['layers'];
        if ($layers === []) {
            yield 'No layers to explain.';
        }
        foreach ($layers as $layer) {
            yield from self::layer($layer);
        }
        yield from PlainText::truncated('layers', \count($layers), $omitted);
    }

    /**
     * No other line tells that a template left out an instance.
     *
     * @param array<string,mixed> $bindings
     *
     * @return iterable<string>
     */
    private static function absorbed(array $bindings): iterable
    {
        foreach ($bindings['items'] as $binding) {
            ['items' => $owners, 'omitted' => $hidden] = $binding['takenBy'];
            yield 'Layer not created: ' . PlainText::name($binding['name']) . '  from ' . PlainText::name($binding['template'])
                . '  classes taken by ' . PlainText::layers($owners);
            yield from PlainText::truncated('owners', \count($owners), $hidden, '  ');
        }
        yield from PlainText::truncated('layers not created', \count($bindings['items']), $bindings['omitted']);
    }

    /**
     * @param array<string,mixed> $layer
     *
     * @return iterable<string>
     */
    private static function layer(array $layer): iterable
    {
        $shown = $layer['alternatives']['items'];
        $membership = self::evidence($shown, 'positive', $layer['positiveCriteria'], $layer['matchedCriteria']);
        $title = PlainText::name($layer['layer']) . self::declaration($layer) . '  ';
        if ($layer['exclusion'] === null && $layer['positiveMode'] === 'any') {
            yield $title . self::verdict(self::state($layer), $membership);
        } else {
            yield $title . self::state($layer);
            yield '  membership (' . $layer['positiveMode'] . ') ' . self::verdict(self::OUTCOMES[$layer['positive']], $membership);
        }
        if ($layer['exclusion'] !== null) {
            yield '  exclude (' . $layer['exclusionMode'] . ', ' . ($layer['exclusionApplied'] === true ? 'applied' : 'not applied') . ') '
                . self::verdict(self::OUTCOMES[$layer['exclusion']], self::evidence($shown, 'exclude', $layer['exclusionCriteria']));
        }
        yield from PlainText::truncated('criteria', \count($shown), $layer['alternatives']['omitted'], '  ');
        if ($layer['exposureDeclared'] === true) {
            yield from self::exposure($layer);
        }
    }

    /** @param array<string,mixed> $layer */
    private static function state(array $layer): string
    {
        $flags = ['matches' => $layer['matched'], 'excluded' => $layer['excluded'], 'undecided' => $layer['undecided']];
        $states = array_keys($flags, true, true);

        return $states === [] ? 'does not match' : implode(', ', $states);
    }

    /** @param array<string,mixed> $layer */
    private static function declaration(array $layer): string
    {
        return ($layer['declaration'] === $layer['layer'] ? '' : '  from ' . PlainText::name($layer['declaration']))
            . ($layer['lifecycle'] === 'Active' ? '' : '  ' . strtolower($layer['lifecycle']));
    }

    /**
     * Truncation can hide the criterion that decided the answer. State it even when its test is not shown.
     *
     * @param list<array<string,mixed>> $shown
     * @param array<string,mixed> $evaluation
     * @param array<string,mixed> $winning
     *
     * @return array<string,string> Criteria by their outcome.
     */
    private static function evidence(array $shown, string $side, array $evaluation, array $winning = ['items' => []]): array
    {
        $tests = [];
        foreach ($shown as $test) {
            if ($test['side'] === $side) {
                $tests[$test['outcome']][] = $test;
            }
        }
        $facts = [];
        foreach ($tests as $outcome => $criteria) {
            $facts[self::OUTCOMES[$outcome]] = AssignmentText::criteria($criteria);
        }
        $hidden = self::hidden(array_merge($evaluation['matched']['items'], $winning['items']), $tests['Matches'] ?? []);
        if ($hidden !== []) {
            $facts['also matches'] = AssignmentText::criteria($hidden);
        }
        $undecided = array_diff($evaluation['undecidable']['items'], array_column($tests['Undecidable'] ?? [], 'kind'));
        if ($undecided !== []) {
            $facts['also undecided'] = PlainText::layers(array_values($undecided));
        }

        return $facts;
    }

    /** @param array<string,string> $facts */
    private static function verdict(string $outcome, array $facts): string
    {
        if (array_keys($facts) === [$outcome]) {
            return $outcome . '  ' . $facts[$outcome];
        }
        $lines = [];
        foreach ($facts as $label => $criteria) {
            $lines[] = $label . ' ' . $criteria;
        }

        return $outcome . ': ' . ($lines === [] ? '(criteria not shown)' : implode('; ', $lines));
    }

    /**
     * @param array<array<string,mixed>> $decisive
     * @param list<array<string,mixed>> $shown
     *
     * @return list<array<string,mixed>>
     */
    private static function hidden(array $decisive, array $shown): array
    {
        $rest = [];
        foreach ($decisive as $criterion) {
            $rest[$criterion['kind'] . ' ' . $criterion['value']] = $criterion;
        }
        foreach ($shown as $criterion) {
            unset($rest[$criterion['kind'] . ' ' . $criterion['value']]);
        }

        return array_values($rest);
    }

    /**
     * @param array<string,mixed> $layer
     *
     * @return iterable<string>
     */
    private static function exposure(array $layer): iterable
    {
        ['items' => $patterns, 'omitted' => $omitted] = $layer['exposures'];
        if ($patterns === []) {
            yield '  exposes nothing: closed to every other layer';

            return;
        }
        $answers = [];
        foreach ($patterns as $item) {
            $answers[self::OUTCOMES[$item['matches'] === true ? 'Matches' : 'DoesNotMatch']][] = $item['pattern'];
        }
        yield '  ' . self::verdict(
            $layer['exposed'] === true ? 'exposes this class' : 'does not expose this class',
            array_map(PlainText::layers(...), $answers),
        );
        yield from PlainText::truncated('exposure patterns', \count($patterns), $omitted, '  ');
    }
}
