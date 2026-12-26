<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Rendering;

use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\ProductIdentity;

/** A link from one page of the documentation to another, or within a page. */
final readonly class PageLink
{
    /** @param RelativePath $page the source path of the target, whether it is part of the manual or of the website only */
    private function __construct(
        public string $authored,
        public RelativePath $page,
        public ?string $anchor,
    ) {}

    /** Null for a link that leaves the documentation. */
    public static function tryFrom(string $authored, RelativePath $from): ?self
    {
        $parts = explode('#', $authored, 2);
        $path = $parts[0];
        $anchor = $parts[1] ?? null;
        $site = ProductIdentity::docsUrl() . '/';

        if ($path === '') {
            return new self($authored, $from, $anchor);
        }
        if (str_starts_with($path, $site)) {
            $path = substr($path, \strlen($site));

            return str_ends_with($path, '.md') ? new self($authored, RelativePath::fromString($path), $anchor) : null;
        }
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $path) === 1) {
            return null;
        }

        $directory = $from->parent();
        $target = $directory === null ? $path : $directory->value() . '/' . $path;

        return new self($authored, RelativePath::fromString($target), $anchor);
    }
}
