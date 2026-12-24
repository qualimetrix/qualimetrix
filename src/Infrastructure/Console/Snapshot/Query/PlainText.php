<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use Qualimetrix\Core\SourceText\SourceBytes;

/** Names stay ready to paste into the next command. Fixed notes contain a space, so no bare name can imitate them. */
final class PlainText
{
    private const string BARE = '/\A[^\s\p{Z}\p{Cc}\p{Cf}",]+\z/u';

    public static function name(string $value): string
    {
        if (preg_match(self::BARE, $value) === 1) {
            return $value;
        }

        // Escaped non-ASCII keeps bidirectional and control characters away from the terminal.
        return str_replace("\x7f", '\u007f', json_encode(self::framed($value), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }

    /** Reversible frames keep invalid source bytes apart from literal escapes. */
    public static function framed(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) => array_map(self::framed(...), $value),
            \is_string($value) => SourceBytes::framed($value),
            default => $value,
        };
    }

    public static function layer(?string $value): string
    {
        return $value === null ? '(no layer)' : self::name($value);
    }

    /** @param list<string|null> $values */
    public static function layers(array $values): string
    {
        return implode(', ', array_map(self::layer(...), $values));
    }

    /** @return iterable<string> */
    public static function truncated(string $what, int $shown, int $omitted, string $indent = ''): iterable
    {
        if ($omitted > 0) {
            yield $indent . \sprintf('Truncated: %s omitted %d; use --limit=%d.', $what, $omitted, $shown + $omitted);
        }
    }

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    public static function doubts(array $answer): iterable
    {
        if (($answer['uncertain'] ?? false) === true) {
            yield 'Uncertain: some layer assignments are undecided; their classes appear under every possible layer.';
        }
        yield from self::provisional($answer);
    }

    /**
     * Counted links leave undecided owners out, unlike listed links.
     *
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    public static function countingDoubts(array $answer): iterable
    {
        if ($answer['uncertain'] === true) {
            yield 'Uncertain: links of classes with an undecided layer are not counted. Counts may be low and cycles may be missing.';
        }
        yield from self::provisional($answer);
    }

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    private static function provisional(array $answer): iterable
    {
        if (($answer['provisional'] ?? false) === true) {
            yield 'Provisional: some template layers rest on undecided bindings.';
        }
    }
}
