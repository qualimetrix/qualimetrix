<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget;

use Qualimetrix\Core\Path\AbsolutePath;
use Throwable;

/** @internal Opening policy and the private binding required throughout a reservation. */
final readonly class SiblingCreation
{
    public int $pid;

    public function __construct(public AbsolutePath $path, public FileIdentity $parent, private int $uid)
    {
        $this->pid = self::ownerPid($path->value());
        $this->assertPrivateParent();
    }

    /** @return array{SiblingIdentity, resource, int} */
    public static function random(AbsolutePath $directory, int $mode): array
    {
        $ownerPid = self::ownerPid($directory->value());
        $parent = SiblingIdentity::directoryIdentity($directory->value());
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            try {
                $name = '.qmx-' . bin2hex(random_bytes(6));
            } catch (Throwable $error) {
                throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $directory->value(), 'cannot name a temporary file', $error->getMessage());
            }
            $path = AbsolutePath::fromString(rtrim($directory->value(), '/') . '/' . $name);
            [$handle, $warning] = self::open($path->value(), $mode);
            if ($handle !== false) {
                return [new SiblingIdentity($path, $parent), $handle, $ownerPid];
            }
            clearstatcache(true, $path->value());
            [$named] = NativeCall::attempt(static fn() => lstat($path->value()));
            if ($named === false) {
                throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $path->value(), 'cannot create a temporary file', $warning ?? 'unknown error');
            }
        }

        throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $directory->value(), 'temporary names collided repeatedly');
    }

    /** @return resource */
    public function exclusive(): mixed
    {
        $path = $this->path->value();
        $this->assertPrivateParent();
        if ($this->pid !== getmypid() || (umask() & 0600) !== 0) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $path, 'incompatible process or umask for reserved file');
        }
        [$handle, $warning] = self::open($path, 0600);
        if ($handle === false || $warning !== null) {
            if ($handle !== false) {
                fclose($handle);
            }
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $path, 'cannot create reserved file', $warning ?? 'unknown error');
        }

        return $handle;
    }

    private function assertPrivateParent(): void
    {
        $directory = \dirname($this->path->value());
        clearstatcache(true);
        [$real, $failure] = NativeCall::attempt(static fn() => realpath($directory));
        $stat = self::inspect($directory);
        if ($failure !== null || $real !== $directory || $stat['ino'] === 0
            || [$stat['mode'], $stat['uid'], posix_geteuid()] !== [0040700, $this->uid, $this->uid]
            || !$this->parent->sameAs(FileIdentity::fromStat($stat))) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $directory, 'reserved directory changed or is not private');
        }
    }

    /** @param resource $handle */
    public function verifyPrivate(mixed $handle, ?int $size, ?string $linked): FileIdentity
    {
        $this->assertPrivateParent();
        $path = $this->path->value();
        $names = $linked === null ? [$path] : [$linked, $path];
        // Finish directory reads before sampling either inode. Check the removal target last.
        self::assertListed($names);
        $this->assertPrivateParent();
        [$opened, $warning] = NativeCall::attempt(static fn() => fstat($handle));
        if ($warning !== null || $opened === false || $opened['ino'] === 0) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path, 'cannot inspect reserved descriptor');
        }
        $expected = [$this->parent->device, $opened['ino'], 0100600, $this->uid, \count($names), $size ?? $opened['size']];
        self::assertFile($opened, $expected, $path);
        foreach ($names as $name) {
            self::assertFile(self::inspect($name), $expected, $name);
        }
        if ($this->pid !== getmypid()) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path, 'reserved owner changed');
        }

        return FileIdentity::fromStat($opened);
    }

    /** @param list<string> $names */
    private static function assertListed(array $names): void
    {
        foreach ($names as $name) {
            if (SiblingIdentity::listed($name) !== [true, null]) {
                throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $name, 'reserved spelling changed');
            }
        }
    }

    /**
     * @param array<string|int, int> $stat
     * @param list<int> $expected
     */
    private static function assertFile(array $stat, array $expected, string $path): void
    {
        if ([$stat['dev'], $stat['ino'], $stat['mode'], $stat['uid'], $stat['nlink'], $stat['size']] !== $expected) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path, 'reserved file changed');
        }
    }

    /** @return array<string|int, int> */
    private static function inspect(string $path): array
    {
        clearstatcache(true, $path);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($warning !== null || $stat === false) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path, 'cannot inspect reserved name', $warning ?? 'unknown error');
        }

        return $stat;
    }

    private static function ownerPid(string $path): int
    {
        $pid = getmypid();
        if ($pid === false) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $path, 'cannot determine the temporary owner process');
        }

        return $pid;
    }

    /** @param resource $handle */
    public static function cleanupLinkedReferent(mixed $handle, string $linkedName): void
    {
        $opened = fstat($handle);
        if ($opened === false) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $linkedName, 'cannot inspect linked file for cleanup');
        }
        $referent = SiblingIdentity::linkedReferent($linkedName, $opened);
        if ($referent !== null) {
            [$removed, $warning] = NativeCall::attempt(static fn() => unlink($referent));
            if (!$removed) {
                throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $linkedName, 'cannot remove a referent created through a symbolic link', $warning ?? 'unknown error');
            }
        }
    }

    /** @param resource $handle */
    public function removeSource(mixed $handle, ?string $linked): void
    {
        $this->verifyPrivate($handle, null, $linked);
        $path = $this->path->value();
        [$removed, $warning] = NativeCall::attempt(static fn() => unlink($path));
        if (!$removed || $warning !== null) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $path, 'cannot remove reserved file', $warning ?? 'unknown error');
        }
    }

    /** @return array{resource|false, ?string} */
    private static function open(string $path, int $mode): array
    {
        $previousMask = umask();
        try {
            umask($previousMask | (0777 & ~$mode));

            return NativeCall::attempt(static fn() => fopen($path, 'x+e'));
        } finally {
            umask($previousMask);
        }
    }
}
