<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\PendingImageInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Root\DefaultCacheDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageBudget;
use RuntimeException;

/** @phpstan-import-type Descriptor from ProjectFilesInterface */
final readonly class ProjectFiles implements ProjectFilesInterface
{
    // Allow 10,000 ordinary descriptors while bounding unvalidated last lines.
    private const int MAX_TERMINAL_BYTES = 16_777_216;

    private ProjectDirectory $directory;

    /**
     * An existing key selects one enumerated history for explicit clearing only.
     *
     * @param (Closure(Closure(): void): (Closure(): void))|null $registerExhaustion
     */
    public function __construct(
        private AbsolutePath $projectRoot,
        ?AbsolutePath $cacheDirectory,
        private ?string $existingKey = null,
        private ?Closure $registerExhaustion = null,
    ) {
        $this->directory = new ProjectDirectory(
            $projectRoot,
            $cacheDirectory ?? DefaultCacheDirectory::for(getenv(), \PHP_OS_FAMILY),
            $existingKey,
        );
    }

    public function projectKey(): string
    {
        return $this->directory->key;
    }

    /** @param Closure(FileIdentity): void $protect */
    public function protect(Closure $protect): void
    {
        if (!$this->directory->exists()) {
            return;
        }
        $directory = $this->directory->path;
        $names = Catalog::names($directory);
        $incomplete = false;
        foreach ($names as $index => $name) {
            $file = $directory->value() . '/' . $name;
            clearstatcache(true, $file);
            [$stat, $warning] = NativeCall::attempt(static fn() => lstat($file));
            if ($stat === false || $warning !== null) {
                unset($names[$index]);
                $incomplete = true;
                continue;
            }
            $identity = FileIdentity::ofRegularFile($stat);
            if ($identity !== null) {
                $protect($identity);
            } elseif (($stat['mode'] & 0170000) === 0100000) {
                throw new RuntimeException('Cannot identify a snapshot file.');
            }
        }
        // A writer may have discarded its temporary name since the listing.
        if ($incomplete && array_diff(Catalog::names($directory), $names) !== []) {
            throw new RuntimeException('Cannot inspect snapshot files.');
        }
    }

    public function beginImage(): PendingImageInterface
    {
        if ($this->existingKey !== null) {
            throw new RuntimeException('Cannot publish to a project selected for cache clearing.');
        }
        $this->directory->check(true);

        return PendingImage::begin($this->directory, $this->projectRoot->value(), $this->registerExhaustion);
    }

    public function hold(string $id): Closure
    {
        return $this->single($id, 'strict');
    }

    public function holdForQuery(string $id): Closure
    {
        return $this->single($id, 'query');
    }

    /**
     * @param 'strict'|'query' $mode
     *
     * @return Closure(string): ImageSessionInterface
     */
    private function single(string $id, string $mode): Closure
    {
        return $this->directory->locked(false, fn() => $this->held(
            Catalog::scan($this->directory->path, $id),
            $id,
            mode: $mode,
        ));
    }

    public function holdPair(string $left, string $right): array
    {
        return $this->directory->locked(false, function () use ($left, $right): array {
            $entries = Catalog::entries($this->directory->path);

            $ceiling = ImageBudget::ceiling();

            return [
                $this->held(Catalog::select($entries, $left), $left, $ceiling),
                $this->held(Catalog::select($entries, $right), $right, $ceiling),
            ];
        });
    }

    /**
     * @param 'strict'|'query' $mode
     *
     * @return Closure(string): ImageSessionInterface
     */
    private function held(Catalog $catalog, string $id, ?int $ceiling = null, string $mode = 'strict'): Closure
    {
        $input = new HeldImage($catalog->openImage($mode === 'query'), $this->projectRoot->value(), $id, $this->registerExhaustion, $ceiling, $mode);

        return $input->open(...);
    }

    public function latest(string $scope, string $build): array|string
    {
        if (!$this->hasHistory()) {
            return 'missing';
        }

        return $this->directory->locked(false, function () use ($scope, $build): array|string {
            $selection = Catalog::latest($this->directory->path, $scope, $build);
            if (\is_string($selection)) {
                return $selection;
            }
            [$id, $catalog] = $selection;

            return [$id, $this->held($catalog, $id)];
        });
    }

    public function inventory(): array
    {
        if (!$this->hasHistory()) {
            return [];
        }
        [$parent, $entries] = $this->directory->locked(false, fn() => [
            ProjectDirectory::identity($this->directory->path->value()),
            Catalog::entries($this->directory->path),
        ]);
        $inventory = [];
        $remaining = self::MAX_TERMINAL_BYTES;
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        foreach ($entries as $order => [$path, , $identity]) {
            self::requireHeadroom($limit);
            try {
                $terminal = $identity === null ? null : SnapshotInput::terminal($path, $identity, $parent);
            } catch (RuntimeException) {
                $terminal = null;
            }
            $remaining -= \strlen($terminal ?? '');
            if ($remaining < 0) {
                throw new RuntimeException('Exceeded the 16 MiB snapshot inventory terminal limit.');
            }
            $inventory[$order] = [
                'suffix' => explode('-', basename($path), 2)[1],
                'terminal' => $terminal,
                'device' => $identity->device ?? 0,
                'inode' => $identity->inode ?? 0,
            ];
        }

        return $inventory;
    }

    /** Leave room for the next read and for reporting a maintenance failure. */
    private static function requireHeadroom(int $limit): void
    {
        if ($limit > 0 && $limit - memory_get_usage(true) <= 8_388_608) {
            throw new RuntimeException('Insufficient snapshot inventory memory. Check PHP memory_limit.');
        }
    }

    private function hasHistory(): bool
    {
        if (!$this->directory->exists()) {
            return false;
        }
        $path = $this->directory->path;
        // A first, interrupted writer can leave only a temporary sibling and no lock.
        return file_exists($path->value() . '/.lock') || is_link($path->value() . '/.lock') || Catalog::entries($path) !== [];
    }

    public function remove(array $entries): int
    {
        if ($entries === []) {
            return 0;
        }

        return $this->directory->locked(false, function () use ($entries): int {
            $parent = ProjectDirectory::identity($this->directory->path->value());
            $removed = 0;
            foreach (Catalog::entries($this->directory->path) as $order => [$path, , $identity]) {
                $entry = $entries[$order] ?? null;
                if ($entry !== null && $identity !== null && self::removeSelected($path, $identity, $parent, $entry)) {
                    ++$removed;
                }
            }

            return $removed;
        });
    }

    /** @param Descriptor $entry */
    private static function removeSelected(string $path, FileIdentity $identity, FileIdentity $parent, array $entry): bool
    {
        if ($entry['terminal'] === null || $identity->device !== $entry['device'] || $identity->inode !== $entry['inode']
            || explode('-', basename($path), 2)[1] !== $entry['suffix']
        ) {
            return false;
        }
        try {
            return SnapshotInput::remove($path, $identity, $parent, $entry['terminal']);
        } catch (RuntimeException) {
            return false;
        }
    }

    public function sweepTemporary(int $now): array
    {
        if (!$this->directory->exists() || !TemporarySweep::hasCandidates($this->directory->path)) {
            return ['removed' => 0, 'skipped' => 0];
        }

        return $this->directory->locked(true, fn() => TemporarySweep::run($this->directory->path, $now));
    }
}
