<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Source;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;

/**
 * Only stable fields of regular files participate in sample comparisons.
 *
 * @phpstan-type Sample array{canonicalPath: string, device: int, inode: int, size: int, mtime: int, ctime: int}
 */
final class SourceStat
{
    /** A refused probe cannot establish that the leaf is not a link. */
    public static function observedLink(string $path): ?bool
    {
        [$link, $warning] = NativeCall::attempt(static fn(): bool => is_link($path));

        return $warning === null ? $link : null;
    }

    /** @return Sample|null */
    public static function capture(string $path): ?array
    {
        // Evicting just the leaf can leave a stale resolution of a parent link.
        clearstatcache(true);
        [[$canonical, $stat], $warning] = NativeCall::attempt(static fn(): array => [realpath($path), stat($path)]);

        return $warning === null && $canonical !== false ? self::sample($canonical, $stat) : null;
    }

    /**
     * A known non-regular descriptor refuses reading. Missing evidence only prevents proof.
     *
     * @param resource $stream
     *
     * @return Sample|false|null
     */
    public static function opened($stream, string $path, string $lexicalPath): array|false|null
    {
        [$stat, $warning] = NativeCall::attempt(static fn(): array|false => fstat($stream));
        if ($stat === false || $warning !== null) {
            return null;
        }
        if (!FileIdentity::fromStat($stat)->isRegularFile()) {
            return false;
        }

        $sample = self::capture($path);
        if ($sample === null || $sample !== self::sample($sample['canonicalPath'], $stat)) {
            return null;
        }

        return $path === $lexicalPath || $sample === self::capture($lexicalPath) ? $sample : null;
    }

    /**
     * @param array<string|int, int>|false $stat
     *
     * @return Sample|null
     */
    private static function sample(string $canonical, array|false $stat): ?array
    {
        $identity = FileIdentity::ofRegularFile($stat);
        if ($stat === false || $identity === null) {
            return null;
        }

        return [
            'canonicalPath' => $canonical,
            'device' => $identity->device,
            'inode' => $identity->inode,
            'size' => $stat['size'],
            'mtime' => $stat['mtime'],
            'ctime' => $stat['ctime'],
        ];
    }
}
