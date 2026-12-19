<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Measurement\Contract;

use Closure;
use PhpParser\Node;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;

interface FileMeasurementCollectorInterface
{
    /** @param Closure(string): bool $needsCallableBindings */
    public function forDeclarations(Closure $needsCallableBindings): self;

    public function reset(): void;

    public function measureSource(string $source): void;

    /** @param array<Node> $nodes */
    public function collect(SplFileInfo $file, array $nodes, RelativePath $filePath): CollectionOutput;

    /** @return list<MetricCollectorInterface> */
    public function getCollectors(): array;

    /** @return list<DerivedCollectorInterface> */
    public function getDerivedCollectors(): array;
}
