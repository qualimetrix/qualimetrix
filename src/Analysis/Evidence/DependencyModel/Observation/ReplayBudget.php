<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Observation;

use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Conservative simultaneous index slots and string storage for one replay, not PHP heap bytes. */
final class ReplayBudget
{
    public function __construct(private int $entries, private int $bytes) {}

    public function reserve(int $slots, int $bytes, int $copies = 1): bool
    {
        if ($slots > $this->entries || $bytes > intdiv($this->bytes, $copies)) {
            return false;
        }
        $this->entries -= $slots;
        $this->bytes -= $bytes * $copies;

        return true;
    }

    public function declaration(int $fileBytes): bool
    {
        // Ordinal, framing, escaped file and the assembled declaration key.
        return $this->reserve(2, 64) && $this->reserve(0, $fileBytes, 6);
    }

    public function lookup(string $name, ?string $answer): bool
    {
        return $this->reserve(4, \strlen($name), 3)
            && ($answer === null || ($this->reserve(0, \strlen($answer), 2)
                && ClassNameSpelling::fold($name) === ClassNameSpelling::fold($answer)));
    }

    public function endpoint(SymbolPath $path, ?SymbolPath $other = null): bool
    {
        $namespace = (string) $path->namespace;
        $type = (string) $path->type;
        // Class inventory, spelling groups, native, ordinary, declaration and cycle indexes.
        if (!$this->reserve(32, 192) || !$this->reserve(0, \strlen($namespace), 24)
            || !$this->reserve(0, \strlen($type), 24)
        ) {
            return false;
        }

        // An ASCII case change preserves length and separators, even for an installed winner.
        // Both inventories, parent scopes, differences and coupling sets can coexist.
        $segments = 1 + substr_count($namespace, '\\') + substr_count($type, '\\');
        if ($segments > intdiv($this->entries, 16)) {
            return false;
        }
        $this->entries -= 16 * $segments;

        return $this->prefixes($namespace, $type, $segments, $other);
    }

    private function prefixes(string $namespace, string $type, int $segments, ?SymbolPath $other): bool
    {
        // Canonical components expand to at most three bytes per source byte. Each
        // crossing can also store the *opposite* endpoint in its parent scope.
        return $this->reserve(0, 64, $segments)
            && $this->reserve(0, \strlen($namespace), 12 * $segments)
            && $this->reserve(0, \strlen($type), 12 * $segments)
            && ($other === null || (
                $this->reserve(0, \strlen($other->namespace ?? ''), 3 * $segments)
                && $this->reserve(0, \strlen($other->type ?? ''), 3 * $segments)
            ));
    }
}
