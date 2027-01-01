<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;

/** Project-relative directories and exact PHP exceptions in one view. */
final readonly class RequiredRoots
{
    /** @var array<string, non-empty-list<string>> */
    public array $roots;
    /** @var array<string, string> */
    public array $exceptions;
    /** @var list<string> Byte-sorted keys sharing the strings of the declared map. */
    private array $directories;

    /**
     * @param array<string, non-empty-list<string>> $roots
     * @param array<string, string> $exceptions
     * @param array<string, Provenance> $rootSources
     * @param array<string, Provenance> $exceptionSources
     */
    public function __construct(
        array $roots = [],
        array $exceptions = [],
        public array $rootSources = [],
        public array $exceptionSources = [],
    ) {
        foreach ($roots as $path => $layers) {
            sort($layers, \SORT_STRING);
            $roots[$path] = $layers;
        }
        ksort($roots, \SORT_STRING);
        ksort($exceptions, \SORT_STRING);
        $this->roots = $roots;
        $this->exceptions = $exceptions;
        $this->directories = array_keys($roots);
    }

    /**
     * The range contains exactly the roots matching the bytes already read.
     * A complete root sorts first and counts only at a slash. Narrowing by
     * the next byte costs O(log roots) without copying or hashing prefixes.
     */
    public function deepestRoot(string $file): ?string
    {
        $best = isset($this->roots['.']) ? '.' : null;
        $first = 0;
        $end = \count($this->directories);
        for ($offset = 0; $first < $end && isset($file[$offset]); ++$offset) {
            $root = $this->directories[$first];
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
            $candidate = $this->directories[$mid][$offset] ?? null;
            if ($candidate === null || \ord($candidate) < $byte) {
                $first = $mid + 1;
            } else {
                $end = $mid;
            }
        }

        return $first;
    }
}
