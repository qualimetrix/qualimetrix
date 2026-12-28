<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Closure;

interface ImageFilesInterface extends ProjectFilesInterface
{
    public function beginImage(): PendingImageInterface;

    /** @return Closure(string): ImageSessionInterface Open once with the expected build after releasing the catalog lock. */
    public function hold(string $id): Closure;

    /** @return array{Closure(string): ImageSessionInterface, Closure(string): ImageSessionInterface} */
    public function holdPair(string $left, string $right): array;
}
