<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Duplication\Matching;

use InvalidArgumentException;

/**
 * Represents a group of identical or near-identical code blocks found in multiple locations.
 *
 * Each DuplicateBlock contains 2+ locations where the same code appears.
 * The block is characterized by its size (lines and tokens). Comments and
 * blank lines are no tokens, so copies of one block can span different
 * numbers of lines: each copy's own span is its location's line count.
 */
final readonly class DuplicateBlock
{
    /**
     * How many places one copy's finding names, in its message and as its
     * related locations: the other copies first, then the places sharing
     * part of the block. The message counts the other copies left out and only
     * says whether partial places are. Without a bound a block
     * copied N times would carry N² related locations, which a thousand
     * copies turn into a SARIF report that exhausts memory.
     */
    public const int NAMED_PLACE_LIMIT = 10;

    /** @var list<DuplicateLocation> */
    public array $locations;

    /**
     * @param list<DuplicateLocation> $locations At least 2 locations (sorted deterministically)
     * @param int $tokens Number of tokens in the duplicated block
     * @param string $contentHash Full SHA-256 of the normalized matched token sequence and token count
     */
    public function __construct(
        array $locations,
        public int $tokens,
        public string $contentHash,
    ) {
        if (\count($locations) < 2) {
            throw new InvalidArgumentException(
                \sprintf('DuplicateBlock requires at least 2 locations, got %d', \count($locations)),
            );
        }

        if (preg_match('/^[a-f0-9]{64}$/', $contentHash) !== 1) {
            throw new InvalidArgumentException('DuplicateBlock contentHash must be a full lowercase SHA-256 digest');
        }

        // Sorted so the order of the copies' findings, and the copies each
        // names, do not depend on file discovery order
        usort($locations, self::compare(...));
        $this->locations = $locations;
    }

    /** The order in which a block lists its copies. */
    public static function compare(DuplicateLocation $a, DuplicateLocation $b): int
    {
        return [$a->pathString(), $a->startLine] <=> [$b->pathString(), $b->startLine];
    }

    /**
     * Returns number of occurrences (always >= 2).
     */
    public function occurrences(): int
    {
        return \count($this->locations);
    }
}
