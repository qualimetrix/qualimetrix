<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Inline\Contract\Directive;

/** Why an inert threshold is not a guard. States what was measured and advises nothing. */
final readonly class InertLimit
{
    /** @param list<string> $looserAxes */
    private function __construct(
        public InertLimitChange $change,
        public ?DirectiveSite $repeatedBy = null,
        public array $looserAxes = [],
    ) {}

    /** @param ?DirectiveSite $repeatedBy a directive that writes the same limit on a shared subject */
    public static function unchanged(?DirectiveSite $repeatedBy): self
    {
        return new self(InertLimitChange::Unchanged, repeatedBy: $repeatedBy);
    }

    public static function looser(): self
    {
        return new self(InertLimitChange::Looser);
    }

    /** @param list<string> $looserAxes the boundaries that are looser on some subject */
    public static function mixed(array $looserAxes): self
    {
        return new self(InertLimitChange::Mixed, looserAxes: $looserAxes);
    }
}
