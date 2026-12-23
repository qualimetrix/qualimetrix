<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\Path\AbsolutePath;
use RuntimeException;

/** Project-local names only. The caller holds the project lock. */
final readonly class Catalog
{
    private const string SUFFIX = '[0-9a-f]{64}-[0-9a-f]{64}-(?:Automatic|Explicit|Pin)-'
        . '([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}-[0-9]{2}Z-[0-9a-f]{12}-[0-9a-f]{32})\.qmx';

    private function __construct(private int $maximum, private ?string $match, private ?FileIdentity $identity) {}

    public static function publicationId(string $suffix): string
    {
        if (preg_match('/\A' . self::SUFFIX . '\z/', $suffix, $parts) !== 1) {
            throw new RuntimeException('Invalid snapshot filename.');
        }

        return $parts[1];
    }

    /** @return list<string> */
    private static function names(AbsolutePath $directory): array
    {
        [$names, $warning] = NativeCall::attempt(static fn() => scandir($directory->value(), \SCANDIR_SORT_NONE));
        if ($names === false || $warning !== null) {
            throw new RuntimeException('Cannot list snapshot files.');
        }

        return $names;
    }

    public static function scan(AbsolutePath $directory, string $id): self
    {
        $orders = [];
        $maximum = 0;
        $match = null;
        $identity = null;
        foreach (self::names($directory) as $name) {
            if (preg_match('/\A([1-9][0-9]*)-' . self::SUFFIX . '\z/', $name, $parts) !== 1) {
                continue;
            }
            $order = (int) $parts[1];
            if ((string) $order !== $parts[1] || isset($orders[$order])) {
                throw new RuntimeException('Invalid or ambiguous snapshot order.');
            }
            $path = $directory->value() . '/' . $name;
            clearstatcache(true, $path);
            [$stat] = NativeCall::attempt(static fn() => lstat($path));
            $file = FileIdentity::ofRegularFile($stat);
            if ($file === null) {
                throw new RuntimeException('Expected a regular snapshot file.');
            }
            $orders[$order] = true;
            $maximum = max($maximum, $order);
            if ($parts[2] === $id) {
                if ($match !== null) {
                    throw new RuntimeException('Ambiguous snapshot ID.');
                }
                $match = $path;
                $identity = $file;
            }
        }

        return new self($maximum, $match, $identity);
    }

    /** @return array{string, iterable<string>} */
    public function open(): array
    {
        if ($this->match === null || $this->identity === null) {
            throw new RuntimeException('Snapshot not found.');
        }

        return [explode('-', basename($this->match), 2)[1], SnapshotInput::open($this->match, $this->identity)];
    }

    public function nextOrder(): int
    {
        if ($this->match !== null || $this->maximum === \PHP_INT_MAX) {
            throw new RuntimeException('Snapshot ID already exists or publication order exhausted.');
        }

        return $this->maximum + 1;
    }
}
