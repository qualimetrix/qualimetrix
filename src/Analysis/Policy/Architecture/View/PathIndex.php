<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

/** Project-relative paths in byte order. The keys share string storage with the source map. */
final readonly class PathIndex
{
    /** @param list<string|int> $paths */
    private function __construct(private array $paths, private ?string $fallback) {}

    /** @param array<string, mixed> $map Already sorted by key with SORT_STRING. */
    public static function sorted(array $map): self
    {
        return new self(array_keys($map), isset($map['.']) ? '.' : null);
    }

    /** @param array<array-key, string> $map PHP may store a numeric directory name as an integer. */
    public static function unordered(array $map): self
    {
        $paths = array_keys($map);
        sort($paths, \SORT_STRING);

        return new self($paths, isset($map['.']) ? '.' : null);
    }

    /**
     * The range contains exactly the paths matching the bytes already read.
     * A complete path sorts first and counts only at a slash. Narrowing by
     * the next byte costs O(log paths) without copying or hashing prefixes.
     */
    public function deepestParent(string $file): ?string
    {
        $best = $this->fallback;
        $first = 0;
        $end = \count($this->paths);
        for ($offset = 0; $first < $end && isset($file[$offset]); ++$offset) {
            $root = (string) $this->paths[$first];
            if ($end === $first + 1) {
                return self::contains($root, $file) ? $root : $best;
            }
            if ($file[$offset] === '/' && \strlen($root) === $offset) {
                $best = $root;
            }
            $byte = \ord($file[$offset]);
            $first = $this->lowerBound($first, $end, $offset, $byte);
            $end = $this->lowerBound($first, $end, $offset, $byte + 1);
        }

        return $best;
    }

    private static function contains(string $root, string $file): bool
    {
        return ($file[\strlen($root)] ?? null) === '/' && str_starts_with($file, $root);
    }

    private function lowerBound(int $first, int $end, int $offset, int $byte): int
    {
        while ($first < $end) {
            $mid = intdiv($first + $end, 2);
            $candidate = ((string) $this->paths[$mid])[$offset] ?? null;
            if ($candidate === null || \ord($candidate) < $byte) {
                $first = $mid + 1;
            } else {
                $end = $mid;
            }
        }

        return $first;
    }
}
