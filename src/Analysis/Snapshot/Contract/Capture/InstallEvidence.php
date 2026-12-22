<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

/** Private proof. A successful capture alone cannot establish current freshness. */
final readonly class InstallEvidence
{
    /**
     * @param array<string, InstallAnswer> $answers By exact request spelling
     * @param list<bool|string> $demands Ordered reference questions, including configuration probes
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public bool $configured,
        public array $answers,
        public array $demands,
        public array $metadata,
        public bool $reusable,
    ) {}
}
