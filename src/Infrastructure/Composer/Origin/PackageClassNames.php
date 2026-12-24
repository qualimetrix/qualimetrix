<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Origin;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;

/**
 * Splits class names between the project and its packages by their declared
 * PSR-4 prefixes. No class file is looked for, so a class nobody wrote yet
 * still has an owner.
 */
final class PackageClassNames implements ClassOriginInterface
{
    private ?object $anchor = null;

    /** @var array{project: list<string>, packages: list<string>} */
    private array $prefixes = ['project' => [], 'packages' => []];

    public function __construct(private readonly ComposerAutoloadMap $map) {}

    public function belongsToProject(string $fqcn): bool
    {
        ['project' => $prefixes, 'packages' => $packages] = $this->prefixes();
        $project = self::longest($fqcn, $prefixes);
        $package = self::longest($fqcn, $packages);

        return $package === null ? $project !== null || $prefixes === [] : $project !== null && $project >= $package;
    }

    public function knowsPackages(): bool
    {
        return $this->prefixes()['packages'] !== [];
    }

    /** @return array{project: list<string>, packages: list<string>} */
    private function prefixes(): array
    {
        if ($this->anchor !== $this->map->anchor) {
            $this->anchor = $this->map->anchor;
            $this->prefixes = $this->map->declaredPrefixes();
        }

        return $this->prefixes;
    }

    /** @param list<string> $prefixes */
    private static function longest(string $fqcn, array $prefixes): ?int
    {
        $longest = null;
        foreach ($prefixes as $prefix) {
            if (str_starts_with($fqcn, $prefix)) {
                $longest = max($longest ?? 0, \strlen($prefix));
            }
        }

        return $longest;
    }
}
