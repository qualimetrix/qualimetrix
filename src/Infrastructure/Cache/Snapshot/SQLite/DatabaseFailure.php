<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Exception;
use Qualimetrix\Core\FileTarget\NativeCall;
use RuntimeException;
use SQLite3Exception;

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
    public static function checked(callable $operation): mixed
    {
        try {
            [$value, $warning] = NativeCall::attempt($operation);
        } catch (Exception $failure) {
            if ($failure::class !== Exception::class && !$failure instanceof SQLite3Exception) {
                throw $failure;
            }

            // Extended SQLite result codes carry the primary code in the low byte.
            $code = $failure instanceof SQLite3Exception ? $failure->getCode() & 0xff : 0;
            throw new self(self::REASONS[$code] ?? 'Snapshot SQLite operation failed.', $code);
        }
        if ($warning !== null || $value === false) {
            throw new self('Snapshot SQLite operation failed.');
        }

        return $value;
    }
}
