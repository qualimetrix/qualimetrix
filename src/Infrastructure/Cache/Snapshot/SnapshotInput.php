<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

final class SnapshotInput
{
    /** @return iterable<string> */
    public static function open(string $path, FileIdentity $selected): iterable
    {
        return self::lines(self::hold($path, $selected));
    }

    /** @return iterable<string> */
    public static function image(string $path, FileIdentity $selected): iterable
    {
        return HeldImage::chunks(self::hold($path, $selected));
    }

    /** @return resource */
    private static function hold(string $path, FileIdentity $selected): mixed
    {
        $target = TargetPath::resolve($path);
        if ($target->path?->value() !== $path || $target->identity?->sameAs($selected) !== true) {
            throw new RuntimeException('Expected a regular snapshot file.');
        }
        [$handle] = self::checkedHandle($path, $selected);
        try {
            if (!$target->sameAs(TargetPath::resolve($path))) {
                throw new RuntimeException('Snapshot file changed during open.');
            }

            return $handle;
        } catch (Throwable $failure) {
            fclose($handle);
            throw $failure;
        }
    }

    /** @return array{resource, int} */
    private static function checkedHandle(string $path, FileIdentity $selected): array
    {
        self::assertName($path, $selected);
        [$handle, $openWarning] = NativeCall::attempt(static fn() => fopen($path, 're'));
        if ($handle === false) {
            throw new RuntimeException('Cannot open snapshot file.');
        }
        try {
            [$stat, $warning] = NativeCall::attempt(static fn() => fstat($handle));
            if ($openWarning !== null || $warning !== null || $stat === false || FileIdentity::ofRegularFile($stat)?->sameAs($selected) !== true) {
                throw new RuntimeException('Snapshot file changed during open.');
            }

            return [$handle, $stat['size']];
        } catch (Throwable $failure) {
            fclose($handle);
            throw $failure;
        }
    }

    public static function terminal(string $path, FileIdentity $selected, FileIdentity $parent): ?string
    {
        [$handle, $size] = self::checkedHandle($path, $selected);
        try {
            $terminal = self::lastLine($handle, $size);
            self::assertName($path, $selected, $parent);

            return $terminal;
        } finally {
            fclose($handle);
        }
    }

    public static function remove(string $path, FileIdentity $selected, FileIdentity $parent, string $terminal): bool
    {
        [$handle, $size] = self::checkedHandle($path, $selected);
        try {
            if (self::lastLine($handle, $size) !== $terminal) {
                return false;
            }
            self::assertName($path, $selected, $parent);
            [$removed] = NativeCall::attempt(static fn() => unlink($path));

            return $removed;
        } finally {
            fclose($handle);
        }
    }

    /** @param resource $handle */
    private static function lastLine(mixed $handle, int $size): ?string
    {
        $tail = self::tail($handle, $size);
        if ($tail === null || !str_ends_with($tail, "\n")) {
            return null;
        }
        $start = strrpos(substr($tail, 0, -1), "\n");

        if ($start !== false) {
            return substr($tail, $start + 1);
        }

        return $size <= 65_536 ? $tail : null;
    }

    /** @param resource $handle */
    private static function tail(mixed $handle, int $size): ?string
    {
        // Include the LF before a maximum-length terminal.
        $offset = max(0, $size - 65_537);
        [$seek, $warning] = NativeCall::attempt(static fn() => fseek($handle, $offset));
        if ($seek !== 0 || $warning !== null) {
            return null;
        }
        [$tail, $warning] = NativeCall::attempt(static fn() => stream_get_contents($handle, 65_537));

        return $tail !== false && $warning === null && \strlen($tail) === $size - $offset ? $tail : null;
    }

    private static function assertName(string $path, FileIdentity $selected, ?FileIdentity $parent = null): void
    {
        if ($parent !== null && !$parent->sameAs(ProjectDirectory::identity(\dirname($path)))) {
            throw new RuntimeException('Snapshot directory changed.');
        }
        clearstatcache(true, $path);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($warning !== null || FileIdentity::ofRegularFile($stat)?->sameAs($selected) !== true) {
            throw new RuntimeException('Snapshot name changed.');
        }
    }

    /**
     * @param resource $handle
     *
     * @return iterable<string>
     */
    private static function lines(mixed $handle): iterable
    {
        try {
            $ceiling = self::memoryCeiling();
            $read = static fn() => fgets($handle, 65_537);
            while (true) {
                if (memory_get_usage(true) >= $ceiling) {
                    throw new RuntimeException('Insufficient snapshot read memory. Check PHP memory_limit and the 512 MiB read limit.');
                }
                [$line, $warning] = NativeCall::attempt($read);
                if ($warning !== null || ($line === false && !feof($handle))) {
                    throw new RuntimeException('Cannot read snapshot file.');
                }
                if ($line === false) {
                    return;
                }
                if (!str_ends_with($line, "\n")) {
                    throw new UnexpectedValueException('Oversized or unterminated snapshot line.');
                }
                yield $line;
            }
        } finally {
            fclose($handle);
        }
    }

    private static function memoryCeiling(): int
    {
        // Account for retained PHP arrays even when the file contains only tiny rows.
        // Leave room for array growth, graph verification and the refusal itself.
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        $start = memory_get_usage(true);
        $available = $limit > 0 ? $limit - $start : \PHP_INT_MAX;

        return $start + min(536_870_912, $available - max(8_388_608, intdiv($available, 4)));
    }
}
