<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Parallel;

use Amp\Parallel\Ipc\SocketIpcHub;
use Amp\Socket\SocketException;
use Qualimetrix\Core\FileTarget\NativeCall;
use Throwable;

use function Amp\Socket\listen;

final class WorkerIpc
{
    public readonly SocketIpcHub $hub;
    private ?string $directory = null;
    /** @var array{int,int}|null */
    private ?array $directoryId = null;
    /** @var array{int,int}|null */
    private ?array $socketId = null;

    private function __clone() {}

    public function __construct()
    {
        $address = \PHP_OS_FAMILY === 'Windows' ? 'tcp://127.0.0.1:0' : $this->unixAddress();
        try {
            $server = listen($address);
            if ($this->directory !== null) {
                $this->socketId = self::identity($this->directory . '/s', 0140000)
                    ?? throw new SocketException('cannot identify worker socket');
            }
            $this->hub = new SocketIpcHub($server);
        } catch (Throwable $failure) {
            $this->cleanup();
            throw $failure;
        }
    }

    private function unixAddress(): string
    {
        $root = sys_get_temp_dir();
        if (!str_starts_with($root, '/')) {
            $root = realpath($root);
            if ($root === false) {
                throw new SocketException('cannot resolve the temporary directory');
            }
        }
        $directory = rtrim($root, '/') . '/' . strtr(base64_encode(random_bytes(9)), '+/', '-_');
        $path = $directory . '/s';
        // PHP can silently truncate sun_path on bind. Reserve the terminating NUL.
        $limit = \PHP_OS_FAMILY === 'Linux' ? 107 : 103;
        if (\strlen($path) > $limit) {
            throw new SocketException(\sprintf(
                'Unix socket path under "%s" is too long (%d bytes, maximum %d); shorten sys_temp_dir or TMPDIR',
                $root,
                \strlen($path),
                $limit,
            ));
        }
        [$created, $warning] = NativeCall::attempt(static fn(): bool => mkdir($directory, 0700));
        if (!$created) {
            throw new SocketException('cannot create private socket directory under "' . $root . '": ' . ($warning ?? 'unknown error'));
        }
        $this->directory = $directory;
        $this->directoryId = self::identity($directory, 0040000)
            ?? throw new SocketException('cannot identify private socket directory');
        return 'unix://' . $path;
    }

    public function close(): void
    {
        try {
            $this->hub->close();
        } finally {
            $this->cleanup();
        }
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $directory = $this->directory;
        if ($directory === null) {
            return;
        }
        $this->directory = null;
        if ($this->directoryId === null || self::identity($directory, 0040000) !== $this->directoryId) {
            return;
        }
        $path = $directory . '/s';
        if ($this->socketId !== null && self::identity($path, 0140000) === $this->socketId) {
            NativeCall::attempt(static fn() => unlink($path));
        }
        // A replacement entry keeps the directory non-empty and belongs to someone else.
        NativeCall::attempt(static fn() => rmdir($directory));
    }

    /** @return array{int,int}|null */
    private static function identity(string $path, int $type): ?array
    {
        clearstatcache(true, $path);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($stat === false || $warning !== null || ($stat['mode'] & 0170000) !== $type || $stat['ino'] === 0) {
            return null;
        }

        return [$stat['dev'], $stat['ino']];
    }
}
