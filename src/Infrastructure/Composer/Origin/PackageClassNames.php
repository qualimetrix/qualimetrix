<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Origin;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;

/**
 * Splits class names between the project and its packages: by where the file
 * really lies, and without a file by declared PSR-4 prefix.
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
        $place = $this->map->placeOf($fqcn);
        if ($place !== null && $place !== 'elsewhere') {
            return $place === 'analysed' ? 'project' : 'package';
        }
        $claims = $this->map->declaredClaims();
        $project = self::longest($fqcn, $claims['project']);
        $package = self::longest($fqcn, $claims['packages']);

        return match (true) {
            $package !== null && $package > $project => 'package',
            $project !== null, $claims['project'] === [], $place !== null => 'project',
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
