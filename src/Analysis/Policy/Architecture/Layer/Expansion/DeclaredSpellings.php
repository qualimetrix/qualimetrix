<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;

/** A proved declaration bounds the byte-smallest spelling that another declaration could supply. */
final class DeclaredSpellings
{
    /**
     * Enumerate in byte order up to the exact declaration. Letters before the first
     * lowercase byte cannot change: every such alternative would sort later.
     *
     * @return iterable<string|null> Null represents the entire range when it is too wide.
     */
    public static function candidates(string $name): iterable
    {
        // Built-in spelling takes precedence over every declaration in the graph.
        $builtin = PhpBuiltinClassRegistry::canonicalName($name);
        if ($builtin !== null) {
            yield $builtin;
            return;
        }
        yield from self::variants($name);
    }

    /** @return iterable<string|null> */
    private static function variants(string $name): iterable
    {
        $positions = self::variablePositions($name);
        if ($positions === null) {
            yield null;
            return;
        }

        $upper = strtoupper($name);
        $width = \count($positions);
        for ($mask = 0; $mask < (1 << $width); ++$mask) {
            $candidate = $upper;
            foreach ($positions as $bit => $position) {
                if (($mask & (1 << ($width - 1 - $bit))) !== 0) {
                    $candidate[$position] = strtolower($candidate[$position]);
                }
            }
            yield $candidate;
            if ($candidate === $name) {
                return;
            }
        }
    }

    /** @return list<int>|null At most 256 candidate spellings. */
    private static function variablePositions(string $name): ?array
    {
        $first = strcspn($name, 'abcdefghijklmnopqrstuvwxyz');
        $positions = [];
        for ($i = $first; $i < \strlen($name); ++$i) {
            if (strtoupper($name[$i]) === strtolower($name[$i])) {
                continue;
            }
            if (\count($positions) === 8) {
                return null;
            }
            $positions[] = $i;
        }

        return $positions;
    }
}
