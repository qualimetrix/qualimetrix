<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration;

use Qualimetrix\Infrastructure\Composer\Comparison\ComparedInstall;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;

/** One ordinary interval. Repeated reads must agree, but never serve as a cache. */
final class DeclarationJournal
{
    private readonly object $anchor;
    private readonly ?int $comparisonGeneration;
    private readonly bool $configured;
    private bool $valid;
    private bool $reading = false;

    /** @var list<bool|DeclarationRead> */
    private array $events = [];

    /** @var array<string, DeclarationRead> */
    private array $requests = [];

    /** @var array<string, DeclarationRead> */
    private array $sources = [];

    public function __construct(
        private readonly ComposerAutoloadMap $map,
        private readonly ?ComparedInstall $comparison,
        private readonly int $limit,
    ) {
        $this->anchor = $map->anchor;
        $this->configured = $map->isConfigured();
        $this->comparisonGeneration = $comparison?->generation;
        $this->valid = $comparison?->active() !== true;
    }

    public function enter(): bool
    {
        if ($this->reading || \count($this->events) >= $this->limit || !$this->current()) {
            $this->invalidate();

            return false;
        }

        $this->reading = true;

        return true;
    }

    public function leave(): void
    {
        $this->reading = false;
    }

    public function invalidate(): void
    {
        $this->valid = false;
        $this->events = $this->requests = $this->sources = [];
    }

    public function current(): bool
    {
        if ($this->map->anchor !== $this->anchor
            || $this->comparison?->generation !== $this->comparisonGeneration
            || $this->comparison?->active() === true
            || $this->map->isConfigured() !== $this->configured
        ) {
            $this->invalidate();
        }

        return $this->valid;
    }

    public function recordConfiguration(): void
    {
        if ($this->enter()) {
            $this->events[] = $this->configured;
            $this->leave();
        }
    }

    public function record(DeclarationRead $event): void
    {
        if (!$this->reading || !$this->valid || !$this->consistent($event)) {
            $this->invalidate();

            return;
        }
        $this->events[] = $event;
    }

    private function consistent(DeclarationRead $event): bool
    {
        $previous = $this->requests[$event->request] ??= $event;
        if ($event->path !== null) {
            $source = $this->sources[$event->path] ??= $event;
            if ($source->digest !== $event->digest || $source->length !== $event->length) {
                return false;
            }
        }

        return $previous === $event || $previous->agreesWith($event);
    }

    /** @return array{configured: bool, events: list<bool|DeclarationRead>}|null */
    public function seal(): ?array
    {
        $result = !$this->reading && $this->current() ? ['configured' => $this->configured, 'events' => $this->events] : null;
        $this->invalidate();

        return $result;
    }
}
