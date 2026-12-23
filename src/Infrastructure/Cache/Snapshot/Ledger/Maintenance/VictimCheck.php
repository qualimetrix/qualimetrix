<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;

/** Check references without reordering victims or applying retention policy. */
final class VictimCheck
{
    /** @var array<int, string> */
    private array $automatic = [];
    /** @var array<string, int> */
    private array $remaining = [];

    public function __construct(private readonly WorkHeader $work) {}

    public function verify(PublicationWork $decision): void
    {
        foreach ($decision->files as [$key, $order]) {
            $this->file($key, $order);
        }
        foreach ($decision->directories as $key) {
            $this->directory($key);
        }
    }

    public function project(string $project, ?int $inode): void
    {
        if ($inode !== null) {
            $this->remaining[$project] = 0;
        }
        // Later keys in canonical order cannot supply a missing binding.
        if (strcmp($project, $this->work->publisher) >= 0) {
            $this->requirePublisher();
        }
    }

    public function requirePublisher(): void
    {
        if (!isset($this->remaining[$this->work->publisher])) {
            throw new InvalidLedger();
        }
    }

    public function requirePublication(int $lastOrder): void
    {
        if ($this->work->phase !== 'before' && $lastOrder !== $this->work->order) {
            throw new InvalidLedger();
        }
    }

    public function hold(string $project): void
    {
        // A directory hold does not protect its older automatic records.
        unset($this->remaining[$project]);
    }

    public function record(string $project, int $order, string $category): void
    {
        if ($order === $this->work->order && ($this->work->phase === 'before' || $project !== $this->work->publisher)) {
            throw new InvalidLedger();
        }
        ++$this->remaining[$project];
        if ($category === 'automatic' && $order !== $this->work->order) {
            $this->automatic[$order] = $project;
        }
    }

    /** @return array{string, int} */
    public function file(mixed $project, mixed $order): array
    {
        if (!\is_int($order) || !\is_string($project) || ($this->automatic[$order] ?? null) !== $project) {
            throw new InvalidLedger();
        }
        unset($this->automatic[$order]);
        if (isset($this->remaining[$project])) {
            --$this->remaining[$project];
        }

        return [$project, $order];
    }

    public function directory(mixed $project): string
    {
        if (!\is_string($project) || $project === $this->work->publisher || ($this->remaining[$project] ?? null) !== 0) {
            throw new InvalidLedger();
        }
        unset($this->remaining[$project]);

        return $project;
    }
}
