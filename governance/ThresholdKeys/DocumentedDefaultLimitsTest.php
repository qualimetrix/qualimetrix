<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\ThresholdKeys;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Holds the default limits written in the tables of the manual, in both
 * languages, against the option classes. No regression test sees a default that
 * changes in the code only, and `qmx man` prints these tables as the answer.
 *
 * Three forms are read: a table with an ID column and Warning and Error columns,
 * rows `| Warning | >= 10 |`, and rows of options. Limits in prose and those of
 * value objects in `code-smell.long-parameter-list` are not.
 */
final class DocumentedDefaultLimitsTest extends TestCase
{
    /** Judged by several criteria, not by a warning and an error. */
    private const array OF_CRITERIA = ['design.god-class', 'design.data-class'];

    #[Test]
    public function itStatesTheLimitsOfTheCode(): void
    {
        $limits = self::limitsOfTheCode();
        self::assertGreaterThan(20, \count($limits));

        foreach (['', '.ru'] as $language) {
            // The reference lists every level of every rule.
            self::assertSame($limits, self::sorted(self::fromTables('reference/default-thresholds' . $language . '.md')), 'default-thresholds' . $language);

            $listed = self::fromTables('rules/index' . $language . '.md');
            self::assertGreaterThan(15, \count($listed));
            foreach ($listed as $rule => $pairs) {
                self::assertContains($pairs[0], $limits[$rule] ?? [], \sprintf('rules/index%s.md: %s', $language, $rule));
            }

            $described = [];
            foreach (['cohesion', 'complexity', 'coupling', 'design', 'maintainability', 'size'] as $page) {
                $described += self::fromSections('rules/' . $page . $language . '.md');
            }
            // One number for both languages: a heading that this test cannot read drops a rule.
            self::assertCount(12, $described, implode(' ', array_keys($described)));
            self::assertSame(array_intersect_key($limits, $described), self::sorted($described), 'rule pages' . $language);
        }
    }

    /** @return array<string, list<array{float, float}>> the warning and the error of each level, by rule */
    private static function limitsOfTheCode(): array
    {
        $limits = [];
        foreach (ThresholdRuleDiscovery::ruleNameToOptionsClass() as $rule => $optionsClass) {
            $names = [];
            foreach (ThresholdRuleDiscovery::optionsClassesByPath($optionsClass) as $class) {
                $values = get_object_vars(new $class());
                $names = [...$names, ...array_keys(array_filter($values, is_numeric(...)))];
                $error = $values['error'] ?? $values['maxError'] ?? $values['maxDistanceError'] ?? null;
                // One limit alone separates the two severities, as in `duplication.clone`.
                $warning = $values['warning'] ?? $values['maxWarning'] ?? $values['maxDistanceWarning'] ?? $error;
                if (is_numeric($warning) && is_numeric($error)) {
                    $limits[$rule][] = [(float) $warning, (float) $error];
                }
            }
            if (!isset($limits[$rule]) && !\in_array($rule, self::OF_CRITERIA, true)) {
                self::assertDoesNotMatchRegularExpression('/(warning|error|threshold)\b/i', implode(' ', $names), $rule . ' has limits that this test does not read.');
            }
        }

        return self::sorted($limits);
    }

    /** @return array<string, list<array{float, float}>> */
    private static function fromTables(string $page): array
    {
        $limits = [];
        $columns = null;
        foreach (self::lines($page) as $line) {
            $cells = self::cells($line);
            if ($cells === []) {
                $columns = null;
            } elseif ($columns === null) {
                $columns = [array_search('ID', $cells, true), self::column($cells, 'Warning'), self::column($cells, 'Error')];
            } elseif (!\in_array(false, $columns, true)) {
                [$id, $warning, $error] = array_map(static fn(int|string $column): string => $cells[$column] ?? '', $columns);
                $pair = [self::number($warning), self::number($error)];
                if ($pair[0] !== null && $pair[1] !== null) {
                    $limits[trim($id, '`')][] = $pair;
                }
            }
        }

        return $limits;
    }

    /** @return array<string, list<array{float, float}>> */
    private static function fromSections(string $page): array
    {
        $limits = [];
        $rule = $warning = null;
        foreach (self::lines($page) as $line) {
            if (preg_match('/^\*\*(?:Rule ID|Идентификатор правила):\*\* `([^`]+)`/', $line, $match) === 1) {
                $rule = $match[1];
            }
            $cells = self::cells($line);
            $value = self::number(trim($cells[1] ?? '', '`'));
            if ($rule === null || $value === null) {
                continue;
            }
            if (\in_array($cells[0], ['Warning', '`warning`'], true)) {
                $warning = $value;
            } elseif (\in_array($cells[0], ['Error', '`error`'], true) && $warning !== null) {
                $limits[$rule][] = [$warning, $value];
                $warning = null;
            }
        }

        return $limits;
    }

    /** @param list<string> $cells */
    private static function column(array $cells, string $name): int|false
    {
        return array_find_key($cells, static fn(string $cell): bool => preg_match('/\b' . $name . '\b/', $cell) === 1) ?? false;
    }

    private static function number(string $cell): ?float
    {
        return preg_match('/^(?:[<>]=? ?)?(\d+(?:\.\d+)?)/', $cell, $match) === 1 ? (float) $match[1] : null;
    }

    /** @return list<string> */
    private static function cells(string $line): array
    {
        return str_starts_with($line, '|') ? array_map(trim(...), explode('|', trim($line, '| '))) : [];
    }

    /** @return list<string> */
    private static function lines(string $page): array
    {
        $source = file_get_contents(\dirname(__DIR__, 2) . '/manual/' . $page);
        self::assertIsString($source);

        return explode("\n", $source);
    }

    /**
     * @param array<string, list<array{float, float}>> $limits
     *
     * @return array<string, list<array{float, float}>>
     */
    private static function sorted(array $limits): array
    {
        ksort($limits);

        return $limits;
    }
}
