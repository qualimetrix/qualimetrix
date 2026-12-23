<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Throwable;

final class DirectoryInventory
{
    public const string NAME = 'qmx-history-v1';
    private const int PARENT_LIMIT = 10_000;

    /** @param Closure(): void $verify */
    public static function parent(string $path, ?FileIdentity $child, Closure $verify): void
    {
        // AST clear may detach a version while the snapshot names stay put.
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $first = self::parentNames($path, $child, $verify);
            if ($first === self::parentNames($path, $child, $verify)) {
                return;
            }
        }

        throw new RootFailure(RootRefusal::Unstable);
    }

    /**
     * @param Closure(): void $verify
     *
     * @return array<string, true>
     */
    private static function parentNames(string $path, ?FileIdentity $child, Closure $verify): array
    {
        $names = self::scan($path, self::PARENT_LIMIT);
        $verify();
        foreach ($names as $key => $_) {
            $name = substr($key, 1);
            if ($name !== self::NAME && \in_array(strtolower($name), [self::NAME, 'qmx-snapshots'], true)) {
                throw new RootFailure(RootRefusal::Unsafe);
            }
        }
        if (isset($names[':' . self::NAME]) !== ($child !== null)) {
            throw new RootFailure(RootRefusal::Busy);
        }
        if ($child === null && \count($names) === self::PARENT_LIMIT) {
            throw new RootFailure(RootRefusal::Limit);
        }

        return $names;
    }

    /**
     * @param Closure(): void $verify
     *
     * @return list<string>
     */
    public static function controls(string $path, Closure $verify): array
    {
        return self::entries($path, 5, $verify);
    }

    /**
     * @param Closure(): void $verify
     *
     * @return list<string>
     */
    public static function entries(string $path, int $limit, Closure $verify): array
    {
        $first = self::scan($path, $limit);
        $verify();
        $second = self::scan($path, $limit);
        $verify();
        if ($first !== $second) {
            throw new RootFailure(RootRefusal::Unstable);
        }

        return array_map(static fn(string $key): string => substr($key, 1), array_keys($first));
    }

    /** @return array<string, true> */
    private static function scan(string $path, int $limit): array
    {
        [$handle, $warning] = NativeCall::attempt(static fn() => opendir($path));
        if ($handle === false) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        try {
            if ($warning !== null) {
                throw new RootFailure(RootRefusal::Unavailable);
            }
            $names = self::read($handle, $limit);
        } finally {
            try {
                [, $closeWarning] = NativeCall::attempt(static function () use ($handle): void {
                    closedir($handle);
                });
                if ($closeWarning !== null) {
                    throw new RootFailure(RootRefusal::Unavailable);
                }
            } catch (Throwable $failure) {
                if (isset($names)) {
                    throw $failure;
                }
            }
        }

        return $names;
    }

    /**
     * @param resource $handle
     *
     * @return array<string, true>
     */
    private static function read(mixed $handle, int $limit): array
    {
        $names = [];
        $dots = [];
        $bytes = 0;
        for ($read = 0; $read < $limit + 3; ++$read) {
            $name = self::nextName($handle);
            if ($name === false) {
                ksort($names, \SORT_STRING);

                return $names;
            }
            if (isset($dots[$name])) {
                throw new RootFailure(RootRefusal::Limit);
            }
            if ($name === '.' || $name === '..') {
                $dots[$name] = true;
                continue;
            }
            $bytes += \strlen($name);
            if (\count($names) >= $limit || $bytes > $limit * 255) {
                throw new RootFailure(RootRefusal::Limit);
            }
            // Prefix even decimal names so PHP cannot coerce keys to integers.
            if (isset($names[':' . $name])) {
                throw new RootFailure(RootRefusal::Unsafe);
            }
            $names[':' . $name] = true;
        }

        throw new RootFailure(RootRefusal::Limit);
    }

    /** @param resource $handle */
    private static function nextName(mixed $handle): string|false
    {
        [$name, $warning] = NativeCall::attempt(static fn() => readdir($handle));
        if ($warning !== null || $name === '') {
            throw new RootFailure(RootRefusal::Unavailable);
        }

        return $name;
    }
}
