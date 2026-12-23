<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Generator;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerLimits;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;

/** Consume a borrowed descriptor; ControlFile retains ownership and identity checks. */
final class LedgerInput
{
    public const int MAX_BYTES = LedgerLimits::DOCUMENT_BYTES;

    /**
     * @param resource $handle
     *
     * @return Generator<int, string>
     */
    public static function lines(mixed $handle, int $remaining): Generator
    {
        while (true) {
            // fgets reserves one byte; allow one extra byte to detect overflow.
            [$line, $warning] = NativeCall::attempt(static fn() => fgets($handle, LedgerLimits::LINE_BYTES + 2));
            if ($warning !== null || $line === '') {
                throw new RootFailure(RootRefusal::Unavailable);
            }
            if ($line === false) {
                self::requireEnd($handle, $remaining);

                return;
            }
            $remaining -= \strlen($line);
            if ($remaining < 0) {
                throw new RootFailure(RootRefusal::Unavailable);
            }
            if (\strlen($line) > LedgerLimits::LINE_BYTES) {
                throw new InvalidLedger();
            }
            if (!str_ends_with($line, "\n")) {
                self::requireEnd($handle, $remaining);

                throw new InvalidLedger();
            }
            yield $line;
        }
    }

    /** @param resource $handle */
    private static function requireEnd(mixed $handle, int $remaining): void
    {
        [$end, $warning] = NativeCall::attempt(static fn() => feof($handle));
        if ($warning !== null || !$end || $remaining !== 0) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
    }
}
