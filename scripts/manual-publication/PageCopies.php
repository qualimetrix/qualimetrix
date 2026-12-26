<?php

declare(strict_types=1);

namespace Qualimetrix\ManualPublication;

use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Manual\ManualLibrary;
use Qualimetrix\Manual\Page\CompactPage;
use Qualimetrix\Manual\Page\MalformedPage;
use Qualimetrix\Manual\Page\PageLine;
use Qualimetrix\Manual\Rendering\CompactRenderer;

/**
 * The compact markdown copies the website serves beside its pages, and what is
 * wrong with them. The problems are invisible on the rendered site.
 */
final readonly class PageCopies
{
    /**
     * The home page advertises the product to people, and the changelog is
     * longer than the rest of the documentation.
     */
    private const array HTML_ONLY_PAGES = ['index.md', 'changelog.md'];

    /**
     * @param array<string, string> $texts copy by page path
     * @param array<string, list<string>> $anchors of all headings, by page path
     * @param list<string> $problems
     */
    private function __construct(
        public array $texts,
        public array $anchors,
        public array $problems,
    ) {}

    /** @param list<string> $navigation source paths of the pages the site shows */
    public static function of(ManualLibrary $library, array $navigation): self
    {
        $published = array_values(array_diff($navigation, self::HTML_ONLY_PAGES));
        $sources = $library->pages();
        $pages = array_map(static fn(RelativePath $page): string => $page->value(), $sources);
        $problems = [
            ...self::each('%s: not in the navigation of the site', array_diff($pages, $published)),
            ...self::each('%s: in the navigation, but not in the manual', array_diff($published, $pages)),
        ];

        $links = [];
        $texts = [];
        $anchors = [];
        foreach ($sources as $page) {
            $target = new PageCopyLinks($pages, self::HTML_ONLY_PAGES);
            try {
                $compact = CompactPage::fromSource($library->source($page));
                $lines = array_map(static fn(PageLine $line): string => $line->text, $compact->lines);
                $anchors[$page->value()] = $compact->anchors;
                $texts[$page->value()] = new CompactRenderer($target)->render($page, $lines);
            } catch (MalformedPage $malformed) {
                $problems[] = $page->value() . ': ' . $malformed->getMessage();

                continue;
            }
            $links = [...$links, ...self::each($page->value() . ': link to %s, which the site does not have', $target->dead())];
        }

        return new self($texts, $anchors, [...$problems, ...$links, ...self::indexProblems($library->index(), $pages)]);
    }

    /**
     * @param list<string> $pages
     *
     * @return list<string>
     */
    private static function indexProblems(string $index, array $pages): array
    {
        $site = preg_quote(ProductIdentity::docsUrl(), '~');
        $link = '~\[[^\[\]]+\]\(' . $site . '/([^)\s#]*)(?:#[^)\s]*)?(?:\s+"[^"]*")?\)~';
        preg_match_all($link, $index, $matches);
        preg_match_all('~' . $site . '/[^)\s]*\.md~', (string) preg_replace($link, '', $index), $broken);
        $linked = array_unique($matches[1]);

        return [
            ...self::each('llms.txt: %s is not written as a complete link', array_unique($broken[0])),
            ...self::each('llms.txt: no link to %s, so agents cannot find the page', array_diff($pages, $linked)),
            ...self::each('llms.txt: link to %s, which has no copy', array_diff($linked, $pages)),
        ];
    }

    /**
     * @param array<string> $paths
     *
     * @return list<string>
     */
    private static function each(string $problem, array $paths): array
    {
        sort($paths);

        return array_map(static fn(string $path): string => \sprintf($problem, $path), $paths);
    }
}
