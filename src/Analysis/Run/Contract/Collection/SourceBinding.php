<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

/** Comparable samples of a regular source, excluding read-induced atime changes. */
final readonly class SourceBinding
{
    public function __construct(
        public string $canonicalPath,
        public int $device,
        public int $inode,
        public int $size,
        public int $mtime,
        public int $ctime,
    ) {}

    public function sameAs(?self $other): bool
    {
        return $other !== null
            && $this->canonicalPath === $other->canonicalPath
            && $this->device === $other->device
            && $this->inode === $other->inode
            && $this->size === $other->size
            && $this->mtime === $other->mtime
            && $this->ctime === $other->ctime;
    }
}
