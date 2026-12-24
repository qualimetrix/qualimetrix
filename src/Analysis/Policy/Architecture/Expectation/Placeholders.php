<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

/** Reads `with` and fills the `{name}` placeholders of one entry. */
final class Placeholders
{
    private const string NAME = '[A-Za-z_][A-Za-z0-9_]*';

    private function __construct() {}

    /**
     * Lists inside one map multiply; the maps of a list add up.
     *
     * @return non-empty-list<array<string, string>>
     */
    public static function rows(mixed $with, EntrySpot $spot): array
    {
        if (!\is_array($with) || $with === []) {
            throw $spot->refusal('with', 'write a map of placeholder names to values, or a list of such maps.');
        }
        $rows = [];
        foreach (array_is_list($with) ? $with : [$with] as $map) {
            if (!\is_array($map) || $map === [] || array_is_list($map)) {
                throw $spot->refusal('with', 'every item is a map of placeholder names to values.');
            }
            array_push($rows, ...self::product($map, $spot));
        }

        return $rows;
    }

    /**
     * @param non-empty-array<array-key, mixed> $map
     *
     * @return non-empty-list<array<string, string>>
     */
    private static function product(array $map, EntrySpot $spot): array
    {
        $rows = [[]];
        foreach ($map as $name => $written) {
            $values = self::values((string) $name, $written, $spot);
            $rows = array_merge(...array_map(static fn(array $row): array => array_map(
                static fn(string $value): array => [...$row, $name => $value],
                $values,
            ), $rows));
        }

        return $rows;
    }

    /** @return non-empty-list<string> */
    private static function values(string $name, mixed $written, EntrySpot $spot): array
    {
        if (preg_match('/\A' . self::NAME . '\z/', $name) !== 1) {
            throw $spot->refusal('with', \sprintf('"%s" is not a placeholder name.', $name));
        }
        $values = [];
        foreach (\is_array($written) ? $written : [$written] as $value) {
            $values[] = $spot->text(\is_int($value) ? (string) $value : $value, 'with.' . $name);
        }

        return $values === [] ? throw $spot->refusal('with.' . $name, 'the list is empty, so the entry would judge nothing.') : $values;
    }

    /** @param array<string, string> $row */
    public static function fill(string $text, array $row): string
    {
        return strtr($text, array_combine(
            array_map(static fn(string $name): string => '{' . $name . '}', array_keys($row)),
            array_values($row),
        ));
    }

    /**
     * Every row has to fill every placeholder, and nothing may be declared in vain.
     *
     * @param list<string> $texts
     * @param non-empty-list<array<string, string>> $rows
     */
    public static function judge(array $texts, array $rows, EntrySpot $spot): void
    {
        preg_match_all('/\{(' . self::NAME . ')\}/', implode("\n", $texts), $found);
        $used = array_values(array_unique($found[1]));
        foreach ($rows as $row) {
            $missing = array_diff($used, array_keys($row));
            if ($missing !== []) {
                throw $spot->refusal('with', \sprintf('gives no value for {%s}.', implode('}, {', $missing)));
            }
            $unused = array_diff(array_keys($row), $used);
            if ($unused !== []) {
                throw $spot->refusal('with', \sprintf('{%s} is not used in the entry.', implode('}, {', $unused)));
            }
        }
    }
}
