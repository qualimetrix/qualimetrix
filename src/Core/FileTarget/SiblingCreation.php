<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget;

use Qualimetrix\Core\Path\AbsolutePath;
use Throwable;

/** @internal Opening policy and the private binding required throughout a reservation. */
final readonly class SiblingCreation
{
    public int $pid;
    public ReservedBinding $binding;

    public function __construct(public AbsolutePath $path, public FileIdentity $parent, int $uid)
    {
        $this->pid = self::ownerPid($path->value());
        $this->binding = new ReservedBinding($path->value(), $parent, $uid, $this->pid);
        $this->binding->assertPrivateParent();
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
        $this->binding->assertPrivateParent();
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

    /** @param resource $handle */
    public function verifyPrivate(mixed $handle, ?int $size, ?string $linked): FileIdentity
    {
        $this->binding->assertPrivateParent();
        $path = $this->path->value();
        $names = $linked === null ? [$path] : [$linked, $path];
        // Finish directory reads before sampling either inode. Check the removal target last.
        foreach ($names as $name) {
            $this->binding->requireNames([$name]);
        }

        return $this->binding->verifyHeld($handle, $size, $names);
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
    public function removeAndClose(mixed $handle, ?string $linked): void
    {
        $failure = null;
        try {
            $this->removeSource($handle, $linked);
        } catch (Throwable $error) {
            $failure = $error;
        }
        try {
            $this->close($handle);
        } catch (Throwable $error) {
            throw $failure ?? $error;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @param resource $handle */
    public function close(mixed $handle): void
    {
        [$closed, $warning] = NativeCall::attempt(static fn() => fclose($handle));
        if (!$closed || $warning !== null) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $this->path->value(), 'cannot close reserved file', $warning ?? 'unknown error');
        }
    }

    /** @param resource $handle */
    private function removeSource(mixed $handle, ?string $linked): void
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
