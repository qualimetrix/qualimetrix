<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup;

use Closure;

final class Preview
{
    /** @var list<string|array<string,mixed>> */
    private array $items = [];
    private int $total = 0;

    /** @param Closure(int):void $checkpoint */
    public function __construct(private readonly int $limit, private readonly Closure $checkpoint) {}

    /** @param string|array<string,mixed> $item */
    public function add(string|array $item): void
    {
        if (++$this->total <= $this->limit) {
            ($this->checkpoint)(1024 + 32 * $this->total);
            $this->items[] = $item;
        }
    }

    /** @return array{items:list<string|array<string,mixed>>,total:int,omitted:int} */
    public function result(): array
    {
        return ['items' => $this->items, 'total' => $this->total, 'omitted' => $this->total - \count($this->items)];
    }
}
