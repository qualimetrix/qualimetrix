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
use Qualimetrix\Infrastructure\Composer\Observation\MetadataPresence;

/** Each canonical project root is read once, including absence and failed reads. */
final class ComposerManifestReader implements ComposerManifestReaderInterface, ManifestSnapshotControlInterface
{
    /** @var array<string, ComposerManifestFacts> */
    private array $snapshots = [];

    /** @var array<string, ComposerManifestFacts> Read-only inherited snapshots; cold writes use a separate index. */
    private array $inherited = [];
    public private(set) ?InstallInputs $inputs = null;
    private bool $fresh = false;
    private bool $isolated = false;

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
        $copy->isolated = true;
        $copy->inherited = $this->snapshots;
        $copy->inputs = $inputs;

        return $copy;
    }

    public function projectKey(string $project): ?string
    {
        if (!InstallInputs::canObservePaths() || $this->isolated || $this->inputs === null
            || !$this->inputs->proof->budget->reserve(1, \PHP_MAXPATHLEN)
        ) {
            return null;
        }
        $canonical = realpath($project);
        $key = $canonical === false ? $project : $canonical;

        return isset($this->snapshots[$key]) ? $key : null;
    }

    public function matchesProject(string $key, object $manifest): bool
    {
        return ($this->snapshots[$key] ?? null) === $manifest;
    }

    public function read(AbsolutePath $root): ComposerManifestFacts
    {
        $this->fresh = false;
        $this->inputs?->reserve(\PHP_MAXPATHLEN);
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
        if ($this->inputs !== null) {
            $this->inputs->reserve(\strlen($key));
            $this->inputs->reserve(\strlen($key) + \strlen('/composer.json'));
            // The lock is fingerprinted at sealing, after targets can already be claimed.
            if (!$this->inputs->additional) {
                $this->inputs->proof->protectFile(rtrim($key, '/') . '/composer.lock');
            }
        }
        $directory = rtrim($key, '/');
        $source = $directory . '/composer.json';
        if (!file_exists($source) && !is_link($source)) {
            $this->inputs?->missing($source);

            return $this->unavailable($root, $source, ManifestReadState::Absent, ManifestIssueKind::Absent, 'No composer.json exists at this root.');
        }

        $bytes = $this->contents($source);
        if ($bytes === false) {
            $this->inputs?->record('unreadable', [$source]);

            return $this->unavailable($root, $source, ManifestReadState::Unreadable, ManifestIssueKind::Unreadable, 'The manifest exists but could not be opened as a file.');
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
            ClassmapExpansion::expand($facts->production, $key, $this->inputs),
            ClassmapExpansion::expand($facts->development, $key, $this->inputs),
            $facts->issues,
        );
    }

    private function contents(string $source): string|false
    {
        if (!is_file($source)) {
            $this->inputs?->uncertain();
            $this->inputs?->proof->observed($source, MetadataPresence::Read);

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

    private function unavailable(AbsolutePath $root, string $source, ManifestReadState $state, ManifestIssueKind $kind, string $detail): ComposerManifestFacts
    {
        return new ComposerManifestFacts($root, $state, null, 'vendor', new ComposerAutoloadSection([], false), new ComposerAutoloadSection([], false), [
            new ManifestIssue($kind, $source, [], $detail),
        ]);
    }
}
