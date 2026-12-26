<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Rendering;

use InvalidArgumentException;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Manual\Page\MalformedPage;

/** A link from one page of the documentation to another, or within a page. */
final readonly class PageLink
{
    /** @param RelativePath $page the source path of the target, whether it is part of the manual or of the website only */
    private function __construct(
        public string $authored,
        public RelativePath $page,
        public ?string $anchor,
    ) {}

    /**
     * Null for a link that leaves the documentation.
     *
     * @throws MalformedPage when a relative link does not stay inside it
     */
    public static function tryFrom(string $authored, RelativePath $from): ?self
    {
        $parts = explode('#', $authored, 2);
        $path = $parts[0];
        $anchor = $parts[1] ?? null;
        $site = ProductIdentity::docsUrl() . '/';

        if ($path === '') {
            return new self($authored, $from, $anchor);
        }
        if (str_starts_with($path, $site) && str_ends_with($path, '.md')) {
            return new self($authored, self::inside(substr($path, \strlen($site)), $authored), $anchor);
        }
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $path) === 1) {
            return null;
        }

        $directory = $from->parent();
        $prefix = $directory === null || str_starts_with($path, '/') ? '' : $directory->value() . '/';

        return new self($authored, self::inside($prefix . $path, $authored), $anchor);
    }

    private static function inside(string $path, string $authored): RelativePath
    {
        try {
            return RelativePath::fromString($path);
        } catch (InvalidArgumentException) {
            throw MalformedPage::link($authored);
        }
    }
}
