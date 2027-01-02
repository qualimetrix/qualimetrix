<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Owners;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use UnexpectedValueException;

/**
 * @phpstan-type Projection array{owners:array<string,string|bool>, observedNames:list<string>, provisional:bool, marks:Closure(string,string,string):bool}
 */
final class OwnerReader
{
    private int $bytes = 0;

    /**
     * @param Closure(int,int,Closure(list<mixed>,int):void):void $range
     * @param Closure(int):void $checkpoint
     */
    public function __construct(
        private readonly Closure $range,
        private readonly Closure $checkpoint,
        private readonly InstallLimits $limits,
    ) {}

    /**
     * @param list<string> $views
     * @param list<string> $observedNames
     *
     * @return Projection
     */
    public function read(string $view, array $views, array $observedNames): array
    {
        $size = \count($observedNames);
        [$first, $count] = $this->directory($view, $views, $size);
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

    /**
     * @param list<string> $views
     *
     * @return array{int,int}
     */
    private function directory(string $view, array $views, int $size): array
    {
        $selected = null;
        $first = 2 + \count($views) + $size;
        $minimum = 1 + (int) ceil($size / OwnerIndex::CHUNK);
        $this->consume(1, 1 + \count($views), function (array $row, int $i) use ($views, $view, $size, $minimum, &$first, &$selected): void {
            if ($i === 0) {
                if ($row !== ['owners', \count($views), $size]) {
                    throw new UnexpectedValueException('Invalid owner index header.');
                }

                return;
            }
            $count = $row[3] ?? null;
            if (!\is_int($count) || $count < $minimum || $count > $this->limits->maxEntries || $count > \PHP_INT_MAX - $first
                || $row !== ['directory', $views[$i - 1] ?? null, $first, $count]) {
                throw new UnexpectedValueException('Invalid owner directory.');
            }
            if ($row[1] === $view) {
                $selected = [$first, $count];
            }
            $first += $count;
        });

        return $selected ?? throw new UnexpectedValueException('Missing owner block.');
    }

    /** @param Closure(list<mixed>,int):void $accept */
    private function consume(int $first, int $count, Closure $accept): void
    {
        if ($count > $this->limits->maxEntries) {
            throw new UnexpectedValueException('Too many owner records.');
        }
        $position = 0;
        ($this->range)($first, $count, function (array $row, int $length) use ($accept, $count, &$position): void {
            $this->bytes += $length;
            if ($this->bytes > $this->limits->maxBytes) {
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
