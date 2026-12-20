<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Diff\Record;

final readonly class DiffSide
{
    public function __construct(
        public string $path,
        public string $mode,
        public ?string $id,
    ) {}
}
