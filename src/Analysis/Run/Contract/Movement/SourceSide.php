<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Movement;

use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Core\Path\RelativePath;

final readonly class SourceSide
{
    public function __construct(
        public RelativePath $path,
        public ?SourceVersionInterface $version,
        public bool $regular,
    ) {}
}
