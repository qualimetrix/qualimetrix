<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration\Observation;

use stdClass;
use Throwable;

/** One ordinary interval. Repeated reads must agree, but never serve as a cache. */
final class DeclarationJournal
{
    public readonly object $identity;
    private bool $valid;
    private bool $reading = false;

    /** @var list<bool|DeclarationRead> */
    private array $events = [];

    /** @var list<bool|string> */
    private array $referenceDemands = [];

    /** @var array<string, DeclarationRead> */
    private array $requests = [];

    /** @var array<string, DeclarationRead> */
    private array $sources = [];

    public function __construct(private readonly DeclarationInterval $interval, private readonly int $limit)
    {
        $this->identity = new stdClass();
        $this->valid = $interval->current();
    }

    public function enter(): bool
    {
        if ($this->reading || !$this->current() || !$this->fits(1)) {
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
        $this->interval->release();
        $this->referenceDemands = [];
        $this->events = $this->requests = $this->sources = [];
    }

    public function current(): bool
    {
        if (!$this->interval->current()) {
            $this->invalidate();
        }

        return $this->valid;
    }

    public function recordConfiguration(): void
    {
        if ($this->enter() && $this->interval->inputs?->proof->budget->reserve(1, 0) !== false) {
            $this->events[] = $this->interval->configured;
            $this->leave();
        } else {
            $this->invalidate();
        }
    }

    public function record(DeclarationRead $event): void
    {
        if (!$this->reading || !$this->valid
            || ($this->interval->inputs !== null && !$event->fits($this->interval->inputs->proof->budget))
            || !$this->consistent($event)
        ) {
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

    private function fits(int $cost): bool
    {
        if ($this->limit - \count($this->events) - \count($this->referenceDemands) >= $cost) {
            return true;
        }
        $this->interval->inputs?->proof->budget->exhaust();

        return false;
    }

    public function requireAvailable(int $cost = 0): void
    {
        if ($this->reading || !$this->current() || !$this->fits($cost)) {
            $this->invalidate();

            throw new DeclarationObservationUnavailable();
        }
    }

    public function referenceConfigured(): bool
    {
        $this->requireAvailable(1);
        $this->interval->inputs?->proof->budget->require(1, 0);
        $this->referenceDemands[] = $this->interval->configured;

        return $this->interval->configured;
    }

    public function referenceRead(string $request): DeclarationRead
    {
        $known = $this->requests[$request] ?? null;
        $this->requireAvailable($known === null ? 2 : 1);
        $this->interval->inputs?->proof->budget->require(1, \strlen($request));
        $this->referenceDemands[] = $request;
        if ($known !== null) {
            return $known;
        }

        if ($this->interval->inputs === null) {
            $this->interval->owner()->supertypesOf($request);
        } else {
            $this->additional($request);
        }
        $this->requireAvailable();

        return $this->requests[$request] ?? throw new DeclarationObservationUnavailable();
    }

    private function additional(string $request): void
    {
        $this->reading = true;
        try {
            $this->record($this->interval->additional($request));
        } catch (Throwable $failure) {
            $this->invalidate();

            throw $failure;
        } finally {
            $this->leave();
        }
    }

    /** @return array{configured: bool, events: list<bool|DeclarationRead>, referenceDemands: list<bool|string>}|null */
    public function seal(): ?array
    {
        $result = !$this->reading && $this->current() ? [
            'configured' => $this->interval->configured,
            'events' => $this->events,
            'referenceDemands' => $this->referenceDemands,
        ] : null;
        $this->invalidate();

        return $result;
    }
}
