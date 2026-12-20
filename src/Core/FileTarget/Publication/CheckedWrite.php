<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget\Publication;

use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Core\FileTarget\NativeCall;
use TypeError;

/** @internal */
final class CheckedWrite
{
    /**
     * @param resource $handle
     * @param iterable<string> $chunks
     */
    public static function all(mixed $handle, iterable $chunks, string $spelling): void
    {
        self::transfer($handle, $chunks, $spelling);
    }

    /**
     * @param resource $handle
     * @param iterable<mixed> $chunks
     */
    public static function transfer(mixed $handle, iterable $chunks, string $spelling): int
    {
        $pid = getmypid();
        $total = 0;
        foreach ($chunks as $chunk) {
            self::checkOwner($pid, $handle, $spelling);
            if (!\is_string($chunk)) {
                throw new TypeError('A file chunk must be a byte string');
            }
            $total += self::writeChunk($handle, $chunk, $total, $spelling, $pid);
        }
        self::checkOwner($pid, $handle, $spelling);
        [$flushed, $warning] = NativeCall::attempt(static fn() => fflush($handle));
        if (!$flushed) {
            throw new FileTargetFailure(FileTargetFailureKind::PartialWrite, $spelling, \sprintf('wrote %d of %d bytes but flush failed', $total, $total), $warning ?? 'unknown error');
        }

        return $total;
    }

    /** @param resource $handle */
    private static function writeChunk(mixed $handle, string $chunk, int $total, string $spelling, int|false $pid): int
    {
        $length = \strlen($chunk);
        $offset = 0;
        while ($offset < $length) {
            self::checkOwner($pid, $handle, $spelling);
            $slice = substr($chunk, $offset, 65536);
            [$written, $warning] = NativeCall::attempt(static fn() => fwrite($handle, $slice));
            if (!\is_int($written) || $written <= 0 || $written > \strlen($slice)) {
                throw new FileTargetFailure(FileTargetFailureKind::PartialWrite, $spelling, \sprintf('wrote %d of %d bytes', $total + $offset, $total + $length), $warning ?? 'write returned no bytes');
            }
            $offset += $written;
        }

        return $offset;
    }

    private static function checkOwner(int|false $pid, mixed $handle, string $spelling): void
    {
        if ($pid === false || $pid !== getmypid() || !\is_resource($handle)) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $spelling, 'writer is no longer held by this process');
        }
    }
}
