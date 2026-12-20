<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget;

use Qualimetrix\Core\Path\AbsolutePath;

/** @internal Physical observations only; the sibling retains both handle and cleanup authority. */
final readonly class SiblingIdentity
{
    public function __construct(public AbsolutePath $path, private ?FileIdentity $parent) {}

    public static function directoryIdentity(string $directory): ?FileIdentity
    {
        $stat = self::inspect($directory);

        return $stat === false || ($stat['mode'] & 0170000) !== 0040000 ? null : FileIdentity::fromStat($stat);
    }

    public function sameParent(string $name): bool
    {
        $directory = \dirname($this->path->value());
        if (\dirname($name) !== $directory) {
            return false;
        }
        $parent = self::directoryIdentity($directory);

        return $parent !== null && $this->parent?->sameAs($parent) === true;
    }

    /** @param resource $handle */
    public function matchesName(mixed $handle): bool
    {
        $opened = fstat($handle);

        return $opened !== false && self::namesFile($this->path->value(), $opened);
    }

    /** @param resource $handle */
    public function canDiscardReplacement(mixed $handle): bool
    {
        // After an exclusive link the temporary name may legitimately have two links.
        return $this->sameParent($this->path->value()) && $this->matchesName($handle);
    }

    /** @param resource $handle */
    public function matchesReplacement(mixed $handle, string $name, int $size, ?int $mode): bool
    {
        $named = self::inspect($name);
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
        $named = self::inspect($name);

        return $named !== false && FileIdentity::fromStat($named)->sameAs(FileIdentity::fromStat($opened));
    }

    /** @return array<string|int, int>|false */
    private static function inspect(string $name): array|false
    {
        clearstatcache(true, $name);
        [$stat] = NativeCall::attempt(static fn() => lstat($name));

        return $stat;
    }
}
