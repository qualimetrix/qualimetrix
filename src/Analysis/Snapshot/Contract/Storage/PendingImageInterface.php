<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Closure;

interface PendingImageInterface
{
    /** Reserve headroom for the next allocation during a post-analysis transfer. */
    public function checkpoint(int $bytes): void;

    /** @param iterable<string> $records */
    public function append(string $section, iterable $records): void;

    /**
     * Append contiguous IDs or strictly increasing subject/definition pairs across batches.
     *
     * @param 'definitions'|'subjects'|'values' $relation
     * @param iterable<array{int,string,string,string}|array{int,string,string,?int,string}|array{int,int,int,int|float|null,?string,int}> $rows
     */
    public function appendMeasurements(string $relation, iterable $rows): void;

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
