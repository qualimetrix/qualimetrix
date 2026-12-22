<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration\Observation;

use LogicException;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;
use WeakReference;

/** Private to one reader. Only the reader can attest to the bytes it actually parsed. */
final class DeclarationObservation
{
    private ?DeclarationJournal $journal = null;
    private int $lookupDepth = 0;

    private function __clone() {}

    public function __construct(private readonly DeclarationOrigin $origin) {}

    public function open(int $limit, ?InstallInputs $inputs = null): ?object
    {
        if ($this->journal !== null || $this->lookupDepth !== 0) {
            throw new LogicException('Declaration observation requires an idle reader.');
        }
        if ($limit < 1) {
            return null;
        }
        $interval = $this->origin->interval($inputs);
        $this->journal = new DeclarationJournal($interval, $limit);

        return $this->journal->identity;
    }

    public function owns(object $identity): bool
    {
        return $this->journal?->identity === $identity;
    }

    public function referenceSource(): ReferenceDeclarations
    {
        return new ReferenceDeclarations(WeakReference::create($this->journal ?? throw new DeclarationObservationUnavailable()));
    }

    /** @return array{configured: bool, events: list<bool|DeclarationRead>, referenceDemands: list<bool|string>}|null */
    public function finish(): ?array
    {
        $result = $this->journal?->seal();
        $this->journal = null;

        return $result;
    }

    public function discard(): void
    {
        $this->invalidate();
        $this->journal = null;
    }

    public function configurationQuestion(): void
    {
        $this->journal?->recordConfiguration();
    }

    public function enter(): void
    {
        ++$this->lookupDepth;
        $this->journal?->enter();
    }

    public function leave(): void
    {
        $this->journal?->leave();
        --$this->lookupDepth;
    }

    public function invalidate(): void
    {
        $this->journal?->invalidate();
    }

    public function recording(): bool
    {
        return $this->journal?->current() === true;
    }

    public function record(DeclarationRead $read): void
    {
        $this->journal?->record($read);
    }
}
