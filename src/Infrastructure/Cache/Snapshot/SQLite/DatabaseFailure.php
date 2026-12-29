<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Closure;
use Exception;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotReadFailure;
use Qualimetrix\Core\FileTarget\NativeCall;
use RuntimeException;
use SQLite3Exception;
use SQLite3Result;
use UnexpectedValueException;

final class DatabaseFailure extends RuntimeException
{
    private const array REASONS = [
        5 => 'Snapshot SQLite database is busy.',
        6 => 'Snapshot SQLite database is locked.',
        7 => 'Insufficient memory for SQLite.',
        8 => 'Snapshot SQLite database is read-only.',
        10 => 'Snapshot SQLite I/O failed.',
        11 => 'Damaged snapshot SQLite image.',
        13 => 'Snapshot image size limit reached or insufficient disk space.',
        14 => 'Cannot open snapshot SQLite image.',
        18 => 'Snapshot value exceeds the SQLite size limit.',
        26 => 'Invalid snapshot SQLite image.',
    ];

    /** @return Closure(): ?array<int,mixed> Map normal exhaustion to null before checked() interprets false as failure. */
    public static function fetcher(SQLite3Result $result): Closure
    {
        return static function () use ($result): ?array {
            $row = $result->fetchArray(\SQLITE3_NUM);

            return $row === false ? null : $row;
        };
    }

    /**
     * Only wrap native calls, never iteration or caller code. SQLite3's
     * constructor can throw a plain Exception containing the private path.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public static function checked(callable $operation, bool $isWriting = false): mixed
    {
        try {
            [$value, $warning] = NativeCall::attempt($operation);
        } catch (Exception $failure) {
            if ($failure::class !== Exception::class && !$failure instanceof SQLite3Exception) {
                throw $failure;
            }

            throw self::native($failure, $isWriting);
        }
        if ($warning !== null || $value === false) {
            throw new self('Snapshot SQLite operation failed.');
        }

        return $value;
    }

    private static function native(Exception $failure, bool $isWriting): RuntimeException
    {
        // Extended SQLite result codes carry the primary code in the low byte.
        $code = $failure instanceof SQLite3Exception ? $failure->getCode() & 0xff : 0;

        $reason = self::REASONS[$code] ?? 'Snapshot SQLite operation failed.';

        if ($isWriting) {
            return new self($reason, $code);
        }

        return match ($code) {
            7 => new SnapshotReadFailure($reason, $code),
            11, 26 => new UnexpectedValueException($reason, $code),
            default => new self($reason, $code),
        };
    }
}
