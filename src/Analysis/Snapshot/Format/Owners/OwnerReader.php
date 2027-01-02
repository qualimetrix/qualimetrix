<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Owners;

use Closure;
use UnexpectedValueException;

/**
 * @phpstan-type Projection array{owners:array<string,string|bool>, observedNames:list<string>, provisional:bool, marks:Closure(string,string,string):bool}
 */
final class OwnerReader
{
    private int $bytes = 0;
    private int $remaining;

    /**
     * @param Closure(int,int,Closure(list<mixed>,int):void):void $range
     * @param Closure(int):void $checkpoint
     */
    public function __construct(
        private readonly Closure $range,
        private readonly Closure $checkpoint,
        private readonly int $maxEntries,
        private readonly int $maxBytes,
    ) {}

    /**
     * @param list<string> $views
     * @param list<string> $observedNames
     *
     * @return Projection
     */
    public function read(string $view, array $views, array $observedNames): array
    {
        $this->bytes = 0;
        $this->remaining = $this->maxEntries;
        $size = \count($observedNames);
        $directory = new ViewDirectory($views, $size, $view, $this->maxEntries);
        $this->consume(1, \count($views) + 1, $directory->accept(...));
        [$first, $count] = $directory->selected();
        if ($size > 0) {
            $this->consume(2 + \count($views), $size, static function (array $row, int $i) use ($observedNames): void {
                if ($row !== ['name', $observedNames[$i]]) {
                    throw new UnexpectedValueException('Owner names contradict the graph.');
                }
            });
        }
        $block = new OwnerBlock($view, $observedNames, $count, $this->checkpoint);
        $this->consume($first, $count, $block->accept(...));

        return $block->projection();
    }

    /** @param Closure(list<mixed>,int):void $accept */
    private function consume(int $first, int $count, Closure $accept): void
    {
        if ($count > $this->remaining) {
            throw new UnexpectedValueException('Too many owner records.');
        }
        $this->remaining -= $count;
        $position = 0;
        ($this->range)($first, $count, function (array $row, int $length) use ($accept, $count, &$position): void {
            $this->bytes += $length;
            if ($this->bytes > $this->maxBytes) {
                throw new UnexpectedValueException('Owner projection exceeds its byte limit.');
            }
            if ($position >= $count) {
                throw new UnexpectedValueException('Surplus owner record.');
            }
            $accept($row, $position++);
        });
        if ($position !== $count) {
            throw new UnexpectedValueException('Incomplete owner range.');
        }
    }
}
