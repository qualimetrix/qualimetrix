<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Address;

use Qualimetrix\Manual\Contract\ManualAddress;
use Qualimetrix\Manual\Page\PageLine;

/**
 * Orders entries by how close they are to a name that has no entry: similar
 * names first, then articles whose title or text contains every word of it.
 */
final class CloseEntries
{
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
        foreach ($entries as $index => $entry) {
            $rank = self::nameRank($wanted, ManualAddress::normalized($entry->address->name)) ?? self::textRank($words, $entry->article);
            if ($rank !== null) {
                $ranks[$index] = $rank;
            }
        }
        // Stable, so equal ranks keep the order of the index.
        asort($ranks);

        return array_map(static fn(int $index): Entry => $entries[$index], array_keys($ranks));
    }

    /** Below 1000, or null when the names are not similar. */
    private static function nameRank(string $wanted, string $name): ?int
    {
        $distance = levenshtein($wanted, $name);
        $shared = \count(array_intersect(self::segments($wanted), self::segments($name)));
        $isTypo = $distance <= max(1, intdiv(\strlen($wanted), 4));

        return $isTypo || $shared > 0 ? min(999, max(0, 500 + $distance - 10 * $shared - ($isTypo ? 400 : 0))) : null;
    }

    /** @param list<string> $words */
    private static function textRank(array $words, Article $article): ?int
    {
        $title = strtolower($article->text->title);
        $text = strtolower(implode("\n", array_map(static fn(PageLine $line): string => $line->text, $article->text->lines())));
        $has = static fn(string $where): bool => $words !== [] && array_all($words, static fn(string $word): bool => str_contains($where, $word));

        return match (true) {
            $has($title) => 1000,
            $has($text) => 1001,
            default => null,
        };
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
