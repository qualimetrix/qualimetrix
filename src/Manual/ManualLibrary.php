<?php

declare(strict_types=1);

namespace Qualimetrix\Manual;

use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\ProductIdentity;

/** The English texts of the manual as files. Works inside a PHAR, where `realpath()` does not. */
final readonly class ManualLibrary
{
    private const string INDEX = 'llms.txt';

    public string $directory;

    public function __construct(string $directory)
    {
        $this->directory = rtrim($directory, '/\\');
    }

    /**
     * The pages the index links to, in its order. The index names every page, so
     * a file missing from a damaged installation is refused when it is read
     * instead of passing for a rule that does not exist.
     *
     * @return list<RelativePath>
     */
    public function pages(): array
    {
        preg_match_all('~\]\(' . preg_quote(ProductIdentity::docsUrl(), '~') . '/([^)\s#]+\.md)~', $this->index(), $matches);

        return array_map(RelativePath::fromString(...), array_values(array_unique($matches[1])));
    }

    public function source(RelativePath $page): string
    {
        return $this->read($page->value());
    }

    /** The map of the whole documentation, published on the website as written. */
    public function index(): string
    {
        return $this->read(self::INDEX);
    }

    private function read(string $path): string
    {
        $content = @file_get_contents($this->directory . '/' . $path);
        if ($content === false) {
            throw ManualUnavailable::in($this->directory, \sprintf('"%s" is missing or not readable', $path));
        }

        return $content;
    }
}
