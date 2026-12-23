<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Run\Contract\Observation\SourceRoster;
use UnexpectedValueException;

/**
 * @phpstan-import-type Candidate from SourceRoster
 * @phpstan-import-type Binding from SourceRoster
 */
final class RosterCandidate
{
    /** @return Candidate */
    public static function read(RosterStream $stream): array
    {
        [, $input, $walkName, $published, $first, $second, $regularTarget, $linkTarget, $decision] = $stream->take('candidate', 9);
        $input = RosterStream::absolute($input);
        $walkName = RosterStream::relative($walkName);
        $published = RosterStream::relative($published);
        if (!\is_bool($first) || !\is_bool($second) || !\is_string($decision)) {
            throw new UnexpectedValueException('Invalid candidate passes.');
        }
        $linkFlags = [$first, $second];
        [$regularTarget, $linkTarget] = self::targets($linkFlags, $regularTarget, $linkTarget);
        $binding = $stream->at('sample') ? self::sample(...\array_slice($stream->take('sample', 7), 1)) : null;

        return compact('input', 'walkName', 'published', 'linkFlags', 'regularTarget', 'linkTarget', 'decision', 'binding');
    }

    /**
     * Only the first pass records regular files. The second can resolve a link
     * even if its leaf type changed between observations.
     *
     * @param array{bool,bool} $flags
     *
     * @return array{string|false,string|false}
     */
    private static function targets(array $flags, string|false $regular, string|false $link): array
    {
        if (($flags[0] && $regular !== false) || (!$flags[1] && $link !== false)) {
            throw new UnexpectedValueException('Unexpected pass target.');
        }

        return [
            $regular === false ? false : RosterStream::absolute($regular),
            $link === false ? false : RosterStream::absolute($link),
        ];
    }

    /** @return Binding */
    private static function sample(string $canonicalPath, int $device, int $inode, int $size, int $mtime, int $ctime): array
    {
        if (RosterStream::absolute($canonicalPath) === '/' || $inode === 0 || $size < 0) {
            throw new UnexpectedValueException('Invalid candidate binding.');
        }

        return compact('canonicalPath', 'device', 'inode', 'size', 'mtime', 'ctime');
    }

    /**
     * A failed observation can legitimately retain disagreeing samples.
     * A reusable observation must describe one stable target throughout.
     *
     * @param Candidate $row
     */
    public static function requireStable(array $row): void
    {
        [$first, $second] = $row['linkFlags'];
        $target = $second ? $row['linkTarget'] : $row['regularTarget'];
        if ($first !== $second || $row['walkName'] !== $row['published'] || $row['binding'] === null
            || $target !== $row['binding']['canonicalPath']) {
            throw new UnexpectedValueException('Unstable candidate.');
        }
    }

    public static function loss(string $decision): ?string
    {
        return \in_array($decision, ['regular-target', 'earlier-link', 'published-collision'], true) ? $decision : null;
    }

    /**
     * All regular targets take precedence, including later ones. A link
     * consumes its target before the published name collision check.
     *
     * @param array<string,true> $regular
     * @param array<string,true> $links
     * @param array<string,true> $names
     */
    public static function claim(string|false $target, string $name, array $regular, array &$links, array &$names): ?string
    {
        if ($target !== false) {
            if (isset($regular[$target])) {
                return 'regular-target';
            }
            if (isset($links[$target])) {
                return 'earlier-link';
            }
            $links[$target] = true;
        }
        if (isset($names[$name])) {
            return 'published-collision';
        }
        $names[$name] = true;

        return null;
    }
}
