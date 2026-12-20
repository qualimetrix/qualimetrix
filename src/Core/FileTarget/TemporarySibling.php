<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget;

use LogicException;

use Qualimetrix\Core\Path\AbsolutePath;
use Throwable;

final class TemporarySibling
{
    /** @var resource|null */
    private mixed $handle;

    private bool $reserved = false;
    private bool $replacement = false;
    private bool $consumed = false;

    /** @param resource $handle */
    private function __construct(
        private readonly SiblingIdentity $identity,
        mixed $handle,
        private readonly int $ownerPid,
    ) {
        $this->handle = $handle;
        if (!$identity->matchesName($handle)) {
            $path = $identity->path->value();
            try {
                $this->cleanupLinkedReferent($path);
            } finally {
                $this->discard();
            }
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path, 'temporary file identity changed while opening');
        }
    }

    private function __clone() {}

    public static function create(AbsolutePath $directory, int $mode = 0600): self
    {
        $ownerPid = getmypid();
        if ($ownerPid === false) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $directory->value(), 'cannot determine the temporary owner process');
        }
        $parent = SiblingIdentity::directoryIdentity($directory->value());
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            try {
                $name = '.qmx-' . bin2hex(random_bytes(6));
            } catch (Throwable $error) {
                throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $directory->value(), 'cannot name a temporary file', $error->getMessage());
            }
            $path = AbsolutePath::fromString(rtrim($directory->value(), '/') . '/' . $name);
            $previousMask = umask();
            try {
                umask($previousMask | (0777 & ~$mode));
                [$handle, $openWarning] = NativeCall::attempt(static fn() => fopen($path->value(), 'x+e'));
            } finally {
                umask($previousMask);
            }
            if ($handle !== false) {
                return new self(new SiblingIdentity($path, $parent), $handle, $ownerPid);
            }
            clearstatcache(true, $path->value());
            [$named] = NativeCall::attempt(static fn() => lstat($path->value()));
            if ($named === false) {
                throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $path->value(), 'cannot create a temporary file', self::detail($openWarning));
            }
        }

        throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $directory->value(), 'temporary names collided repeatedly');
    }

    public static function ownsName(string $name): bool
    {
        return preg_match('/^\.qmx-[0-9a-f]{12}$/D', $name) === 1;
    }

    public function path(): AbsolutePath
    {
        return $this->identity->path;
    }

    /** @internal */
    public function trackReplacement(): void
    {
        $this->replacement = true;
    }

    /** @internal A successful rename ends cleanup authority over this name. */
    public function consumeName(): void
    {
        $this->consumed = true;
    }

    /** @internal */
    public function reserve(string $spelling): void
    {
        $this->assertOwner($spelling);
        if ($this->reserved) {
            throw new LogicException('Temporary file already reserved for publication');
        }
        $this->reserved = true;
        $this->verifyName($this->path()->value(), 0, null, $spelling);
    }

    /** @internal */
    public function assertOwner(string $spelling): void
    {
        if ($this->ownerPid !== getmypid() || $this->handle === null) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $spelling, 'temporary file is no longer held by this process');
        }
    }

    /** @internal */
    public function verifyName(string $name, int $size, ?int $mode, string $spelling): void
    {
        $this->assertOwner($spelling);
        if ($this->identity->sameParent($name) !== true) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $spelling, 'replacement directory changed');
        }
        if (!$this->identity->matchesReplacement($this->handle(), $name, $size, $mode)) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $spelling, 'replacement identity, size or mode changed', $name);
        }
    }

    /** @internal */
    public function sealForReading(): void
    {
        $path = $this->path()->value();
        $this->assertOwner($path);
        $writer = $this->handle();
        $this->handle = $this->openReader($path);
        [$closed, $warning] = NativeCall::attempt(static fn() => fclose($writer));
        if (!$closed || $warning !== null) {
            throw new FileTargetFailure(FileTargetFailureKind::PartialWrite, $path, 'cannot close staged writer', self::detail($warning));
        }
    }

    /** @return resource */
    private function openReader(string $path): mixed
    {
        $stat = fstat($this->handle());
        if ($stat === false) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path, 'cannot inspect staged writer');
        }
        $this->verifyName($path, $stat['size'], 0600, $path);
        [$reader, $warning] = NativeCall::attempt(static fn() => fopen($path, 're'));
        if ($reader === false) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $path, 'cannot open staged reader', self::detail($warning));
        }
        try {
            $this->verifyName($path, $stat['size'], 0600, $path);
            if (!$this->identity->matchesReader($reader, $stat)) {
                throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path, 'staged reader differs from writer');
            }
        } catch (Throwable $error) {
            fclose($reader);
            throw $error;
        }

        return $reader;
    }

    /** @return resource */
    public function handle(): mixed
    {
        if ($this->handle === null) {
            throw new LogicException('Temporary file handle has been released');
        }

        return $this->handle;
    }

    /** @return resource */
    public function takeHandle(): mixed
    {
        $handle = $this->handle();
        $this->handle = null;

        return $handle;
    }

    public function cleanupLinkedReferent(string $linkedName): void
    {
        $opened = fstat($this->handle());
        if ($opened === false) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $linkedName, 'cannot inspect linked file for cleanup');
        }
        $referent = SiblingIdentity::linkedReferent($linkedName, $opened);
        if ($referent !== null) {
            [$removed, $warning] = NativeCall::attempt(static fn() => unlink($referent));
            if (!$removed) {
                throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $linkedName, 'cannot remove a referent created through a symbolic link', self::detail($warning));
            }
        }
    }

    public function discard(): void
    {
        if ($this->handle === null) {
            return;
        }
        $handle = $this->takeHandle();
        try {
            if ($this->ownerPid !== getmypid() || $this->consumed) {
                return;
            }
            $owned = $this->replacement ? $this->identity->canDiscardReplacement($handle) : $this->identity->matchesName($handle);
            $path = $this->path()->value();
            if (\is_string($owned)) {
                throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path, 'cannot verify temporary file for cleanup', $owned);
            }
            if (!$owned) {
                return;
            }
            [$removed, $warning] = NativeCall::attempt(static fn() => unlink($path));
            if (!$removed) {
                throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $path, 'cannot remove the temporary file', self::detail($warning));
            }
        } finally {
            if (\is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    private static function detail(?string $warning): string
    {
        return $warning ?? 'unknown error';
    }

    public function __destruct()
    {
        try {
            $this->discard();
        } catch (Throwable) {
            // Only explicit discard can report cleanup failure to the caller.
            return;
        }
    }
}
