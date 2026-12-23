<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

/** Project-local physical storage, bound to one checked directory. */
interface ProjectFilesInterface
{
    public function projectKey(): string;

    public function begin(): PendingFileInterface;

    /** @return array{string, iterable<string>} Filename suffix and complete lines, including LF. */
    public function read(string $id): array;
}
