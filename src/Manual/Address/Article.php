<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Address;

use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Manual\Contract\ManualAddress;
use Qualimetrix\Manual\Page\PageLine;

/** The text below a heading that has an address. Articles inside it are listed, not included. */
final readonly class Article
{
    /**
     * @param non-empty-list<ManualAddress> $addresses
     * @param list<PageLine> $wholeText with the articles inside
     * @param list<Article> $nested
     */
    public function __construct(
        public array $addresses,
        public RelativePath $page,
        public Section $text,
        public array $wholeText,
        public array $nested,
    ) {}

    /** The section of that name as an article of its own, with the articles that lie inside it. */
    public function part(string $sectionName): ?self
    {
        $section = $this->text->named($sectionName);
        $begin = $section === null ? false : array_search($section->introduction[0], $this->wholeText, true);
        if ($section === null || $begin === false) {
            return null;
        }
        $lines = \array_slice($this->wholeText, $begin, PageLine::endOfHeading($this->wholeText, $begin, \count($this->wholeText)) - $begin);
        $nested = array_filter($this->nested, static fn(self $article): bool => \in_array($article->wholeText[0], $lines, true));

        return new self($this->addresses, $this->page, $section, $lines, array_values($nested));
    }

    /** @return list<Article> this one and every article inside it */
    public function flattened(): array
    {
        return array_merge([$this], ...array_map(static fn(self $article): array => $article->flattened(), $this->nested));
    }
}
