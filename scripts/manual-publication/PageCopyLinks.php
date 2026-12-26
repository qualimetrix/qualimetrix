<?php

declare(strict_types=1);

namespace Qualimetrix\ManualPublication;

use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Manual\Rendering\LinkTarget;
use Qualimetrix\Manual\Rendering\PageLink;

/**
 * Links in the page copies of the website: absolute, to the copy of the target
 * where it has one and to its HTML page otherwise.
 */
final class PageCopyLinks implements LinkTarget
{
    /** @var array<string, true> */
    private array $dead = [];

    /**
     * @param list<string> $pages pages with a copy
     * @param list<string> $htmlOnlyPages pages of the site without a copy
     */
    public function __construct(
        private readonly array $pages,
        private readonly array $htmlOnlyPages,
    ) {}

    public function addressOf(PageLink $link): string
    {
        $path = $link->page->value();
        $isPage = str_ends_with($path, '.md');
        $hasCopy = \in_array($path, $this->pages, true);
        $isAbsolute = str_starts_with($link->authored, ProductIdentity::docsUrl());
        if ($isPage && !$hasCopy && ($isAbsolute || !\in_array($path, $this->htmlOnlyPages, true))) {
            $this->dead[$path] = true;
        }
        if ($isAbsolute || str_starts_with($link->authored, '#')) {
            return $link->authored;
        }

        $address = $isPage && !$hasCopy ? ltrim((string) preg_replace('~(^|/)index\.md$|\.md$~', '/', $path), '/') : $path;

        return ProductIdentity::docsUrl() . '/' . $address . ($link->anchor === null ? '' : '#' . $link->anchor);
    }

    public function usesAnchors(): bool
    {
        return true;
    }

    /** @return list<string> targets met so far that the site does not have */
    public function dead(): array
    {
        return array_keys($this->dead);
    }
}
