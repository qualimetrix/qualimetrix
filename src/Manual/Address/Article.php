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

    /** @return list<Article> this one and every article inside it */
    public function flattened(): array
    {
        return array_merge([$this], ...array_map(static fn(self $article): array => $article->flattened(), $this->nested));
    }
}
