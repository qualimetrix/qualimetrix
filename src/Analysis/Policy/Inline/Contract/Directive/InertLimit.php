<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Inline\Contract\Directive;

/** Why an inert threshold is not a guard, for the author who has to decide what to do with it. */
final readonly class InertLimit
{
    private function __construct(
        public InertLimitChange $change,
        public ?DirectiveSite $repeatedBy = null,
        public ?string $guardForm = null,
    ) {}

    /** @param ?DirectiveSite $repeatedBy the directive that writes the same limit on the same subject */
    public static function unchanged(?DirectiveSite $repeatedBy): self
    {
        return new self(InertLimitChange::Unchanged, repeatedBy: $repeatedBy);
    }

    public static function looser(): self
    {
        return new self(InertLimitChange::Looser);
    }

    /**
     * @param ?string $guardForm the values that would keep only the stricter boundary, as an
     *                           author types them; null when no such form exists for this rule
     */
    public static function mixed(?string $guardForm): self
    {
        return new self(InertLimitChange::Mixed, guardForm: $guardForm);
    }
}
