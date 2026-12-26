<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Address;

use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Manual\Contract\Catalog;
use Qualimetrix\Manual\Contract\ManualAddress;
use Qualimetrix\Manual\Page\CompactPage;
use Qualimetrix\Manual\Page\MalformedPage;
use Qualimetrix\Manual\Page\PageLine;

/** Splits a page into articles by the `<!-- man: catalog name -->` lines directly below its headings. */
final class ArticleReader
{
    private const string MARKER = '/^<!-- man: (?<catalog>[a-z]+) (?<name>[^\s]+) -->$/';
    private const string ANY_MARKER = '/<!--\s*man\b/';

    /**
     * @param list<ManualAddress> $assigned addresses of the whole page, for a page that cannot carry markers
     *
     * @throws MalformedPage when a marker is misplaced or the page as a whole has no address
     */
    public static function read(RelativePath $path, CompactPage $page, array $assigned = []): Article
    {
        $lines = $page->lines;
        $addresses = self::addresses($lines);
        if ($assigned !== []) {
            $addresses[0] = $assigned;
        }
        if (!isset($addresses[0], $lines[0]->heading)) {
            throw MalformedPage::at(1, 'the page has to begin with a heading that has an address');
        }

        return self::article($path, $lines, $addresses, 0, \count($lines));
    }

    /**
     * @param list<PageLine> $lines
     *
     * @return array<int, non-empty-list<ManualAddress>> by the index of the heading line
     */
    private static function addresses(array $lines): array
    {
        $addresses = [];
        $heading = null;
        foreach ($lines as $index => $line) {
            if ($line->heading !== null) {
                $heading = $index;
            } elseif (!$line->matches(self::ANY_MARKER)) {
                $heading = null;
            } else {
                $catalog = preg_match(self::MARKER, $line->text, $match) === 1 ? Catalog::tryFrom($match['catalog']) : null;
                if ($heading === null || $catalog === null || !isset($match['name'])) {
                    throw MalformedPage::at($line->number, 'an address that is not directly below a heading, or names no catalog');
                }
                $addresses[$heading][] = new ManualAddress($catalog, $match['name']);
            }
        }

        return $addresses;
    }

    /**
     * @param list<PageLine> $lines
     * @param array<int, non-empty-list<ManualAddress>> $addresses
     */
    private static function article(RelativePath $path, array $lines, array $addresses, int $begin, int $end): Article
    {
        $own = [$lines[$begin]];
        $nested = [];
        for ($index = $begin + 1; $index < $end; ++$index) {
            if (isset($addresses[$index])) {
                $next = PageLine::endOfHeading($lines, $index, $end);
                $nested[] = self::article($path, $lines, $addresses, $index, $next);
                $index = $next - 1;
            } else {
                $own[] = $lines[$index];
            }
        }

        return new Article($addresses[$begin], $path, Section::ofArticle($own), \array_slice($lines, $begin, $end - $begin), $nested);
    }
}
