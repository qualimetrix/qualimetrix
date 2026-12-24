<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Reach;

/** A boundary needs a single owner; an interior can admit several. */
final readonly class RoutePosition
{
    public function __construct(
        public ?string $source,
        public ?string $target,
        private int $owners,
        private int $inside,
    ) {}

    public function interior(): bool
    {
        return $this->inside === $this->owners;
    }

    public function terminal(): self
    {
        return new self(null, $this->target, $this->owners, 0);
    }

    public function exitTo(self $next): ?string
    {
        return $this->owners === 1 && $next->interior() ? $this->source : null;
    }

    public function entryFrom(self $previous): ?string
    {
        return $this->owners === 1 && $previous->interior() ? $this->target : null;
    }

    /** Called after ruling out all three proven transitions. */
    public function possibleStepTo(self $next): bool
    {
        return ($this->source !== null && $next->inside > 0)
            || ($this->inside > 0 && ($next->inside > 0 || $next->target !== null));
    }
}
