<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestReaderInterface;
use Qualimetrix\Infrastructure\Composer\Contract\AnalysedInstallAnchorInterface;
use Qualimetrix\Infrastructure\Composer\Contract\ComposerRootOmission;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;
use stdClass;

/**
 * Where the analysed project's install says its classes live.
 *
 * Every source is data -- `composer.json`, `installed.json`, and a generated
 * classmap that {@see GeneratedClassmap} parses rather than includes. Nothing
 * here loads a class: loading is what put the tool's own dependencies in the
 * answers, and what let an analysed file's top-level code run inside this
 * process.
 */
final class ComposerAutoloadMap implements AnalysedInstallAnchorInterface
{
    public private(set) object $anchor;

    private function __clone() {}

    private AutoloadMappings $mappings;

    /** @var list<string> */
    private array $analysedPaths = [];

    /** @var list<ComposerRootOmission> */
    private array $omissions = [];

    private ComposerClassPathLookup $classPathLookup;

    private readonly GeneratedClassmap $generatedClassmap;

    public function __construct(
        private readonly ComposerManifestReaderInterface $manifestReader,
        private readonly InstallLocator $locator = new InstallLocator(),
        ?GeneratedClassmap $generatedClassmap = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        // Built here rather than defaulted in the signature so the classmap
        // reader reports through the same channel as this one: a default in
        // the signature cannot see another parameter.
        $this->generatedClassmap = $generatedClassmap ?? new GeneratedClassmap(logger: $this->logger);
        $this->classPathLookup = new ComposerClassPathLookup();
        $this->mappings = new AutoloadMappings($this->generatedClassmap, $this->logger);
        $this->anchor = new stdClass();
    }

    /**
     * @param list<string> $analysedPaths
     */
    public function pointAt(string $projectRoot, array $analysedPaths): void
    {
        $this->anchor = new stdClass();
        $inputs = $this->inputs();
        $key = $inputs !== null && $this->manifestReader instanceof ComposerManifestReader
            ? $this->manifestReader->projectKey($projectRoot) : null;
        if ($key === null) {
            $inputs?->proof->discard();
            $inputs = null;
        }
        $located = $this->locator->rootsFor($projectRoot, $analysedPaths, $inputs);
        if ($key !== null) {
            $inputs?->proof->bind($this->anchor, $key, $projectRoot, $analysedPaths, $located);
        }
        $this->omissions = $located->omissions;
        $this->analysedPaths = array_values(array_filter(array_map(realpath(...), $analysedPaths), is_string(...)));
        $this->mappings = new AutoloadMappings($this->generatedClassmap, $this->logger);
        $this->classPathLookup->pointAt($located->roots);
    }

    public function uses(ComposerManifestReader $manifests): bool
    {
        return $this->manifestReader === $manifests;
    }

    public function inputs(): ?InstallInputs
    {
        return $this->manifestReader instanceof ComposerManifestReader ? $this->manifestReader->inputs : null;
    }

    /** Copy already loaded maps and directory listings without touching lazy state or diagnostics. */
    public function isolated(InstallInputs $inputs): self
    {
        if (!$this->manifestReader instanceof ComposerManifestReader || $inputs->proof->anchor !== $this->anchor) {
            throw new DeclarationObservationUnavailable();
        }
        $copy = new self($this->manifestReader->isolated($inputs));
        $copy->anchor = $this->anchor;
        $copy->omissions = $this->omissions;
        $copy->classPathLookup = clone $this->classPathLookup;
        $copy->mappings = $this->mappings->isolated();

        return $copy;
    }

    /** A cold placement index for an independent freshness pass. */
    public function fresh(ComposerManifestReader $manifests): self
    {
        return new self($manifests, logger: $this->logger);
    }

    public function observedRootOmissions(): array
    {
        return $this->omissions;
    }

    public function sentinels(InstallInputs $inputs): void
    {
        if (!InstallInputs::canObservePaths()) {
            throw new DeclarationObservationUnavailable();
        }
        $extra = new InstallInputs($inputs->proof, true);
        $copy = $this->isolated($extra);
        $copy->mappings->observeVendors($copy->manifestReader, $copy->classPathLookup, $extra);
        $extra->sentinels();
    }

    /**
     * The PSR-4 prefixes the project and its packages declare, whether or not a directory answers to them,
     * and the real directories packages are installed in, with whether they lie below `vendor`.
     *
     * @return array{project: list<string>, packages: list<string>, directories: array<string, bool>}
     */
    public function declaredClaims(): array
    {
        return $this->mappings->declaredClaims($this->manifestReader, $this->classPathLookup->roots());
    }

    public function isConfigured(): bool
    {
        return $this->classPathLookup->isConfigured();
    }

    public function fileFor(string $fqcn): ?string
    {
        $inputs = $this->inputs();
        $inputs?->reserve(\strlen($fqcn));
        $this->mappings->load($this->manifestReader, $this->classPathLookup, $inputs);
        $file = $this->mappings->place($fqcn, $this->classPathLookup, $inputs);
        $inputs?->record('placements', [$fqcn, $file]);

        return $file;
    }

    /** The file that declares the class, when it lies in a package below `vendor`: a linked one is edited like the project. */
    public function packageFileFor(string $fqcn): ?string
    {
        return $this->placeOf($fqcn) === 'vendor' ? $this->fileFor($fqcn) : null;
    }

    /**
     * Where the file of the class really lies, or null without a file.
     *
     * @return 'analysed'|'vendor'|'linked'|'elsewhere'|null
     */
    public function placeOf(string $fqcn): ?string
    {
        $file = $this->fileFor($fqcn);
        if ($file === null) {
            return null;
        }
        // Analysed paths and packages can hold one another: the nearest one decides, and a linked package never outweighs a path.
        $directories = $this->declaredClaims()['directories'];
        $holds = static fn(string $directory): bool => str_starts_with($file . '/', rtrim($directory, '/') . '/');
        $analysed = max([0, ...array_map(strlen(...), array_filter($this->analysedPaths, $holds))]);
        $packages = array_filter(array_keys($directories), $holds);
        usort($packages, static fn(string $left, string $right): int => \strlen($right) <=> \strlen($left));
        $package = $packages[0] ?? null;
        if ($package === null) {
            return $analysed > 0 ? 'analysed' : 'elsewhere';
        }

        return $analysed > 0 && (!$directories[$package] || $analysed >= \strlen($package) - 1) ? 'analysed' : ($directories[$package] ? 'vendor' : 'linked');
    }
}
