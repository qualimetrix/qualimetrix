<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\PendingFileInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Root\DefaultCacheDirectory;
use RuntimeException;

final readonly class ProjectFiles implements ProjectFilesInterface
{
    private ProjectDirectory $directory;

    public function __construct(AbsolutePath $projectRoot, ?AbsolutePath $cacheDirectory)
    {
        $this->directory = new ProjectDirectory(
            $projectRoot,
            $cacheDirectory ?? DefaultCacheDirectory::for(getenv(), \PHP_OS_FAMILY),
        );
    }

    public function projectKey(): string
    {
        return $this->directory->key;
    }

    /** @param Closure(FileIdentity): void $protect */
    public function protect(Closure $protect): void
    {
        $path = $this->directory->path->value();
        if (!is_dir($path)) {
            return;
        }
        $this->directory->check(false);
        [$names] = NativeCall::attempt(static fn() => scandir($path, \SCANDIR_SORT_NONE));
        if ($names === false) {
            throw new RuntimeException('Cannot inspect snapshot files.');
        }
        foreach ($names as $name) {
            $file = $path . '/' . $name;
            clearstatcache(true, $file);
            [$stat] = NativeCall::attempt(static fn() => lstat($file));
            $identity = FileIdentity::ofRegularFile($stat);
            if ($identity !== null) {
                $protect($identity);
            }
        }
    }

    public function begin(): PendingFileInterface
    {
        $this->directory->check(true);

        return new PendingFile($this->directory, StagedReplacement::create($this->directory->path));
    }

    public function read(string $id): array
    {
        return $this->directory->locked(false, fn() => Catalog::scan($this->directory->path, $id)->open());
    }
}
