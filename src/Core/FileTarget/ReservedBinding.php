<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget;

/** @internal The literal names and physical facts bound to a private stage. */
final readonly class ReservedBinding
{
    private const int MAX_READS = 16_384;

    public function __construct(
        private string $source,
        private FileIdentity $parent,
        private int $uid,
        private int $pid,
    ) {}

    public function assertPrivateParent(): void
    {
        $directory = \dirname($this->source);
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
    public function beforeRename(mixed $handle, int $size, string $target, ?FileIdentity $original): void
    {
        $this->assertPrivateParent();
        $this->requireNames([$this->source, $target]);
        $stage = $this->verifyHeld($handle, $size, [$this->source]);
        $destination = self::inspect($target);
        $current = FileIdentity::ofRegularFile($destination);
        if ($current === null || $current->sameAs($stage) || $original?->sameAs($current) !== true) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $target, 'reserved destination changed');
        }
        self::assertFile($destination, [$this->parent->device, $original->inode, 0100600, $this->uid, 1, $destination['size']], $target);
    }

    /** @param resource $handle */
    public function afterRename(mixed $handle, int $size, string $target): void
    {
        $this->assertPrivateParent();
        $this->requireNames([$target]);
        $this->verifyHeld($handle, $size, [$target]);
    }

    /**
     * @param resource $handle
     * @param non-empty-list<string> $names
     */
    public function verifyHeld(mixed $handle, ?int $size, array $names): FileIdentity
    {
        $this->assertPrivateParent();
        [$opened, $warning] = NativeCall::attempt(static fn() => fstat($handle));
        if ($warning !== null || $opened === false || $opened['ino'] === 0) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $this->source, 'cannot inspect reserved descriptor');
        }
        $expected = [$this->parent->device, $opened['ino'], 0100600, $this->uid, \count($names), $size ?? $opened['size']];
        self::assertFile($opened, $expected, $this->source);
        foreach ($names as $name) {
            self::assertFile(self::inspect($name), $expected, $name);
        }
        if ($this->pid !== getmypid()) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $this->source, 'reserved owner changed');
        }

        return FileIdentity::fromStat($opened);
    }

    /** @param non-empty-list<string> $names */
    public function requireNames(array $names): void
    {
        $directory = \dirname($this->source);
        [$found, $warning] = NativeCall::attempt(static function () use ($names, $directory): bool {
            $stream = opendir($directory);
            if ($stream === false) {
                return false;
            }
            try {
                $missing = [];
                foreach ($names as $name) {
                    $missing[':' . basename($name)] = true;
                }
                for ($i = 0; $i < self::MAX_READS; ++$i) {
                    $name = readdir($stream);
                    if ($name === false) {
                        break;
                    }
                    unset($missing[':' . $name]);
                    if ($missing === []) {
                        return true;
                    }
                }

                return false;
            } finally {
                closedir($stream);
            }
        });
        if (!$found || $warning !== null) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $directory, 'cannot establish exact reserved spelling');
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
}
