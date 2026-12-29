<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Closure;
use UnexpectedValueException;

/** Match only the bounded examples reported by each configured formula. */
final class MeasurementAbsences
{
    /** @var array<string,true> */
    private array $pending = [];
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
        $this->pending[$group] = true;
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

    public function configured(string $level, string $key): void
    {
        unset($this->pending[$level . ':' . $key]);
    }

    public function subject(string $level, string $canonical): void
    {
        $this->current = $this->samples[$level][$canonical] ?? [];
        unset($this->samples[$level][$canonical]);
    }

    public function missing(string $key): bool
    {
        return isset($this->current[$key]);
    }

    public function finish(): void
    {
        if ($this->pending !== [] || array_filter($this->samples) !== []) {
            throw new UnexpectedValueException('Unmatched computed absence.');
        }
    }
}
