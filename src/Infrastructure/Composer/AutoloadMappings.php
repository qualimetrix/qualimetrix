<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestReaderInterface;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestIssueKind;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;

/** Lazy, ordered classmap and PSR-4 mappings for one anchor. */
final class AutoloadMappings
{
    private Psr4Directories $psr4;

    /** @var array<string, string> FQCN => file */
    private array $classmap = [];

    private bool $loaded = false;

    /** @var array{project: list<string>, packages: list<string>, directories: list<string>}|null */
    private ?array $claims = null;

    public function __construct(
        private readonly GeneratedClassmap $generatedClassmap,
        private readonly LoggerInterface $logger,
    ) {
        $this->psr4 = new Psr4Directories();
    }

    public function isolated(): self
    {
        // Reference-only reads must never add diagnostics to the ordinary report.
        $silent = new NullLogger();
        $copy = new self(new GeneratedClassmap(logger: $silent), $silent);
        $copy->psr4 = clone $this->psr4;
        $copy->classmap = $this->classmap;
        $copy->loaded = $this->loaded;

        return $copy;
    }

    public function place(string $fqcn, ComposerClassPathLookup $lookup, ?InstallInputs $inputs): ?string
    {
        $normalized = ltrim($fqcn, '\\');

        if (isset($this->classmap[$normalized])) {
            return $lookup->within($this->classmap[$normalized], $inputs);
        }

        return $this->psr4->place($normalized, $lookup, $inputs);
    }

    /**
     * What the manifests claim, whether or not a directory answers to it.
     *
     * @param list<string> $roots
     *
     * @return array{project: list<string>, packages: list<string>, directories: list<string>}
     */
    public function declaredClaims(ComposerManifestReaderInterface $reader, array $roots): array
    {
        return $this->claims ??= $this->readClaims($reader, $roots);
    }

    /**
     * @param list<string> $roots
     *
     * @return array{project: list<string>, packages: list<string>, directories: list<string>}
     */
    private function readClaims(ComposerManifestReaderInterface $reader, array $roots): array
    {
        $project = $packages = $directories = [];
        // Loading the map reads the same files and reports what is wrong with them.
        $installed = new InstalledPackages(new NullLogger());
        foreach ($roots as $root) {
            $manifest = $reader->read(AbsolutePath::fromString($root));
            $project += $manifest->psr4Roots();
            $vendor = str_starts_with($manifest->vendorDirectory, '/') ? $manifest->vendorDirectory : $root . '/' . $manifest->vendorDirectory;
            $installedIn = realpath($vendor) . '/';
            foreach ($installed->mappings($vendor, null) as [$prefixes, $directory]) {
                $packages += \is_array($prefixes) ? $prefixes : [];
                // A package linked from elsewhere is code its author edits in place, as the project is.
                $directory = realpath($directory) . '/';
                if ($directory !== $installedIn && str_starts_with($directory, $installedIn)) {
                    $directories[$directory] = true;
                }
            }
        }

        return [
            'project' => array_map(strval(...), array_keys($project)),
            'packages' => array_map(strval(...), array_keys($packages)),
            'directories' => array_keys($directories),
        ];
    }

    public function load(ComposerManifestReaderInterface $reader, ComposerClassPathLookup $lookup, ?InstallInputs $inputs): void
    {
        if ($this->loaded) {
            return;
        }

        $this->loaded = true;

        foreach ($lookup->roots() as $root) {
            $this->readProject($root, $reader, $lookup, $inputs);
        }

        // Longest prefix first, so a more specific declaration wins over a
        // shorter one that also matches.
        $this->psr4->prioritize($inputs);
    }

    private function readProject(string $root, ComposerManifestReaderInterface $reader, ComposerClassPathLookup $lookup, ?InstallInputs $inputs): void
    {
        $manifest = $reader->read(AbsolutePath::fromString($root));
        if ($inputs?->additional === true) {
            ManifestAdmission::beforeMerge($inputs->proof->budget, $manifest);
        } else {
            foreach ($manifest->issues as $issue) {
                if ($issue->kind !== ManifestIssueKind::Absent) {
                    $this->logger->warning(\sprintf('Cannot use "%s": %s. Classes rejected by the manifest are treated as external.', $issue->source, $issue->kind->value === 'invalid-json' ? 'invalid JSON — ' . $issue->detail : $issue->detail));
                }
            }
        }
        $vendor = $this->vendor($root, $manifest->vendorDirectory, $lookup, $inputs);

        $this->psr4->add($manifest->psr4Roots(), $root, $lookup, $inputs);
        if ($vendor === null) {
            return;
        }

        $this->readVendor($root, $vendor, $lookup, $inputs);
    }

    /** Resolve just the remaining vendor directories without building any mappings. */
    public function observeVendors(ComposerManifestReaderInterface $reader, ComposerClassPathLookup $lookup, InstallInputs $inputs): void
    {
        foreach ($inputs->proof->pendingVendors() as $root) {
            $manifest = $reader->read(AbsolutePath::fromString($root));
            $this->vendor($root, $manifest->vendorDirectory, $lookup, $inputs);
        }
    }

    private function vendor(string $root, string $directory, ComposerClassPathLookup $lookup, ?InstallInputs $inputs): ?string
    {
        $path = $directory;
        if (!str_starts_with($directory, '/')) {
            $inputs?->reserve(\strlen($root) + 1);
            $inputs?->reserve(\strlen($directory), 0);
            $path = "{$root}/{$directory}";
        }
        $resolved = $lookup->existingPath($path, $inputs);
        $inputs?->proof->vendor($root, $path, $resolved);
        $inputs?->reserve(0, 0);

        return $resolved;
    }

    private function readVendor(string $root, string $vendor, ComposerClassPathLookup $lookup, ?InstallInputs $inputs): void
    {
        $packages = new InstalledPackages($this->logger);
        foreach ($packages->mappings($vendor, $inputs) as [$section, $base]) {
            $this->psr4->add($section, $base, $lookup, $inputs);
        }

        foreach ($this->generatedClassmap->read($root, $vendor, $inputs) as $fqcn => $file) {
            // PHP converts decimal string keys to integers when collecting the parsed classmap.
            $inputs?->record('classmap', [(string) $fqcn, $file]);
            $inputs?->reserve(\strlen((string) $fqcn) + \strlen($file));
            $this->classmap[$fqcn] ??= $file;
        }
    }
}
