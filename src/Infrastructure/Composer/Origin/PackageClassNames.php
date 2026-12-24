<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Origin;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;

/**
 * Splits class names between the project and its packages: by declared PSR-4
 * prefix, and past the prefixes by where the autoloaded file lies.
 */
final class PackageClassNames implements ClassOriginInterface
{
    private ?object $anchor = null;

    /** @var array{project: list<string>, packages: list<string>, vendors: list<string>} */
    private array $claims = ['project' => [], 'packages' => [], 'vendors' => []];

    public function __construct(private readonly ComposerAutoloadMap $map) {}

    public function belongsToProject(string $fqcn): bool
    {
        return $this->owner($fqcn) === 'project';
    }

    public function belongsToPackage(string $fqcn): bool
    {
        return $this->owner($fqcn) === 'packages';
    }

    public function knowsPackages(): bool
    {
        return $this->claims()['packages'] !== [];
    }

    /** @return 'project'|'packages'|null */
    private function owner(string $fqcn): ?string
    {
        $claims = $this->claims();
        $project = self::longest($fqcn, $claims['project']);
        $package = self::longest($fqcn, $claims['packages']);
        if ($project !== null || $package !== null) {
            return $project !== null && $project >= $package ? 'project' : 'packages';
        }
        $file = $this->map->fileFor($fqcn);
        if ($file !== null) {
            return array_any($claims['vendors'], static fn(string $vendor): bool => str_starts_with($file, $vendor . '/')) ? 'packages' : 'project';
        }

        return $claims['project'] === [] ? 'project' : null;
    }

    /** @return array{project: list<string>, packages: list<string>, vendors: list<string>} */
    private function claims(): array
    {
        if ($this->anchor !== $this->map->anchor) {
            $this->anchor = $this->map->anchor;
            $this->claims = $this->map->declaredClaims();
        }

        return $this->claims;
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
