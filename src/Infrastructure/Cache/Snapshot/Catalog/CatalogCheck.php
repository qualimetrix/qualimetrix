<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Catalog;

use Closure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerLimits;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\DirectoryInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;

/** Compare positive metadata under both locks. Matching scans cannot prove vacancy. */
final readonly class CatalogCheck
{
    private string $path;

    public function __construct(private RootDirectory $root)
    {
        $this->path = $root->path->value();
        if ($root->identity === null) {
            throw new RootFailure(RootRefusal::Absent);
        }
    }

    /** @return list<string> */
    public function entries(): array
    {
        return $this->scan(4);
    }

    /**
     * @param 4|5 $controls
     *
     * @return list<string>
     */
    private function scan(int $controls): array
    {
        $this->root->checkIdentity();

        return DirectoryInventory::entries($this->path, LedgerLimits::PROJECTS + $controls, $this->root->checkIdentity(...));
    }

    /**
     * @param list<string> $controls
     * @param array<string, ProjectContents> $projects
     * @param Closure(): void $guard
     */
    public function verify(array $controls, array $projects, Closure $guard): void
    {
        $names = [...$controls, ...array_keys($projects)];
        sort($names, \SORT_STRING);
        $count = \count($controls) === 5 ? 5 : 4;
        self::matchNames($names, $this->scan($count));
        foreach ($projects as $contents) {
            $guard();
            (new ProjectCheck($this->root, $contents))->verify();
        }
        self::matchNames($names, $this->scan($count));
    }

    /**
     * @param list<string> $expected
     * @param list<string> $observed
     */
    private static function matchNames(array $expected, array $observed): void
    {
        if ($expected !== $observed) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }
}
