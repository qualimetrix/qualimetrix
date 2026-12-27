<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Baseline\Ceiling;

use Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertEntryReason;

/**
 * What the ceiling decided about one group of findings sharing an identity.
 *
 * A missing entry and a recognised inert entry both preserve severity. Only
 * the latter has a reason to publish. Events and configuration errors bypass
 * the judgement even if a caller hands them directly to the ceiling.
 */
final readonly class GroupCeilingVerdict
{
    private function __construct(
        private bool $suppresses,
        public ?AcceptedLevel $breachedLevel,
        public ?AcceptedLevel $uncomparedLevel = null,
        public IncomparabilityReason|InertEntryReason|null $uncomparedReason = null,
        public bool $missing = false,
    ) {}

    /**
     * The group is within its entry: it does not reach the output.
     */
    public static function accepted(): self
    {
        return new self(true, null);
    }

    /**
     * Nothing applicable bounds this group: report it exactly as the rule
     * produced it.
     */
    public static function reported(): self
    {
        return new self(false, null);
    }

    /**
     * The group was measured against an applicable entry and exceeded it.
     */
    public static function breached(AcceptedLevel $acceptedLevel): self
    {
        return new self(false, $acceptedLevel);
    }

    public static function undeclared(): self
    {
        return self::uncompared(null, InertEntryReason::UndeclaredChannel);
    }

    public static function shapeMismatch(): self
    {
        return self::uncompared(null, InertEntryReason::ShapeMismatch);
    }

    public static function withoutApplicableEntry(?InertEntryReason $reason): self
    {
        return $reason === null ? new self(false, null, missing: true) : self::uncompared(null, $reason);
    }

    public static function uncompared(?AcceptedLevel $acceptedLevel, IncomparabilityReason|InertEntryReason $reason): self
    {
        return new self(false, null, $acceptedLevel, $reason);
    }

    public function status(): string
    {
        return match (true) {
            $this->suppresses => 'accepted',
            $this->breachedLevel !== null => 'worsened',
            $this->uncomparedReason !== null => 'not-compared',
            default => 'reported',
        };
    }

    public function suppresses(): bool
    {
        return $this->suppresses;
    }
}
