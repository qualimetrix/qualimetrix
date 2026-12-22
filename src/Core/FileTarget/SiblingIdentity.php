<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget;

use Qualimetrix\Core\Path\AbsolutePath;

/** @internal Physical observations only; the sibling retains both handle and cleanup authority. */
final readonly class SiblingIdentity
{
    public function __construct(public AbsolutePath $path, private FileIdentity|string $parent) {}

    /** A string retains the cause of an unusable observation until cleanup. */
    public static function directoryIdentity(string $directory): FileIdentity|string
    {
        [$stat, $warning] = self::inspect($directory);

        return $stat === false || $stat['ino'] === 0 ? ($warning ?? 'unusable directory identity') : FileIdentity::fromStat($stat);
    }

    public function sameParent(string $name): bool|string
    {
        $directory = \dirname($this->path->value());
        if (\is_string($this->parent)) {
            return $this->parent;
        }
        $parent = self::directoryIdentity($directory);
        if (\is_string($parent)) {
            return $parent;
        }

        return \dirname($name) === $directory && $parent->type === 0040000 && $this->parent->sameAs($parent);
    }

    /** @param resource $handle */
    public function matchesName(mixed $handle): bool
    {
        $opened = fstat($handle);

        return $opened !== false && self::namesFile($this->path->value(), $opened);
    }

    public static function heldIdentity(mixed $handle): FileIdentity|string
    {
        if (!\is_resource($handle)) {
            return 'temporary file handle was closed';
        }
        [$stat, $warning] = NativeCall::attempt(static fn() => fstat($handle));

        return FileIdentity::ofRegularFile($stat) ?? $warning ?? 'unusable temporary file handle identity';
    }

    /**
     * @param resource $handle
     *
     * @return bool|string True for an owned name, false for a proven substitution or absence, otherwise the inspection failure.
     */
    public function canDiscardReplacement(mixed $handle): bool|string
    {
        $name = $this->path->value();
        $parent = $this->sameParent($name);
        if ($parent !== true) {
            return $parent;
        }
        $opened = self::heldIdentity($handle);
        if (\is_string($opened)) {
            return $opened;
        }
        [$named, $warning] = self::inspect($name);
        if ($named === false) {
            return $this->missingName($name, $warning);
        }
        // After an exclusive link the temporary name may legitimately have two links.
        return $named['ino'] === 0 ? ($warning ?? 'unusable temporary name identity') : $opened->sameAs(FileIdentity::fromStat($named));
    }

    /** @param resource $handle */
    public function ownsReplacement(mixed $handle): bool
    {
        $owned = $this->canDiscardReplacement($handle);
        if (\is_string($owned)) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $this->path->value(), 'cannot verify temporary file for cleanup', $owned);
        }

        return $owned;
    }

    private function missingName(string $name, ?string $warning): false|string
    {
        [$present, $failure] = self::listed($name);
        $parent = $this->sameParent($name);
        if ([$present, $failure, $parent] === [false, null, true]) {
            return false;
        }

        return implode('; ', array_filter([$warning ?? 'cannot inspect temporary name', $failure, $parent], \is_string(...)));
    }

    /** @return array{?bool, ?string} A failed open cannot establish absence. */
    private static function listed(string $name): array
    {
        return NativeCall::attempt(static function () use ($name): ?bool {
            $directory = opendir(\dirname($name));
            if ($directory === false) {
                return null;
            }
            try {
                $leaf = basename($name);
                while (($entry = readdir($directory)) !== false) {
                    if ($entry === $leaf) {
                        return true;
                    }
                }
                return false;
            } finally {
                closedir($directory);
            }
        });
    }

    /** @param resource $handle */
    public function matchesReplacement(mixed $handle, string $name, int $size, ?int $mode): bool
    {
        [$named] = self::inspect($name);
        $opened = fstat($handle);

        return $named !== false && $opened !== false
            && FileIdentity::ofRegularFile($opened)?->sameAs(FileIdentity::fromStat($named)) === true
            && $this->matchesMetadata($name, $named, $size, $mode)
            && $this->matchesMetadata($name, $opened, $size, $mode);
    }

    /**
     * @param resource $reader
     * @param array<string|int, int> $writer
     */
    public function matchesReader(mixed $reader, array $writer): bool
    {
        $read = fstat($reader);

        return $read !== false && FileIdentity::fromStat($writer)->sameAs(FileIdentity::fromStat($read))
            && $this->matchesMetadata($this->path->value(), $read, $writer['size'], 0600);
    }

    /** @param array<string|int, int> $opened */
    public static function linkedReferent(string $linkedName, array $opened): ?string
    {
        clearstatcache(true, $linkedName);
        [$link] = NativeCall::attempt(static fn() => readlink($linkedName));
        if ($link === false) {
            return null;
        }
        $referent = str_starts_with($link, '/') ? $link : \dirname($linkedName) . '/' . $link;

        return self::namesFile($referent, $opened) ? $referent : null;
    }

    /** @param array<string|int, int> $stat */
    private function matchesMetadata(string $name, array $stat, int $size, ?int $mode): bool
    {
        return $stat['size'] === $size
            && ($mode === null || ($stat['mode'] & 07777) === $mode)
            && ($name !== $this->path->value() || $stat['nlink'] === 1);
    }

    /** @param array<string|int, int> $opened */
    private static function namesFile(string $name, array $opened): bool
    {
        [$named] = self::inspect($name);

        return $named !== false && FileIdentity::fromStat($named)->sameAs(FileIdentity::fromStat($opened));
    }

    /** @return array{array<string|int, int>|false, ?string} */
    private static function inspect(string $name): array
    {
        clearstatcache(true, $name);

        return NativeCall::attempt(static fn() => lstat($name));
    }
}
