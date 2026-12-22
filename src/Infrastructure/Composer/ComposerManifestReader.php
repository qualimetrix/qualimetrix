<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer;

use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerAutoloadSection;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestDecoder;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestFacts;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestReaderInterface;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestIssue;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestIssueKind;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestReadState;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;

/** Each canonical project root is read once, including absence and failed reads. */
final class ComposerManifestReader implements ComposerManifestReaderInterface, ManifestSnapshotControlInterface
{
    /** @var array<string, ComposerManifestFacts> */
    private array $snapshots = [];

    /** @var array<string, ComposerManifestFacts> Read-only inherited snapshots; cold writes use a separate index. */
    private array $inherited = [];
    public private(set) ?InstallInputs $inputs = null;
    private bool $fresh = false;

    public function __construct(private readonly ComposerManifestDecoder $decoder = new ComposerManifestDecoder()) {}

    public function beginInvocation(): void
    {
        $this->inputs?->proof->discard();
        $this->inputs = null;
        $this->fresh = true;
        $this->snapshots = [];
        $this->inherited = [];
    }

    public function observe(InstallInputs $inputs): bool
    {
        if (!$this->fresh) {
            return false;
        }
        $this->fresh = false;
        $this->inputs = $inputs;

        return true;
    }

    public function release(InstallInputs $inputs): void
    {
        if ($this->inputs === $inputs) {
            $this->inputs = null;
        }
    }

    public function isolated(InstallInputs $inputs): self
    {
        $copy = new self($this->decoder);
        $copy->inherited = $this->snapshots;
        $copy->inputs = $inputs;

        return $copy;
    }

    public function read(AbsolutePath $root): ComposerManifestFacts
    {
        $this->fresh = false;
        $canonical = realpath($root->value());
        $root = $canonical === false ? $root : AbsolutePath::fromString($canonical);
        $key = $root->value();
        $known = $this->snapshots[$key] ?? $this->inherited[$key] ?? null;
        if ($known !== null) {
            return $known;
        }

        $facts = $this->load($root, $key);
        $this->inputs?->reserve(\strlen($key));

        return $this->snapshots[$key] = $facts;
    }

    private function load(AbsolutePath $root, string $key): ComposerManifestFacts
    {
        $this->inputs?->reserve(\strlen($key));
        $source = rtrim($key, '/') . '/composer.json';
        if (!file_exists($source) && !is_link($source)) {
            $this->inputs?->missing($source);

            return $this->unavailable($root, ManifestReadState::Absent, ManifestIssueKind::Absent, 'No composer.json exists at this root.');
        }

        $bytes = $this->contents($source);
        if ($bytes === false) {
            $this->inputs?->record('unreadable', [$source]);

            return $this->unavailable($root, ManifestReadState::Unreadable, ManifestIssueKind::Unreadable, 'The manifest exists but could not be opened as a file.');
        }

        return $this->decode($root, $key, $bytes);
    }

    private function decode(AbsolutePath $root, string $key, string $bytes): ComposerManifestFacts
    {
        if ($this->inputs?->additional === true) {
            ManifestAdmission::beforeDecode($this->inputs->proof->budget, $key, $bytes);
        }
        $facts = $this->decoder->decode($root, $bytes);
        $this->inputs?->record('manifests', [$key, $facts->state->value, $facts->vendorDirectory]);

        return new ComposerManifestFacts(
            $root,
            $facts->state,
            $facts->name,
            $facts->vendorDirectory,
            $this->expandClassmap($facts->production, $key),
            $this->expandClassmap($facts->development, $key),
            $facts->issues,
        );
    }

    private function contents(string $source): string|false
    {
        if (!is_file($source)) {
            $this->inputs?->uncertain();
            $this->inputs?->proof->observed($source);

            return false;
        }

        return $this->inputs?->metadata($source) ?? @file_get_contents($source);
    }

    public function observedIssues(): array
    {
        $issues = [];
        foreach ($this->snapshots as $snapshot) {
            array_push($issues, ...$snapshot->issues);
        }

        return $issues;
    }

    private function unavailable(AbsolutePath $root, ManifestReadState $state, ManifestIssueKind $kind, string $detail): ComposerManifestFacts
    {
        return new ComposerManifestFacts($root, $state, null, 'vendor', new ComposerAutoloadSection([], false), new ComposerAutoloadSection([], false), [
            new ManifestIssue($kind, rtrim($root->value(), '/') . '/composer.json', [], $detail),
        ]);
    }

    private function expandClassmap(ComposerAutoloadSection $section, string $root): ComposerAutoloadSection
    {
        if (!isset($section->mappings['classmap'])) {
            return $section;
        }

        $expanded = [];
        foreach ($section->mappings['classmap'] as $path) {
            $this->inputs?->reserve(\strlen($path));
            $matches = $this->classmapMatches($path, $root);
            if ($matches === []) {
                $expanded[] = $path;
                continue;
            }
            foreach ($matches as $match) {
                $expanded[] = $this->relativeMatch($match, $root);
            }
        }
        $mappings = $section->mappings;
        $mappings['classmap'] = array_values(array_unique($expanded));

        return new ComposerAutoloadSection($mappings, $section->complete);
    }

    /** @return list<string> */
    private function classmapMatches(string $path, string $root): array
    {
        if (!str_contains($path, '*')) {
            return [];
        }
        if ($this->inputs?->additional === true) {
            $this->inputs->uncertain();
        }
        $absolute = str_starts_with($path, '/') ? $path : $root . '/' . $path;
        $matches = glob($absolute, \GLOB_ONLYDIR);
        if ($this->inputs !== null) {
            // glob() can quietly omit inaccessible directories.
            $this->inputs->proof->complete = false;
            $this->inputs->record('globs', [$absolute, $matches]);
        }
        if ($matches === false) {
            return [];
        }
        sort($matches);

        return $matches;
    }

    private function relativeMatch(string $match, string $root): string
    {
        return str_starts_with($match, $root . '/') ? substr($match, \strlen($root) + 1) : $match;
    }
}
