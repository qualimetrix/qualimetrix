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

    public function __construct()
    {
        $address = \PHP_OS_FAMILY === 'Windows' ? 'tcp://127.0.0.1:0' : $this->unixAddress();
        try {
            $this->hub = new SocketIpcHub(listen($address));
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
        if (\strlen($path) > (\PHP_OS_FAMILY === 'Linux' ? 107 : 103)) {
            throw new SocketException('Unix socket path too long; use a shorter TMPDIR');
        }
        [$created, $warning] = NativeCall::attempt(static fn(): bool => mkdir($directory, 0700));
        if (!$created) {
            throw new SocketException($warning ?? 'cannot create private socket directory');
        }
        $this->directory = $directory;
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
        $path = $directory . '/s';
        if (file_exists($path)) {
            unlink($path);
        }
        rmdir($directory);
    }
}
