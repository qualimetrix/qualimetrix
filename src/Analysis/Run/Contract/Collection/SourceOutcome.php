<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

use LogicException;

/** Keep no reference to the measurement payload or private exception messages. */
final readonly class SourceOutcome
{
    private function __construct(
        public SourceSlot $slot,
        public ?FileProcessingFailureKind $failure,
        public ?SourceProof $proof,
    ) {}

    public static function forResult(?SourceSlot $slot, ?FileProcessingFailureKind $failure, ?SourceProof $proof): ?self
    {
        if ($slot === null && $proof === null) {
            return null;
        }
        $outcome = new self($slot ?? throw new LogicException('Source evidence requires a slot.'), $failure, $proof);
        if (!$outcome->isValid()) {
            throw new LogicException('Source evidence requires a bound parser input.');
        }

        return $outcome;
    }

    /** Recheck after worker deserialization, which bypasses construction. */
    public function isValid(): bool
    {
        return $this->proof === null || (
            ($this->failure === null || $this->failure === FileProcessingFailureKind::Parse)
            && $this->proof->binding->sameAs($this->slot->binding)
            && $this->proof->length === $this->proof->binding->size
            && $this->proof->length >= 0
            && preg_match('/\A[0-9a-f]{64}\z/', $this->proof->sha256) === 1
        );
    }
}
