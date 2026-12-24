<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Support;

use Closure;

/** Lists every file one action opens. Looking for a file is not opening it. */
final class OpenedFiles
{
    /** @var resource|null */
    public $context;

    /** @var list<string> */
    private static array $opened = [];

    /** @var resource|null */
    private $handle;

    /** @return list<string> */
    public static function during(Closure $action): array
    {
        self::$opened = [];
        self::intercept();
        try {
            $action();
        } finally {
            stream_wrapper_restore('file');
        }

        return self::$opened;
    }

    public function stream_open(string $path, string $mode, int $options): bool
    {
        self::$opened[] = $path;
        $handle = self::plainly(static fn() => @fopen($path, $mode, (bool) ($options & \STREAM_USE_PATH)));
        $this->handle = \is_resource($handle) ? $handle : null;

        return $this->handle !== null;
    }

    public function stream_read(int $count): string|false
    {
        return $this->handle === null ? false : fread($this->handle, max(1, $count));
    }

    public function stream_write(string $data): int
    {
        return $this->handle === null ? 0 : (int) fwrite($this->handle, $data);
    }

    public function stream_eof(): bool
    {
        return $this->handle === null || feof($this->handle);
    }

    public function stream_tell(): int
    {
        return $this->handle === null ? 0 : (int) ftell($this->handle);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return $this->handle !== null && fseek($this->handle, $offset, $whence) === 0;
    }

    public function stream_flush(): bool
    {
        return $this->handle !== null && fflush($this->handle);
    }

    public function stream_lock(int $operation): bool
    {
        return $this->handle !== null && ($operation === 0 || flock($this->handle, max(0, min(7, $operation))));
    }

    public function stream_set_option(int $option, int $first, int $second): bool
    {
        return false;
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return $this->handle === null ? false : fstat($this->handle);
    }

    public function stream_close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
        }
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        return self::plainly(static fn() => ($flags & \STREAM_URL_STAT_LINK) !== 0 ? @lstat($path) : @stat($path));
    }

    public function dir_opendir(string $path, int $options): bool
    {
        $handle = self::plainly(static fn() => @opendir($path));
        $this->handle = \is_resource($handle) ? $handle : null;

        return $this->handle !== null;
    }

    public function dir_readdir(): string|false
    {
        return $this->handle === null ? false : readdir($this->handle);
    }

    public function dir_rewinddir(): bool
    {
        if ($this->handle !== null) {
            rewinddir($this->handle);
        }

        return true;
    }

    public function dir_closedir(): bool
    {
        if ($this->handle !== null) {
            closedir($this->handle);
        }

        return true;
    }

    private static function intercept(): void
    {
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
    }

    private static function plainly(Closure $action): mixed
    {
        stream_wrapper_restore('file');
        try {
            return $action();
        } finally {
            self::intercept();
        }
    }
}
