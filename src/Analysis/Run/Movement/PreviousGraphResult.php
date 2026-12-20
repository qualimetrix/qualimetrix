<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Movement;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementStatus;
use Qualimetrix\Core\Path\RelativePath;

/** A missing graph without a failure proves that the selected delta was empty. */
final readonly class PreviousGraphResult
{
    /** @param array<string, RelativePath|false|null> $changed */
    public function __construct(
        public ?DependencyGraphInterface $graph,
        public array $changed,
        public ?MovementStatus $failure,
    ) {}
}
