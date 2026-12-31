<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Selection;

use Qualimetrix\Core\Path\AbsolutePath;
use SplFileInfo;

/** Reconcile Composer's physical roots with the walk and the winning candidates. */
final readonly class DeclaredRoots
{
    /**
     * @param array<string, string|null>|null $files Physical file to published regular name; null collection means an unaccounted root.
     * @param list<string> $unavailablePrefixes
     */
    private function __construct(private ?array $files, public array $unavailablePrefixes) {}

    /**
     * @param list<array{target: string, path: AbsolutePath}> $targets
     * @param array<string, true> $visited
     * @param list<string> $unavailablePrefixes
     */
    public static function observed(AbsolutePath $root, array $targets, array $visited, array $unavailablePrefixes): self
    {
        $files = [];
        foreach ($targets as $row) {
            $path = $row['path'];
            $physical = $path->value();
            if (isset($visited['run:' . $physical]) || isset($visited['outside:' . $physical])) {
                continue;
            }
            if (self::surveyed($physical, $visited)) {
                continue;
            }
            if (!$path->isFile()) {
                // A prefix match against a selected directory cannot prove traversal.
                return new self(null, $unavailablePrefixes);
            }
            if (str_ends_with(rtrim($row['target'], '/'), '.php') || str_ends_with($physical, '.php')) {
                $files[$physical] = $path->tryRelativizeTo($root)?->value();
            }
        }

        return new self($files, $unavailablePrefixes);
    }

    /** @param array<string, true> $visited */
    private static function surveyed(string $path, array $visited): bool
    {
        if (!str_ends_with($path, '.php') && !is_dir($path)) {
            return false;
        }
        while (true) {
            if (isset($visited['removed:' . $path])) {
                return true;
            }
            $parent = \dirname($path);
            if ($parent === $path) {
                return false;
            }
            $path = $parent;
        }
    }

    /** @param list<string> $targets Physical identities that need a winning candidate, not just a survey. */
    public function requiresAll(array $targets): bool
    {
        foreach ($targets as $target) {
            if (!\array_key_exists($target, $this->files ?? [])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, SplFileInfo> $candidates Published before generated filtering.
     * @param array<string, string|false> $aliases
     */
    public function coveredBy(array $candidates, array $aliases): bool
    {
        if ($this->files === null) {
            return false;
        }
        $pending = $this->files;
        foreach ($aliases as $name => $target) {
            if ($target !== false && isset($candidates[$name])) {
                unset($pending[$target]);
            }
        }
        foreach ($pending as $name) {
            if ($name === null || !isset($candidates[$name]) || isset($aliases[$name])) {
                return false;
            }
        }

        return true;
    }
}
