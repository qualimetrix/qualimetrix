<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing;

use Qualimetrix\Core\Symbol\DeclarationPath;

final readonly class PairingResult
{
    /** @var array<string, int> Nonzero head counts by PairingBasis value. */
    public array $counts;

    /**
     * Duplicate counts measure distinct repeated folded names on each side.
     *
     * @param list<PairingEntry> $entries
     * @param list<DeclarationPath> $baseSamples
     * @param list<DeclarationPath> $headSamples
     */
    public function __construct(
        public array $entries,
        public int $baseDuplicates = 0,
        public int $headDuplicates = 0,
        public array $baseSamples = [],
        public array $headSamples = [],
    ) {
        $counts = [];
        foreach ($entries as $entry) {
            $key = $entry->basis->value;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $this->counts = $counts;
    }

    public function available(): bool
    {
        return $this->baseDuplicates === 0 && $this->headDuplicates === 0;
    }
}
