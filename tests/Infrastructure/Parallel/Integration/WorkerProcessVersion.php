<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Parallel\Integration;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;

/** Report where version matching ran, or fail a task after parsing. */
final readonly class WorkerProcessVersion implements SourceVersionInterface
{
    public function __construct(private bool $fail = false) {}

    public function matches(string $bytes): bool
    {
        if ($this->fail) {
            throw new LogicException('Version check failed in worker');
        }

        return \defined('AMP_WORKER');
    }

    public function key(): string
    {
        return (string) getmypid();
    }
}
