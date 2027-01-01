<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\EntryKind;
use Qualimetrix\Analysis\Run\Source\SourceStat;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\Path\AbsolutePath;

/**
 * Walk the union once, independently of authored exclusions and Composer.
 *
 * @phpstan-import-type Sample from SourceStat
 */
final class RootSurvey
{
    /** @var array<string, RootRoute> */
    private array $routes = [];
    /** @var array<string, FileIdentity> */
    private array $directories = [];
    /** @var array<string, Sample> */
    private array $files = [];
    /** @var array<string, Sample> */
    private array $fileAncestors = [];
    /** @var array<string, string> */
    private array $gaps = [];

    private function __construct(private readonly EntryInspector $inspector, private readonly InventoryBudget $budget) {}

    /** @param list<string> $roots Canonical directory names from the installed views. */
    public static function capture(AbsolutePath $project, array $roots, InventoryBudget $budget = new InventoryBudget()): RootInventory
    {
        $survey = new self(new EntryInspector(), $budget);
        $routes = self::routes($project, $roots, $budget);
        if ($routes === null) {
            $survey->gaps['.'] = 'Required root routes exceeded the inventory budget.';
        } elseif ($roots !== []) {
            $survey->routes = $routes;
            $survey->directory($project->value(), '.', $routes['.']);
        }

        return new RootInventory($survey->directories, $survey->files, $survey->gaps, $routes, $survey->fileAncestors);
    }

    /**
     * @param list<string> $roots
     *
     * @return array<string, RootRoute>|null
     */
    private static function routes(AbsolutePath $project, array $roots, InventoryBudget $budget): ?array
    {
        $routes = [];
        foreach ($roots as $root) {
            $path = $root;
            while (!isset($routes[$path])) {
                if (!$budget->admit($project->value(), $path)) {
                    return null;
                }
                $routes[$path] = RootRoute::Ancestor;
                if ($path === '.') {
                    break;
                }
                $path = \dirname($path);
            }
            $routes[$root] = RootRoute::Subtree;
        }

        return $routes;
    }

    private function directory(string $path, string $relative, RootRoute $route): void
    {
        $identity = self::directoryIdentity($path);
        if ($identity === null) {
            $this->gaps[$relative] = 'Directory identity could not be established.';
            return;
        }
        $names = $this->inspector->listBounded($path, fn(string $name): bool => $this->budget->admit($path, $name));
        if ($names === null || !$this->budget->hasHeadroom()) {
            $this->gaps[$relative] = 'Directory listing failed or exceeded the required root budget.';
            return;
        }
        $this->directories[$relative] = $identity;
        $this->children($path, $relative, $route, $names);
        if (self::directoryIdentity($path)?->sameAs($identity) !== true) {
            $this->gaps[$relative] = 'Directory changed during enumeration.';
        }
    }

    /** @param list<string> $names */
    private function children(string $path, string $relative, RootRoute $route, array $names): void
    {
        foreach ($names as $name) {
            $child = $relative === '.' ? $name : $relative . '/' . $name;
            $next = $route === RootRoute::Subtree ? $route : ($this->routes[$child] ?? null);
            if ($next !== null && !EntryInspector::reservedName($name)) {
                $this->visit(rtrim($path, '/') . '/' . $name, $child, $next, $route);
            }
        }
    }

    private function visit(string $path, string $relative, RootRoute $route, RootRoute $parent): void
    {
        if (!$this->budget->hasHeadroom()) {
            $this->gaps[$relative] = 'Insufficient memory for the required root observation.';
            return;
        }
        $kind = $this->inspector->inspect($path);
        if ($kind === EntryKind::Directory) {
            $this->directory($path, $relative, $route);
            return;
        }
        if ($kind === EntryKind::RegularFile) {
            if ($parent === RootRoute::Ancestor || str_ends_with($relative, '.php')) {
                $this->file($path, $relative, $parent);
            }
            return;
        }
        if ($this->irrelevant($kind, $relative, $path)) {
            return;
        }
        $this->gaps[$relative] = 'Cannot verify a link, special PHP entry or unreadable path.';
    }

    private function irrelevant(EntryKind $kind, string $relative, string $path): bool
    {
        if (str_ends_with($relative, '.php')) {
            return false;
        }

        if (isset($this->routes[$relative])) {
            return $kind === EntryKind::Special && SourceStat::observedLink($path) === false;
        }

        return $kind === EntryKind::Special || $kind === EntryKind::FileLink;
    }

    private function file(string $path, string $relative, RootRoute $parent): void
    {
        $sample = SourceStat::capture($path);
        if ($sample === null || $sample['canonicalPath'] !== $path || SourceStat::observedLink($path) !== false) {
            $this->gaps[$relative] = 'Regular file identity could not be established.';
            return;
        }
        if ($parent === RootRoute::Ancestor) {
            $this->fileAncestors[$relative] = $sample;
            return;
        }
        $this->files[$relative] = $sample;
    }

    private static function directoryIdentity(string $path): ?FileIdentity
    {
        clearstatcache(true);
        [[$physical, $stat], $warning] = NativeCall::attempt(static fn(): array => [realpath($path), lstat($path)]);
        if ($warning !== null || $physical !== $path || $stat === false) {
            return null;
        }
        $identity = FileIdentity::fromStat($stat);

        return $identity->type === 0040000 && $identity->inode !== 0 ? $identity : null;
    }
}
