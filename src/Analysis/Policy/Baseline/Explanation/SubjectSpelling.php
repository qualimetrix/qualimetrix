<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Baseline\Explanation;

use InvalidArgumentException;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\SourceText\SourceBytes;
use Qualimetrix\Core\Symbol\MetricSubject;

/** Read the CLI identity, then let its owner decide the exact wire spelling. */
final class SubjectSpelling
{
    private const string NAME = '[a-zA-Z_\x80-\xff][a-zA-Z_0-9\x80-\xff]*';
    private const string OWNER = '(?:' . self::NAME . '|\{anonymous#(?:0|[1-9][0-9]*)\})';
    private const string MEMBER = self::NAME . '(?:::(?i:get|set))?';
    private const string CLOSURE = '\{closure#[1-9][0-9]*\}';

    public static function possible(string $key): bool
    {
        try {
            // Core owns the prefixes and the kinds that can carry a declaration location.
            MetricSubject::levelOfCanonical($key);
            if (!str_starts_with($key, 'declaration:')) {
                return self::logical($key);
            }
            // Only the first @ separates the file. Closure ranks belong to the logical name.
            [$logical, $location] = explode('@', substr($key, \strlen('declaration:')), 2) + [1 => ''];
            $parts = explode('#', $location, 2);
            return self::logical($logical) && self::path($parts[0], '#')
                && (!isset($parts[1]) || self::positiveRank($parts[1]));
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private static function positiveRank(string $rank): bool
    {
        return (int) $rank > 0 && (string) (int) $rank === $rank;
    }

    /** A literal percent is part of the filename, never an instruction to insert a space. */
    public static function literal(string $key): ?string
    {
        $candidate = SourceBytes::escape($key);
        return $candidate !== $key && self::possible($candidate) ? $candidate : null;
    }

    private static function path(string $encoded, string $reserved = ''): bool
    {
        $file = RelativePath::fromString(rawurldecode($encoded));
        return SourceBytes::escape($file->value(), $reserved) === $encoded;
    }

    private static function logical(string $logical): bool
    {
        [$kind, $encoded] = explode(':', $logical, 2);
        if ($kind === 'file') {
            return self::path($encoded);
        }
        $body = rawurldecode($encoded);
        if (SourceBytes::escape($body) !== $encoded) {
            return false;
        }
        $prefix = '(?:' . self::NAME . '\\\\)*';
        $qualified = $prefix . self::NAME;
        $pattern = match ($kind) {
            'project' => '',
            'ns' => '(?:' . $qualified . ')?',
            'class' => $qualified,
            'callable' => $prefix . self::OWNER . '::' . self::MEMBER,
            'func' => '(?::|' . $qualified . '::)' . self::functionMember(),
            default => throw new InvalidArgumentException(),
        };
        return preg_match('~\A' . $pattern . '\z~', $body) === 1;
    }

    private static function functionMember(): string
    {
        // Closures inherit the enclosing function, class, method or property hook frame.
        $parent = '(?:' . self::OWNER . '(?:::' . self::MEMBER . ')?::)?';
        $closure = $parent . self::CLOSURE . '(?:::' . self::CLOSURE . ')*';
        return '(?:' . self::NAME . '|' . $closure . ')';
    }
}
