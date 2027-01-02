<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Closure;
use UnexpectedValueException;

/** Reconcile per-formula counts and bounded examples without indexing all values. */
final class MeasurementAbsences
{
    /** @var array<string,array{int,int}> */
    private array $pending = [];
    /** @var array<int,array{string,int,int}> Level and both reported counts by definition. */
    private array $totals = [];
    /** @var array<int,int> */
    private array $present = [];
    /** @var array<string,int> */
    private array $population = [];
    /** @var array<string,array<string,array<string,true>>> */
    private array $samples = [];
    /** @var array<string,true> */
    private array $current = [];
    private string $level;
    private string $key;
    private int $remaining = 0;
    private bool $expectsKeys = false;
    private string $lastKey = '';
    private string $last = '';

    /** @param Closure(int):void $checkpoint */
    public function __construct(private readonly Closure $checkpoint) {}

    public function begin(string $level, string $key, int $missing, int $empty): void
    {
        $this->endGroup();
        ($this->checkpoint)(1024 + \strlen($key) + 128 * \count($this->pending));
        $group = $level . ':' . $key;
        if (isset($this->pending[$group])) {
            throw new UnexpectedValueException('Duplicate computed absence.');
        }
        $this->pending[$group] = [$missing, $empty];
        $this->level = $level;
        $this->key = $key;
        $this->remaining = $missing >= 3 || $empty >= 3 ? 3 : min(3, $missing + $empty);
        $this->expectsKeys = $missing > 0;
        $this->lastKey = '';
        $this->last = '';
    }

    public function missingKey(string $key): void
    {
        if (!$this->expectsKeys || $this->last !== '' || strcmp($key, $this->lastKey) <= 0) {
            throw new UnexpectedValueException('Invalid computed absence key.');
        }
        $this->lastKey = $key;
    }

    public function endGroup(): void
    {
        if ($this->remaining !== 0 || ($this->expectsKeys && $this->lastKey === '')) {
            throw new UnexpectedValueException('Incomplete computed absence.');
        }
    }

    public function sample(string $subject): void
    {
        if ($this->remaining === 0 || strcmp($subject, $this->last) <= 0) {
            throw new UnexpectedValueException('Invalid computed absence sample.');
        }
        ($this->checkpoint)(1024 + 128 * (\count($this->samples[$this->level] ?? []) + \count($this->samples[$this->level][$subject] ?? [])));
        --$this->remaining;
        $this->last = $subject;
        $this->samples[$this->level][$subject][$this->key] = true;
    }

    public function configured(int $definition, string $level, string $key): void
    {
        $group = $level . ':' . $key;
        ($this->checkpoint)(1024 + 256 * \count($this->totals));
        [$missing, $empty] = $this->pending[$group] ?? [0, 0];
        $this->totals[$definition] = [$level, $missing, $empty];
        $this->present[$definition] = 0;
        unset($this->pending[$group]);
    }

    public function subject(string $level, string $canonical): void
    {
        $this->population[$level] = ($this->population[$level] ?? 0) + 1;
        $this->current = $this->samples[$level][$canonical] ?? [];
        unset($this->samples[$level][$canonical]);
    }

    public function value(int $definition, string $key): void
    {
        if (isset($this->current[$key])) {
            throw new UnexpectedValueException('Value contradicts computed absence.');
        }
        if (isset($this->present[$definition])) {
            ++$this->present[$definition];
        }
    }

    public function checkGroups(): void
    {
        if ($this->pending !== [] || array_filter($this->samples) !== []) {
            throw new UnexpectedValueException('Unmatched computed absence.');
        }
    }

    /** @param array<string,int> $neighbors Declaration sites outside a point lookup. */
    public function checkClasses(array $neighbors): void
    {
        foreach ($this->pending as $group => $_) {
            if (str_starts_with($group, 'class:')) {
                throw new UnexpectedValueException('Unmatched class formula.');
            }
        }
        foreach ($this->samples['class'] ?? [] as $subject => $_) {
            if (!isset($neighbors[$subject])) {
                throw new UnexpectedValueException('Unmatched class absence sample.');
            }
        }
    }

    public function reconcile(int $definition): void
    {
        if (!isset($this->totals[$definition])) {
            return;
        }
        [$level, $missing, $empty] = $this->totals[$definition];
        // Adding the two untrusted counts may overflow.
        $available = ($this->population[$level] ?? 0) - $this->present[$definition];
        if ($missing > $available || $empty !== $available - $missing) {
            throw new UnexpectedValueException('Impossible computed absence count.');
        }
    }

    public function finish(): void
    {
        $this->checkGroups();
        foreach ($this->totals as $definition => $_) {
            $this->reconcile($definition);
        }
    }
}
