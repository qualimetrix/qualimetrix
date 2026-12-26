<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Address;

use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Manual\Contract\ManualAddress;
use Qualimetrix\Manual\Page\CompactPage;
use Qualimetrix\Manual\Page\MalformedPage;
use Qualimetrix\Manual\Page\PageLine;

/**
 * Finds the article or section for an anchor of one page.
 *
 * The anchor is looked up on the whole page, as on the website. When its
 * heading was left out of the compact text, the nearest heading above it that
 * was kept answers instead.
 */
final readonly class PagePlaces
{
    /** @var array<int, Place> by the number of the heading line */
    private array $places;

    private function __construct(
        private CompactPage $page,
        public Article $article,
    ) {
        $places = [];
        foreach ($article->flattened() as $one) {
            $places[$one->text->introduction[0]->number] = new Place($one);
            foreach ($one->text->descendants() as $section) {
                $places[$section->introduction[0]->number] = new Place($one, $section);
            }
        }
        $this->places = $places;
    }

    /**
     * @param list<ManualAddress> $assigned see {@see ArticleReader::read()}
     *
     * @throws MalformedPage
     */
    public static function onPage(RelativePath $path, string $source, array $assigned = []): self
    {
        $page = CompactPage::fromSource($source);

        return new self($page, ArticleReader::read($path, $page, $assigned));
    }

    public function at(?string $anchor): Place
    {
        $line = $anchor === null ? null : $this->lineWith($anchor);
        $level = 7;
        for ($index = ($line->number ?? 0) - 1; $index >= 0; --$index) {
            $candidate = $this->page->wholePage[$index];
            if ($candidate->heading === null || $candidate->heading->level >= $level) {
                continue;
            }
            $level = $candidate->heading->level;
            if (isset($this->places[$candidate->number])) {
                return $this->places[$candidate->number];
            }
        }

        return new Place($this->article);
    }

    private function lineWith(string $anchor): ?PageLine
    {
        foreach ($this->page->wholePage as $line) {
            if ($line->anchor === $anchor) {
                return $line;
            }
        }
        $id = '/\{\s*#' . preg_quote($anchor, '/') . '\s*\}|\bid="' . preg_quote($anchor, '/') . '"/';
        foreach ($this->page->wholePage as $line) {
            if ($line->matches($id)) {
                return $line;
            }
        }

        return null;
    }
}
