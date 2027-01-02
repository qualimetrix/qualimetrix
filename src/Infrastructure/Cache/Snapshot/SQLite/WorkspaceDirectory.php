<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\PrivateGroup\ProcessOwner;
use Qualimetrix\Core\Path\AbsolutePath;
use RuntimeException;

final readonly class WorkspaceDirectory
{
    private function __construct(
        public AbsolutePath $path,
        private FileIdentity $identity,
        public int $uid,
        private int $pid,
    ) {}

    public static function create(string $projectRoot): self
    {
        $pid = getmypid();
        if ($pid === false || \DIRECTORY_SEPARATOR !== '/' || \PHP_INT_SIZE < 8) {
            throw new RuntimeException('Unsupported snapshot workspace platform.');
        }
        [$root, $uid] = self::temporaryRoot($projectRoot);
        $path = $root . '/qmx-' . bin2hex(random_bytes(16));
        // Leave room for the database name and SQLite sidecars under the Unix VFS limit.
        if (\strlen($path) + 48 >= min(512, \PHP_MAXPATHLEN)) {
            throw new RuntimeException('Snapshot scratch path is too long.');
        }
        [$created] = NativeCall::attempt(static fn() => mkdir($path, 0700));
        if (!$created) {
            throw new RuntimeException('Cannot create private snapshot workspace.');
        }
        $stat = self::inspect($path);
        if ($stat['uid'] !== $uid) {
            throw new RuntimeException('Snapshot workspace owner changed.');
        }
        if (($stat['mode'] & 0777) !== 0700) {
            NativeCall::attempt(static fn() => rmdir($path));
            throw new RuntimeException('Expected a private snapshot workspace.');
        }

        return new self(AbsolutePath::fromString($path), FileIdentity::fromStat($stat), $uid, $pid);
    }

    /** @return array{string, int} */
    private static function temporaryRoot(string $projectRoot): array
    {
        clearstatcache(true);
        $root = self::canonical(sys_get_temp_dir());
        $project = self::canonical($projectRoot);
        if (str_starts_with($root . '/', rtrim($project, '/') . '/') || str_contains(strtolower($root) . '/', '/snapshots/')) {
            throw new RuntimeException('Snapshot scratch must be outside the project and history.');
        }
        try {
            $uid = ProcessOwner::effectiveUid($root);
        } catch (FileTargetFailure) {
            throw new RuntimeException('Cannot verify snapshot workspace ownership.');
        }
        self::checkParents($root, $uid, FileIdentity::fromStat(self::inspect($project)));

        return [$root, $uid];
    }

    private static function canonical(string $path): string
    {
        [$resolved] = NativeCall::attempt(static fn() => realpath($path));
        if ($resolved === false || !str_starts_with($path, '/')) {
            throw new RuntimeException('Cannot resolve snapshot workspace roots.');
        }

        return $resolved;
    }

    private static function checkParents(string $root, int $uid, FileIdentity $project): void
    {
        for ($path = $root; ; $path = \dirname($path)) {
            $stat = self::inspect($path);
            $shared = ($stat['mode'] & 0022) !== 0;
            if (!\in_array($stat['uid'], [0, $uid], true) || ($shared && ($stat['mode'] & 01000) === 0)
                || $project->sameAs(FileIdentity::fromStat($stat))) {
                throw new RuntimeException('Unsafe snapshot temporary directory.');
            }
            if ($path === '/') {
                return;
            }
        }
    }

    /** @return array<int|string, int> */
    private static function inspect(string $path): array
    {
        clearstatcache(true, $path);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($stat === false || $warning !== null || $stat['ino'] === 0 || ($stat['mode'] & 0170000) !== 0040000) {
            throw new RuntimeException('Cannot identify snapshot workspace directory.');
        }

        return $stat;
    }

    public function check(): void
    {
        $stat = self::inspect($this->path->value());
        if ($this->pid !== getmypid() || !$this->identity->sameAs(FileIdentity::fromStat($stat))
            || $stat['uid'] !== $this->uid || ($stat['mode'] & 0777) !== 0700) {
            throw new RuntimeException('Snapshot workspace changed.');
        }
    }

    /** @return array<int, string> */
    public function otherEntries(string $image): array
    {
        $path = $this->path->value();
        [$entries, $warning] = NativeCall::attempt(static function () use ($path) {
            $directory = opendir($path);
            if ($directory === false) {
                return false;
            }
            try {
                $entries = [];
                while (($entry = readdir($directory)) !== false) {
                    $entries[] = $entry;
                    if (\count($entries) > 4) {
                        return false;
                    }
                }

                return $entries;
            } finally {
                closedir($directory);
            }
        });
        if ($entries === false || $warning !== null || !\in_array($image, $entries, true)) {
            throw new RuntimeException('Cannot inspect snapshot workspace.');
        }

        return array_diff($entries, ['.', '..', $image]);
    }

    public function remove(): void
    {
        $this->check();
        [$removed] = NativeCall::attempt(fn() => rmdir($this->path->value()));
        if (!$removed) {
            throw new RuntimeException('Cannot remove snapshot workspace.');
        }
    }
}
