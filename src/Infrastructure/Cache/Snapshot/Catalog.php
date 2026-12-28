<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\Path\AbsolutePath;
use RuntimeException;

/**
 * Project-local names only. Selection and publication require the project lock.
 *
 * @phpstan-type Entry array{string, string, ?FileIdentity}
 */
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
    public static function names(AbsolutePath $directory): array
    {
        [$names, $warning] = NativeCall::attempt(static fn() => scandir($directory->value(), \SCANDIR_SORT_NONE));
        if ($names === false || $warning !== null) {
            throw new RuntimeException('Cannot list snapshot files.');
        }

        return $names;
    }

    /** @return list<string> Only explicit cache clearing enumerates other projects. */
    public static function projectKeys(SnapshotRoot $root): array
    {
        if (!$root->inspect(false)) {
            return [];
        }

        return array_values(array_filter(self::names($root->snapshots), SnapshotRoot::isProjectKey(...)));
    }

    public static function scan(AbsolutePath $directory, string $id): self
    {
        return self::select(self::entries($directory), $id);
    }

    /** @return array<int, Entry> */
    public static function entries(AbsolutePath $directory): array
    {
        $entries = [];
        $ids = [];
        foreach (self::names($directory) as $name) {
            if (preg_match('/\A([1-9][0-9]*)-' . self::SUFFIX . '\z/', $name, $parts) !== 1) {
                continue;
            }
            $order = (int) $parts[1];
            if ((string) $order !== $parts[1] || isset($entries[$order])) {
                throw new RuntimeException('Invalid or ambiguous snapshot order.');
            }
            if (isset($ids[$parts[2]])) {
                throw new RuntimeException('Ambiguous snapshot ID.');
            }
            $ids[$parts[2]] = true;
            $path = $directory->value() . '/' . $name;
            clearstatcache(true, $path);
            [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
            $entries[$order] = [$path, $parts[2], $warning === null ? FileIdentity::ofRegularFile($stat) : null];
        }
        ksort($entries);

        return $entries;
    }

    /** @param array<int, Entry> $entries */
    public static function select(array $entries, string $id): self
    {
        $match = null;
        $identity = null;
        foreach ($entries as [$path, $candidate, $file]) {
            if ($file === null) {
                throw new RuntimeException('Expected a regular snapshot file.');
            }
            if ($candidate === $id) {
                $match = $path;
                $identity = $file;
            }
        }

        return new self(array_key_last($entries) ?? 0, $match, $identity);
    }

    /** @return array{string, array{string, iterable<string>}}|'missing'|'incompatible' */
    public static function latest(AbsolutePath $directory, string $scope, string $build): array|string
    {
        $entries = self::entries($directory);
        $id = null;
        $miss = 'missing';
        foreach ($entries as [$path, $candidate]) {
            [, $candidateScope, $candidateBuild] = explode('-', basename($path), 4);
            if ($scope !== $candidateScope) {
                continue;
            }
            $miss = 'incompatible';
            if ($build === $candidateBuild) {
                $id = $candidate;
            }
        }

        return $id === null ? $miss : [$id, self::select($entries, $id)->open()];
    }

    /** @return array{string, iterable<string>} */
    public function open(): array
    {
        [$path, $identity] = $this->selected();

        return [explode('-', basename($path), 2)[1], SnapshotInput::open($path, $identity)];
    }

    /** @return array{string, iterable<string>} */
    public function openImage(): array
    {
        [$path, $identity] = $this->selected();

        return [explode('-', basename($path), 2)[1], SnapshotInput::image($path, $identity)];
    }

    /** @return array{string, FileIdentity} */
    private function selected(): array
    {
        if ($this->match === null || $this->identity === null) {
            throw new RuntimeException('Snapshot not found.');
        }

        return [$this->match, $this->identity];
    }

    public function nextOrder(): int
    {
        if ($this->match !== null || $this->maximum === \PHP_INT_MAX) {
            throw new RuntimeException('Snapshot ID already exists or publication order exhausted.');
        }

        return $this->maximum + 1;
    }
}
