<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Address;

use Qualimetrix\Manual\Contract\ManualAddress;
use Qualimetrix\Manual\Page\PageLine;

/**
 * Orders entries by how close they are to a name that has no entry: names with
 * a part equal to it, similar names, then articles with a heading, and last with
 * a text, where every word of it begins a word. An article is named once, by its
 * closest name, and with the section whose heading fits when its own does not.
 */
final class CloseEntries
{
    private const int HEADING = 1000;
    private const int TEXT = 1001;

    /**
     * @param list<Entry> $entries
     *
     * @return list<Entry>
     */
    public static function to(string $name, array $entries): array
    {
        $wanted = ManualAddress::normalized($name);
        $words = self::words($name);
        $ranks = [];
        $sections = [];
        foreach ($entries as $index => $entry) {
            $rank = self::nameRank($wanted, $entry->address->fixedPart());
            if ($rank === null) {
                $sections[$index] = self::fittingSection($words, $entry->article);
                $rank = $sections[$index] === null ? self::textRank($words, $entry->article) : self::HEADING;
            }
            if ($rank !== null) {
                $ranks[$index] = $rank;
            }
        }
        // Stable, so equal ranks keep the order of the index.
        asort($ranks);

        $close = [];
        foreach (array_keys($ranks) as $index) {
            $close[spl_object_id($entries[$index]->article)] ??= self::at($sections[$index] ?? null, $entries[$index]);
        }

        return array_values($close);
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<Entry>
     */
    public static function withHeading(string $words, array $entries): array
    {
        $words = self::words($words);
        $fitting = [];
        foreach ($entries as $entry) {
            $section = self::fittingSection($words, $entry->article);
            if ($section !== null) {
                $fitting[spl_object_id($entry->article)] ??= self::at($section, $entry);
            }
        }

        return array_values($fitting);
    }

    private static function at(?Section $section, Entry $entry): Entry
    {
        return $section === null || $section === $entry->article->text ? $entry : new Entry($entry->address, $entry->article, $section->name);
    }

    /** Negative for an equal part, below 1000 for a similar name, or null when the names are not similar. */
    private static function nameRank(string $wanted, string $name): ?int
    {
        $distance = levenshtein($wanted, $name);
        if (preg_match('/(?:^|[.:-])' . preg_quote($wanted, '/') . '(?:[.:-]|$)/', $name) === 1) {
            return $distance - 1000;
        }
        $shared = \count(array_intersect(self::segments($wanted), self::segments($name)));
        $isTypo = $distance <= max(1, intdiv(\strlen($wanted), 4));

        return $isTypo || $shared > 0 ? min(999, max(0, 500 + $distance - 10 * $shared - ($isTypo ? 400 : 0))) : null;
    }

    /** @param list<string> $words */
    private static function fittingSection(array $words, Article $article): ?Section
    {
        return array_find([$article->text, ...$article->text->descendants()], static fn(Section $section): bool => self::has($words, $section->title));
    }

    /** @param list<string> $words */
    private static function textRank(array $words, Article $article): ?int
    {
        $text = implode("\n", array_map(static fn(PageLine $line): string => $line->text, $article->text->lines()));

        return self::has($words, $text) ? self::TEXT : null;
    }

    /** @param list<string> $words */
    private static function has(array $words, string $text): bool
    {
        return $words !== [] && array_all($words, static fn(string $word): bool => preg_match('/(?<![a-z0-9])' . $word . '/i', $text) === 1);
    }

    /** @return list<string> */
    private static function segments(string $name): array
    {
        preg_match_all('/[^.:]+/', $name, $matches);

        return $matches[0];
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        preg_match_all('/[a-z0-9]+/', strtolower($name), $matches);

        return $matches[0];
    }
}
