<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Parallel;

use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;

final readonly class WorkerRequest
{
    public const int START_DEADLINE_SECONDS = 10;

    public function __construct(
        public int $count,
        public ?string $source = null,
        public CollectionMode $mode = CollectionMode::Full,
    ) {}

    public function explicit(): bool
    {
        return $this->source !== null;
    }

    public function describe(): string
    {
        return $this->source ?? 'automatic worker detection';
    }
}
