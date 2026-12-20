<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Movement;

use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionPhaseOutput;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Movement\SourceChange;
use Qualimetrix\Analysis\Run\Contract\Movement\SourceSide;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\Selection\SelectedSources;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;

/** Reconcile the entire right roster before requesting any historical bytes. */
final class SourceAdmission
{
    /** @var array<string, SourceVersionInterface> */
    public private(set) array $versions = [];

    /** @var array<string, SourceChange> */
    public private(set) array $current = [];

    /** @var array<string, true> */
    private array $generated = [];

    public function __construct(
        private readonly RunConfiguration $configuration,
        private readonly CollectionPhaseOutput $head,
        private readonly SourceFailures $failures,
    ) {}

    /** @param list<SourceChange> $changes */
    public function check(array $changes, DiscoveredProjectFiles $discovery): void
    {
        $sources = $discovery->candidates->sources;
        if ($sources === null || !$sources->roots->aliasesMatch()) {
            $this->failures->record('unconfirmed-selection');

            return;
        }
        foreach ($discovery->generatedExcludedFiles as $path) {
            $this->generated[$path->value()] = true;
        }
        $previous = [];
        $current = [];
        foreach ($changes as $change) {
            $this->index($previous, $change->previous, $change);
            $this->index($current, $change->current, $change);
        }
        foreach (array_keys($previous + $current) as $path) {
            $this->checkPath($sources, RelativePath::fromString($path), $previous[$path]->previous ?? null, $current[$path] ?? null);
        }
    }

    /** @param array<string, SourceChange> $index */
    private function index(array &$index, ?SourceSide $side, SourceChange $change): void
    {
        if ($side === null) {
            return;
        }
        $path = $side->path->value();
        if (isset($index[$path])) {
            $this->failures->record('duplicate-source', $path);
        }
        $index[$path] = $change;
    }

    private function checkPath(SelectedSources $sources, RelativePath $relative, ?SourceSide $old, ?SourceChange $right): void
    {
        $path = $relative->value();
        $admitted = $sources->roots->admits($relative);
        $file = $sources->files[$path] ?? null;
        if ($admitted === null) {
            $this->failures->record('ambiguous-alias', $path);

            return;
        }
        if ($admitted) {
            $this->requirePrevious($old);
            if ($right?->current?->regular === true) {
                $this->verify($right, $right->current, $file);

                return;
            }
        }
        if ($file !== null) {
            $this->failures->record('unexpected-current-source', $path);
        }
    }

    private function requirePrevious(?SourceSide $old): void
    {
        if ($old?->regular !== true) {
            return;
        }
        $path = $old->path->value();
        if ($old->version === null) {
            $this->failures->record('missing-previous-version', $path);
        } else {
            $this->versions[$path] = $old->version;
        }
    }

    private function verify(SourceChange $change, SourceSide $side, ?SplFileInfo $file): void
    {
        $path = $side->path->value();
        if ($file === null) {
            $this->failures->record('missing-current-source', $path);
        } elseif ($side->version === null) {
            $this->failures->record('missing-current-version', $path);
        } elseif (isset($this->generated[$path])) {
            if (isset($this->head->versionMatches[$path]) || !$this->confirmGenerated($file, $side->path, $side->version)) {
                $this->failures->record('unconfirmed-generated-source', $path);
            }
        } else {
            $this->verifyCollected($path, $side->version, $change);
        }
    }

    private function verifyCollected(string $path, SourceVersionInterface $version, SourceChange $change): void
    {
        $match = $this->head->versionMatches[$path] ?? null;
        if ($match === null || $match->key !== $version->key()) {
            $this->failures->record('current-version-mismatch', $path);
        } elseif ($this->configuration->generatedFilePolicy === GeneratedFilePolicy::Exclude && $match->generated) {
            $this->failures->record('generated-policy-mismatch', $path);
        } else {
            $this->current[$path] = $change;
        }
    }

    private function confirmGenerated(SplFileInfo $file, RelativePath $path, SourceVersionInterface $version): bool
    {
        $root = realpath($this->configuration->projectScope->universe->projectRoot->value());
        if ($this->configuration->generatedFilePolicy !== GeneratedFilePolicy::Exclude || $root === false
            || $file->getRealPath() !== rtrim($root, '/') . '/' . $path->value()) {
            return false;
        }
        $bytes = (new SourceReader())->read($file);

        return \is_string($bytes) && $version->matches($bytes) && GeneratedFileFilter::matchesHeader($bytes);
    }
}
