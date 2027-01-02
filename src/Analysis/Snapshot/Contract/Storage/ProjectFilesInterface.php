<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Closure;

/**
 * Project-local physical storage, bound to one checked directory.
 *
 * Confirmed image damage throws UnexpectedValueException. Operational failures throw RuntimeException.
 *
 * @phpstan-type Descriptor array{suffix:string, terminal:?string, device:int, inode:int}
 */
interface ProjectFilesInterface
{
    public function projectKey(): string;

    public function beginImage(): PendingImageInterface;

    /** @return Closure(string): ImageSessionInterface Open once with the expected build after releasing the catalog lock. */
    public function hold(string $id): Closure;

    /**
     * Fixed questions trust the indexes verified at publication. QMX never edits a
     * published file in place; an external write can change even an active batch.
     *
     * @return Closure(string): ImageSessionInterface Open once without checking the payload digest.
     */
    public function holdForQuery(string $id): Closure;

    /** @return array{Closure(string): ImageSessionInterface, Closure(string): ImageSessionInterface} */
    public function holdPair(string $left, string $right): array;

    /** @return array{string, Closure(string): ImageSessionInterface}|'missing'|'incompatible' ID and held image, or a selection miss. */
    public function latest(string $scope, string $build): array|string;

    /** @return array<int, Descriptor> Ascending order. A null terminal cannot authorize removal. */
    public function inventory(): array;

    /**
     * @param array<int, Descriptor> $entries Selected inventory rows, keyed by publication order.
     *
     * @return int Number removed after rechecking identity and terminal.
     */
    public function remove(array $entries): int;

    /** @return array{removed:int, skipped:int} */
    public function sweepTemporary(int $now): array;
}
