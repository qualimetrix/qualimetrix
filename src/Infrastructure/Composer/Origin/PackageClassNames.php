<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Origin;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;

/**
 * Splits class names between the project and its packages: by declared PSR-4
 * prefix, and past the prefixes by where the autoloaded file lies.
 */
final readonly class PackageClassNames implements ClassOriginInterface
{
    public function __construct(private ComposerAutoloadMap $map) {}

    public function belongsToProject(string $fqcn): bool
    {
        return $this->owner($fqcn) === 'project';
    }

    public function belongsToPackage(string $fqcn): bool
    {
        return $this->owner($fqcn) === 'package';
    }

    public function knowsPackages(): bool
    {
        $claims = $this->map->declaredClaims();

        return $claims['packages'] !== [] || $claims['directories'] !== [];
    }

    /** @return 'project'|'package'|null */
    private function owner(string $fqcn): ?string
    {
        $claims = $this->map->declaredClaims();
        $project = self::longest($fqcn, $claims['project']);
        $package = self::longest($fqcn, $claims['packages']);
        if ($project !== null || $package !== null) {
            return $project !== null && $project >= $package ? 'project' : 'package';
        }

        return match (true) {
            $this->map->packageFileFor($fqcn) !== null => 'package',
            $claims['project'] === [] || $this->map->fileFor($fqcn) !== null => 'project',
            default => null,
        };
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
