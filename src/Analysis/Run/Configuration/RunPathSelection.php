<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Configuration;

use InvalidArgumentException;
use LogicException;
use Qualimetrix\Analysis\Configuration\ConfigSchema;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedListInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectSourceSelection;
use Qualimetrix\Core\Path\AbsolutePath;

/** Authored or inferred analysis paths, resolved against the captured invocation. */
final class RunPathSelection
{
    /** @return array{ProjectSourceSelection, PathsAuthorship} */
    public static function select(ConfigurationDocument $document, AutoloadDevPolicy $autoloadDev): array
    {
        $writtenPaths = $document->resolved()->get(ConfigSchema::PATHS);

        [$paths, $authorship] = self::paths($document, $autoloadDev, $writtenPaths);

        return [new ProjectSourceSelection($paths, self::matchesProject($document, $autoloadDev, $paths)), $authorship];
    }

    /** @param list<AbsolutePath> $paths */
    private static function matchesProject(ConfigurationDocument $document, AutoloadDevPolicy $autoloadDev, array $paths): bool
    {
        $effective = $document->resolved();
        $project = $effective->projectPolicy();
        if ($effective === $project) {
            return true;
        }
        if (!self::sameFilters($document)) {
            return false;
        }
        $written = $project->get(ConfigSchema::PATHS);
        if ($written === $effective->get(ConfigSchema::PATHS)) {
            return true;
        }
        try {
            [$expected] = self::paths($document, $autoloadDev, $written);
        } catch (ConfigurationRefusal) {
            // An overridden project input may be unavailable to this invocation.
            return false;
        }

        return (new ProjectSourceSelection($expected))->sameRoots($paths);
    }

    private static function sameFilters(ConfigurationDocument $document): bool
    {
        $effective = $document->resolved();
        $project = $effective->projectPolicy();
        foreach ([ConfigSchema::INCLUDE_AUTOLOAD_DEV, ConfigSchema::INCLUDE_GENERATED] as $key) {
            if (($project->get($key)?->plain() === true) !== ($effective->get($key)?->plain() === true)) {
                return false;
            }
        }

        return self::exclusions($project->get(ConfigSchema::EXCLUDE)?->plain()) === self::exclusions($effective->get(ConfigSchema::EXCLUDE)?->plain());
    }

    /**
     * @param list<mixed>|null $values
     *
     * @return list<string>
     */
    private static function exclusions(?array $values): array
    {
        $keys = array_map(serialize(...), $values ?? []);
        sort($keys);

        return array_values(array_unique($keys));
    }

    /** @return array{list<AbsolutePath>, PathsAuthorship} */
    private static function paths(ConfigurationDocument $document, AutoloadDevPolicy $autoloadDev, mixed $writtenPaths): array
    {
        if ($writtenPaths === null) {
            return [self::defaultPathList($document, $autoloadDev), PathsAuthorship::Inferred];
        }
        if (!$writtenPaths instanceof ResolvedListInterface) {
            throw new LogicException(\sprintf('The document declares a list here, but resolved a %s.', $writtenPaths::class));
        }

        return [self::writtenPathList($document->workingDirectory(), $writtenPaths), PathsAuthorship::Authored];
    }

    /** @return list<AbsolutePath> */
    private static function defaultPathList(ConfigurationDocument $document, AutoloadDevPolicy $autoloadDev): array
    {
        $root = $document->workingDirectory();
        try {
            return PathsNormalizer::normalize($root, ProjectScopePaths::defaultPaths(self::discoveredPaths($document, $autoloadDev)));
        } catch (InvalidArgumentException $error) {
            throw ConfigurationRefusal::aboutInput(
                ConfigurationOrigin::of(ConfigurationSource::ComposerJson, $root->value() . '/composer.json'),
                $error->getMessage(),
                $error,
            );
        }
    }

    /** @return list<AbsolutePath> */
    private static function writtenPathList(AbsolutePath $root, ResolvedListInterface $writtenPaths): array
    {
        PathsSection::read($writtenPaths);
        $paths = [];
        foreach ($writtenPaths->items() as $item) {
            try {
                $paths[] = PathsNormalizer::normalize($root, [$item->plain()])[0];
            } catch (InvalidArgumentException $error) {
                $item->refuse($error->getMessage());
            }
        }

        return $paths;
    }

    /**
     * The targets composer discovery contributed, taken under the run's
     * policy and kept to the ones a walk of the project reaches, through the
     * same two questions {@see ProjectScopePaths} asks of the
     * denominator. They are only the default — a `paths` any source wrote
     * replaces them, flag or no flag, and is never pruned here.
     *
     * @return list<string>
     */
    private static function discoveredPaths(ConfigurationDocument $document, AutoloadDevPolicy $autoloadDev): array
    {
        return ProjectScopePaths::reachableTargets(
            $document->workingDirectory(),
            $autoloadDev->projectTargets(
                $document->discoveredProductionAutoloadTargets(),
                $document->discoveredDevelopmentAutoloadTargets(),
            ) ?? [],
        );
    }

}
