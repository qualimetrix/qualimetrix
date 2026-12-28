<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Closure;

interface PendingImageInterface
{
    /** @param iterable<string> $records */
    public function append(string $section, iterable $records): void;

    /**
     * The validator borrows the sealed session only for this call. Throw on any disagreement.
     *
     * @param Closure(string): string $terminal
     * @param Closure(ImageSessionInterface): void $validate
     * @param Closure(): void $cancel
     */
    public function seal(string $suffix, Closure $terminal, Closure $validate, Closure $cancel): ImageEnvelope;

    /** @param Closure(): void $cancel */
    public function publish(ImageEnvelope $receipt, Closure $cancel): void;

    /** @return 'pending'|'attempting'|'committed' */
    public function publicationState(): string;

    public function discard(): void;
}
