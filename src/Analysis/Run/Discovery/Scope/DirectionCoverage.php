<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Scope;

use Closure;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerAutoloadSection;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestReadState;
use Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse;
use Qualimetrix\Core\Path\AbsolutePath;

/** Match both captured sections to real run visits before outside and alias evidence is folded. */
final class DirectionCoverage
{
    public private(set) ?string $problem = null;
    public private(set) bool $observed = false;
    /** @var list<string> */
    public private(set) array $omissions = [];
    /** @var array<string, string> Physical file targets awaiting a winning candidate. */
    private array $pending = [];
    private ?ClassmapOmissions $classmap = null;
    private bool $targetsComplete = false;
    private bool $mayHaveNamespaceMap = false;
    private bool $includeDevelopment = false;

    /** @param Closure(string, string): bool $admit */
    public function __construct(private readonly Closure $admit) {}

    /** Optimized Composer loaders also build classmaps from PSR-4 and PSR-0 directories. */
    public function begin(AutoloadDevPolicy $development): ClassmapOmissions
    {
        $this->includeDevelopment = $development === AutoloadDevPolicy::Include;

        return $this->classmap ??= new ClassmapOmissions($this->admit);
    }

    /** @param array<string, true> $visited */
    public function observe(ProjectScopeUniverse $universe, array $visited): void
    {
        $facts = $universe->manifestFacts;
        $this->observed = true;
        if (array_any($visited, static fn($_, string $key): bool => str_starts_with($key, 'removed:'))) {
            $this->omit('Authored exclusions removed selected entries.');
        }
        if ($facts->state !== ManifestReadState::Read || !$facts->production->complete || !$facts->development->complete || $facts->allScopeIssues() !== []) {
            $this->gap('Composer autoload mappings are unavailable or incomplete.');
            return;
        }
        foreach (['autoload' => $facts->production, 'autoload-dev' => $facts->development] as $section => $records) {
            foreach (self::targets($records) as [$kind, $target]) {
                if (!($this->admit)($facts->root->value(), $target)) {
                    $this->gap('Composer target limit reached.');
                    return;
                }
                $this->target($facts->root, $section, $kind, $target, $visited);
            }
        }
        $this->targetsComplete = true;
    }

    /** @return iterable<array{string,string}> */
    private static function targets(ComposerAutoloadSection $records): iterable
    {
        foreach ($records->mappings as $kind => $locations) {
            foreach ($locations as $location) {
                foreach (\is_array($location) ? $location : [$location] as $target) {
                    yield [$kind, $target];
                }
            }
        }
    }

    /** @param array<string, true> $visited */
    private function target(AbsolutePath $root, string $section, string $kind, string $target, array $visited): void
    {
        $label = $section . ' ' . $kind;
        $physical = ComposerTarget::physical($root, $target);
        if ($physical === false) {
            return;
        }
        // An unresolved mapping cannot establish that the project lacks PSR-4.
        if ($this->usesNamespaceMap($section, $kind)) {
            $this->mayHaveNamespaceMap = true;
        }
        if ($physical === null) {
            $this->gap($label . ' target could not be resolved.');
            return;
        }
        if (is_dir($physical) && $kind !== 'files') {
            $this->directory($physical, $label, $visited);
            return;
        }
        if (!ComposerTarget::supportedFile($kind, $target, $physical)) {
            $this->gap($label . ' target has an unsupported type or extension.');
            return;
        }
        if (!self::removed($physical, $visited)) {
            $this->pending[$physical] = $label;
        }
    }

    private function usesNamespaceMap(string $section, string $kind): bool
    {
        return $kind === 'psr-4' && ($section === 'autoload' || $this->includeDevelopment);
    }

    /** @param array<string, true> $visited */
    private function directory(string $physical, string $label, array $visited): void
    {
        $problem = $this->classmap?->problem($physical);
        if ($problem !== null) {
            $this->gap($label . ' ' . $problem);
        } elseif (!isset($visited['run:' . $physical]) && !self::removed($physical, $visited)) {
            $this->gap($label . ' directory was not scanned.');
        }
    }

    /** @param array<string, true> $visited */
    private static function removed(string $path, array $visited): bool
    {
        while (($parent = \dirname($path)) !== $path) {
            if (isset($visited['removed:' . $path])) {
                return true;
            }
            $path = $parent;
        }

        return false;
    }

    public function winner(string $physical): void
    {
        unset($this->pending[$physical]);
    }

    public function complete(int $generated, int $skipped): void
    {
        foreach ($this->pending as $label) {
            $this->gap($label . ' file was not selected.');
        }
        $this->pending = [];
        $this->classmap = null;
        if ($this->targetsComplete && !$this->mayHaveNamespaceMap) {
            $this->gap('Proving absence requires an applicable PSR-4 directory in the project autoload policy.');
        }
        if ($skipped > 0) {
            $this->gap('Some selected entries could not be inspected.');
        }
        if ($generated > 0) {
            $this->omit('Generated PHP files were excluded.');
        }
    }

    public function gap(string $message): void
    {
        $this->problem ??= $message;
        $this->omit($message);
    }

    private function omit(string $message): void
    {
        if (\count($this->omissions) < 8 && !\in_array($message, $this->omissions, true)) {
            $this->omissions[] = $message;
        }
    }
}
