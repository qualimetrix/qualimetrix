<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Policy\Architecture\View\PathIndex;

/** One survey's unknown paths, shared across views. */
final readonly class RootGaps
{
    public const int MAX_ENTRIES = 100_000;
    public const string UNKNOWN = 'Insufficient resources to verify all parent paths for gaps.';
    private const int HEADROOM = 16_777_216;
    private ?PathIndex $index;

    /** @param array<array-key, string> $gaps */
    public function __construct(private array $gaps, int $maxEntries = self::MAX_ENTRIES, int $maxBytes = 16_777_216)
    {
        $this->index = $this->canIndex($maxEntries, $maxBytes) ? PathIndex::unordered($gaps) : null;
    }

    private function canIndex(int $maxEntries, int $maxBytes): bool
    {
        $count = \count($this->gaps);
        if ($count === 0 || $count > $maxEntries) {
            return false;
        }
        // Reserve packed keys, sort scratch space and allocator page rounding before array_keys().
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        if ($limit > 0 && memory_get_usage(true) + self::HEADROOM + 2_097_152 + 128 * $count >= $limit) {
            return false;
        }
        foreach ($this->gaps as $path => $_) {
            if (($maxBytes -= \strlen((string) $path)) < 0) {
                return false;
            }
        }

        return true;
    }

    public function gap(string $path): ?string
    {
        if ($this->gaps === [] || isset($this->gaps[$path])) {
            return $this->gaps[$path] ?? null;
        }
        if ($this->index !== null) {
            $parent = $this->index->deepestParent($path);

            return $parent === null ? null : $this->gaps[$parent];
        }

        return $this->withoutIndex($path);
    }

    /** Bound both copied bytes and parent probes when the index cannot be admitted. */
    private function withoutIndex(string $path): ?string
    {
        for ($remaining = 16; ($slash = strrpos($path, '/')) !== false; --$remaining) {
            if ($remaining === 0 || $slash > 4096) {
                return self::UNKNOWN;
            }
            $path = substr($path, 0, $slash);
            if (isset($this->gaps[$path])) {
                return $this->gaps[$path];
            }
        }

        return $this->gaps['.'] ?? null;
    }
}
