<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration\Observation;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Observation\DeclarationAttemptsInterface;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;
use WeakReference;

/** One preparation call. Trace arguments may retain this controller after a failed attempt. */
final class DeclarationAttempts implements DeclarationAttemptsInterface
{
    private ?object $identity = null;
    private bool $started = false;
    public private(set) int $retries = 0;

    private function __clone() {}

    /**
     * @param WeakReference<DeclarationObservation> $slot
     * @param WeakReference<InstallInputs>|null $inputs
     */
    public function __construct(
        private readonly WeakReference $slot,
        private readonly int $limit,
        private readonly ?WeakReference $inputs = null,
    ) {}

    public function begin(): bool
    {
        if ($this->started) {
            throw new LogicException('Declaration attempts are single-use.');
        }
        $this->started = true;
        if ($this->inputs !== null && $this->inputs->get()?->proof->anchor === null) {
            return false;
        }
        $this->identity = $this->slot->get()?->open($this->limit, $this->inputs?->get());

        return $this->identity !== null;
    }

    public function retryAfterTraitFailure(): void
    {
        $slot = $this->owner() ?? throw new LogicException('Lost the declaration interval before retry.');
        $this->identity = null;
        $slot->discard();
        $this->identity = $slot->open($this->limit, $this->inputs?->get()) ?? throw new LogicException('Cannot reopen the declaration interval.');
        ++$this->retries;
    }

    public function abort(): void
    {
        $this->owner()?->discard();
        $this->identity = null;
    }

    public function referenceSource(): ReferenceDeclarations
    {
        return ($this->owner() ?? throw new DeclarationObservationUnavailable())->referenceSource();
    }

    /** @return array{configured: bool, events: list<bool|DeclarationRead>, referenceDemands: list<bool|string>}|null */
    public function finish(): ?array
    {
        $slot = $this->owner();
        $this->identity = null;

        return $slot?->finish();
    }

    private function owner(): ?DeclarationObservation
    {
        $slot = $this->slot->get();

        return $this->identity !== null && $slot?->owns($this->identity) === true ? $slot : null;
    }
}
