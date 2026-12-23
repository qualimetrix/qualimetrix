<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use RuntimeException;
use Throwable;

final class SnapshotInput
{
    /** @return iterable<string> */
    public static function open(string $path, FileIdentity $selected): iterable
    {
        $target = self::resolve($path, $selected);
        [$handle] = NativeCall::attempt(static fn() => fopen($path, 're'));
        if ($handle === false) {
            throw new RuntimeException('Cannot open snapshot file.');
        }
        try {
            [$stat] = NativeCall::attempt(static fn() => fstat($handle));
            $held = FileIdentity::ofRegularFile($stat);
            if ($held === null || !$selected->sameAs($held)
                || !$target->sameAs(TargetPath::resolve($path))
            ) {
                throw new RuntimeException('Snapshot file changed during open.');
            }

            return self::lines($handle);
        } catch (Throwable $failure) {
            fclose($handle);
            throw $failure;
        }
    }

    private static function resolve(string $path, FileIdentity $selected): ResolvedTarget
    {
        $target = TargetPath::resolve($path);
        if (!$selected->isRegularFile() || $target->path?->value() !== $path || $target->identity?->sameAs($selected) !== true) {
            throw new RuntimeException('Expected a regular snapshot file.');
        }

        return $target;
    }

    /**
     * @param resource $handle
     *
     * @return iterable<string>
     */
    private static function lines(mixed $handle): iterable
    {
        try {
            $read = static fn() => fgets($handle, 65_537);
            while (true) {
                [$line, $warning] = NativeCall::attempt($read);
                if ($warning !== null || ($line === false && !feof($handle))) {
                    throw new RuntimeException('Cannot read snapshot file.');
                }
                if ($line === false) {
                    return;
                }
                if (!str_ends_with($line, "\n")) {
                    throw new RuntimeException('Oversized or unterminated snapshot line.');
                }
                yield $line;
            }
        } finally {
            fclose($handle);
        }
    }
}
