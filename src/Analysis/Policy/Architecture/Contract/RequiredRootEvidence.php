<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract;

/** Live project-relative observations for one prepared graph. Gaps cover the named path and its descendants. */
final readonly class RequiredRootEvidence
{
    /**
     * @param array<string, true> $directories Stable directories including the project root (".").
     * @param array<string, 'analyzed'|'generated'|'omitted'> $files Stable regular PHP inputs.
     * @param array<string, string> $gaps Unverified routes, reads and processing outcomes.
     * @param string|null $incomplete Final comparison stopped early. Retain verified files; absence is unproved.
     * @param string|null $supportProblem Why other selected inputs cannot certify assignment facts. Independent of root presence.
     */
    public function __construct(
        public array $directories,
        public array $files,
        public array $gaps,
        public ?string $incomplete = null,
        public ?string $supportProblem = null,
        public ?DirectionScopeEvidence $directionScope = null,
    ) {}
}
