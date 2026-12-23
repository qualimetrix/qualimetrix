<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

/**
 * Project-local physical storage, bound to one checked directory.
 *
 * @phpstan-type Input array{string, iterable<string>}
 * @phpstan-type Descriptor array{suffix:string, terminal:?string, device:int, inode:int}
 */
interface ProjectFilesInterface
{
    public function projectKey(): string;

    public function begin(): PendingFileInterface;

    /** @return array{string, iterable<string>} Filename suffix and complete lines, including LF. */
    public function read(string $id): array;

    /** @return array{string, Input}|'missing'|'incompatible' ID and held input, or a selection miss. */
    public function latest(string $scope, string $build): array|string;

    /** @return array{Input, Input} Both handles acquired under one lock. */
    public function readPair(string $left, string $right): array;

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
