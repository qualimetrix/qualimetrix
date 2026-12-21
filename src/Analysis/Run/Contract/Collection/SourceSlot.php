<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;

/** One invocation's original input position, preserved across dispatch and fallback. */
final readonly class SourceSlot
{
    public function __construct(
        public string $correlation,
        public int $ordinal,
        public AbsolutePath $lexicalPath,
        public RelativePath $publishedPath,
        public ?SourceBinding $binding,
    ) {}

    public function matches(self $other): bool
    {
        return $this->correlation === $other->correlation
            && $this->ordinal === $other->ordinal
            && $this->lexicalPath->equals($other->lexicalPath)
            && $this->publishedPath->equals($other->publishedPath)
            && ($this->binding === null ? $other->binding === null : $this->binding->sameAs($other->binding));
    }
}
