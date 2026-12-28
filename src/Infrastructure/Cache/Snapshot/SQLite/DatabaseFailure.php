<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Exception;
use Qualimetrix\Core\FileTarget\NativeCall;
use RuntimeException;
use SQLite3Exception;

final class DatabaseFailure extends RuntimeException
{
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

            throw new self('Snapshot SQLite operation failed.');
        }
        if ($warning !== null || $value === false) {
            throw new self('Snapshot SQLite operation failed.');
        }

        return $value;
    }
}
