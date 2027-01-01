<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract;

/** Live Composer coverage. Assignment support and removed namespaces are independent proofs. */
final readonly class DirectionScopeEvidence
{
    /**
     * @param string|null $problem Null when both Composer sections are accounted for.
     * @param array<string, true> $verifiedFiles Project-relative sources verified against accepted parser bytes.
     * @param list<string> $omissions Bounded population descriptions for publication.
     */
    public function __construct(
        public ?string $problem,
        public array $verifiedFiles,
        public array $omissions,
    ) {}
}
