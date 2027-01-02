<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Owners;

use Closure;
use Generator;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Query\Views\CycleMarks;
use Qualimetrix\Analysis\Snapshot\Query\Views\ViewQuery;
use UnexpectedValueException;

/** @phpstan-import-type AssignmentRow from AssignmentRead */
final class OwnerIndex
{
    public const int CHUNK = 8192;

    /** @var array<string,array<string,int>> */
    private array $layers = [];
    /** @var array<string,string> */
    private array $codes = [];
    /** @var list<string> */
    private array $names = [];

    /** @param Closure(int):void $checkpoint */
    public function __construct(private readonly Closure $checkpoint) {}

    /** @param AssignmentRow $row */
    public function observe(array $row): void
    {
        $view = $row['viewName'];
        $bytes = \strlen($this->codes[$view] ?? '');
        ($this->checkpoint)(4096 + $bytes + 160 * \count($this->codes) + 32 * \count($this->names) + 80 * \count($this->layers[$view] ?? []));
        $this->checkName(intdiv($bytes, 4), $row['observedName']);
        $this->layers[$view] ??= [];
        $owner = ViewQuery::owner($row);
        $code = \is_string($owner)
            ? ($this->layers[$view][$owner] ??= 2 + \count($this->layers[$view]))
            : (int) $owner;
        $this->codes[$view] ??= '';
        $this->codes[$view] .= pack('N', $code);
    }

    private function checkName(int $position, string $name): void
    {
        if ($position === \count($this->names)) {
            $this->names[] = $name;
        } elseif (($this->names[$position] ?? null) !== $name) {
            throw new UnexpectedValueException('Inconsistent owner order.');
        }
    }

    /**
     * @param list<string> $views
     * @param list<string> $names
     * @param Closure(string):array{layers:list<string>,provisional:bool,...} $metadata
     * @param Closure(string):array<string,mixed> $policy
     *
     * @return Generator<int,list<mixed>>
     */
    public function rows(array $views, array $names, Closure $metadata, Closure $policy): Generator
    {
        ($this->checkpoint)(4096 + 32 * (\count($this->codes) + \count($this->names)));
        if ($this->codes !== [] && (array_keys($this->codes) !== $views || $this->names !== $names)) {
            throw new UnexpectedValueException('Inconsistent assignment population.');
        }
        $size = \count($names);
        yield ['owners', \count($views), $size];
        $first = 2 + \count($views) + $size;
        foreach ($views as $view) {
            $this->complete($metadata($view)['layers'], $view, $size);
            $count = 1 + \count($this->layers[$view]) + 3 * iterator_count(CycleMarks::directions($policy($view))) + (int) ceil($size / self::CHUNK);
            yield ['directory', $view, $first, $count];
            $first += $count;
        }
        foreach ($names as $name) {
            ($this->checkpoint)(0);
            yield ['name', $name];
        }
        foreach ($views as $view) {
            foreach ($this->block($view, $metadata($view), $policy($view)) as $row) {
                yield $row;
            }
        }
    }

    /** @param list<string> $declared */
    private function complete(array $declared, string $view, int $size): void
    {
        ($this->checkpoint)(2048 + 160 * \count($this->layers));
        $this->codes[$view] ??= '';
        $this->layers[$view] ??= [];
        if (\strlen($this->codes[$view]) !== 4 * $size) {
            throw new UnexpectedValueException('Incomplete assignment population.');
        }
        foreach ($declared as $name) {
            ($this->checkpoint)(1024 + 80 * \count($this->layers[$view]));
            $this->layers[$view][$name] ??= 2 + \count($this->layers[$view]);
        }
        if (\count($declared) !== \count($this->layers[$view])) {
            throw new UnexpectedValueException('Unknown assigned layer.');
        }
    }

    /**
     * @param array{provisional:bool,...} $metadata
     * @param array<string,mixed> $policy
     *
     * @return iterable<list<mixed>>
     */
    private function block(string $view, array $metadata, array $policy): iterable
    {
        yield ['view', $view, $metadata['provisional'], \count($this->layers[$view])];
        foreach ($this->layers[$view] as $layer => $code) {
            ($this->checkpoint)(0);
            yield ['layer', $code, (string) $layer];
        }
        // Exact policy endpoints can refer to an instance without a current witness.
        foreach (CycleMarks::directions($policy) as [$source, $target, $relations]) {
            ($this->checkpoint)(0);
            yield ['from', $source];
            yield ['to', $target];
            yield ['relations', $relations];
        }
        $codes = $this->codes[$view];
        for ($offset = 0; $offset < \strlen($codes); $offset += 4 * self::CHUNK) {
            ($this->checkpoint)(131072);
            yield ['codes', intdiv($offset, 4), base64_encode(substr($codes, $offset, 4 * self::CHUNK))];
        }
    }

    /**
     * @param Generator<int,list<mixed>> $expected
     * @param iterable<list<mixed>> $stored
     */
    public static function verify(Generator $expected, iterable $stored): void
    {
        foreach ($stored as $row) {
            if ($row !== $expected->current()) {
                throw new UnexpectedValueException('Owner projection contradicts assignments.');
            }
            $expected->next();
        }
        if ($expected->valid()) {
            throw new UnexpectedValueException('Incomplete owner projection.');
        }
    }
}
