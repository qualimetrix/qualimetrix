<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Contract;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
use RuntimeException;

/** Snapshot storage must be resolvable even with the project configuration removed. */
final class SnapshotLocation
{
    /** @param Closure(FileIdentity): void $protect */
    public static function open(?string $directory, Closure $protect): ProjectFilesInterface
    {
        $cwd = getcwd();
        if ($cwd === false || realpath($cwd) === false) {
            throw new RuntimeException('Cannot resolve the project root.');
        }
        $root = AbsolutePath::fromString($cwd);
        $cache = $directory === null ? null : PathFactory::fromCliArgument($directory, $root);
        $files = new ProjectFiles($root, $cache);
        $files->protect($protect);

        return $files;
    }
}
