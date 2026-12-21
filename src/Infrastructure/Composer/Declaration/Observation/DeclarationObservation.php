<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration\Observation;

use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Infrastructure\Composer\Comparison\ComparedInstall;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use WeakReference;

/** Private to one reader. Only the reader can attest to the bytes it actually parsed. */
final class DeclarationObservation
{
    /** @var WeakReference<ExternalSupertypeSourceInterface> */
    private readonly WeakReference $reader;

    /** @var WeakReference<ComposerAutoloadMap> */
    private readonly WeakReference $map;

    /** @var WeakReference<ComparedInstall>|null */
    private readonly ?WeakReference $comparison;

    private ?DeclarationJournal $journal = null;
    private int $lookupDepth = 0;

    private function __clone() {}

    public function __construct(ExternalSupertypeSourceInterface $reader, ComposerAutoloadMap $map, ?ComparedInstall $comparison)
    {
        $this->reader = WeakReference::create($reader);
        $this->map = WeakReference::create($map);
        $this->comparison = $comparison === null ? null : WeakReference::create($comparison);
    }

    public function open(int $limit): ?object
    {
        if ($this->journal !== null || $this->lookupDepth !== 0) {
            throw new LogicException('Declaration observation requires an idle reader.');
        }
        if ($limit < 1) {
            return null;
        }
        if ($this->reader->get() === null || ($this->comparison !== null && $this->comparison->get() === null)) {
            throw new DeclarationObservationUnavailable();
        }
        $this->journal = new DeclarationJournal($this->map, $this->comparison, $limit, $this->reader);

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
