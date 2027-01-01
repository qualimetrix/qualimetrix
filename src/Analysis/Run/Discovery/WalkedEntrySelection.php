<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Run\Discovery\Scope\DirectoryCaseCoverage;
use Qualimetrix\Analysis\Run\Discovery\Scope\NamespaceRootCoverage;
use Qualimetrix\Analysis\Run\Discovery\Selection\DeclaredRoots;
use Qualimetrix\Analysis\Run\Discovery\Selection\RootCapture;
use Qualimetrix\Analysis\Run\Discovery\Selection\SelectionRoots;
use Qualimetrix\Analysis\Run\ExcludeBinding\ExcludeSelectorLedger;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Core\Path\RelativePath;

/** One run's entry admission and recursive metadata descent. */
final class WalkedEntrySelection
{
    /** @var array<string, true> */
    private array $visited = [];

    private readonly RootCapture $capture;
    private readonly DirectoryCaseCoverage $directoryCases;

    private readonly RemovedRunPhpEvidence $evidence;

    private readonly RemovedNamespaceSurvey $survey;

    public function __construct(
        private readonly WalkRequest $request,
        private readonly EntryInspectorInterface $inspector,
        private readonly ExcludeSelectorLedger $ledger,
        private readonly WalkedEntryOutcome $outcome,
        private readonly Closure $inUniverse,
        private readonly Closure $coveredByRun,
    ) {
        $universe = $request->run->projectScope->universe;
        $this->capture = new RootCapture($universe->projectRoot);
        $this->directoryCases = new DirectoryCaseCoverage(
            NamespaceRootCoverage::targetNames($universe),
            SelectionRoots::variantAdmission($universe->projectRoot, $ledger),
        );
        $this->survey = $request->removedNamespaces;
        $this->evidence = new RemovedRunPhpEvidence($inspector, $this->survey, $request->classmap);
    }

    public function namedBase(AbsolutePath $path, EntryKind $kind): ?RelativePath
    {
        if ($this->capture->isProjectRoot($path)) {
            return null;
        }

        $base = $this->relative($path, $this->namedAdmission($kind));
        $this->capture->requireBase($base);

        return $base;
    }

    /** @param list<array{AbsolutePath, EntryKind, ?RelativePath}> $roots */
    public function roots(array $roots): ?SelectionRoots
    {
        $universe = $this->request->run->projectScope->universe;
        $this->request->directions?->observe($universe, $this->visited);
        foreach ($this->directoryCases->confirmed() as $target) {
            $this->visited['run:' . $target] = true;
        }
        $prefixes = NamespaceRootCoverage::unavailablePrefixes($universe, $this->visited);
        $declared = DeclaredRoots::observed($universe->projectRoot, $universe->denominator, $this->visited, $prefixes);

        return $this->capture->finish($roots, $this->ledger, $declared);
    }

    public function reservedDirectory(EntryKind $kind, RelativePath $base): bool
    {
        return ($kind === EntryKind::Directory || $kind === EntryKind::DirectoryLink)
            && EntryInspector::reservedName($base->basename());
    }

    public function scanNamedRoot(AbsolutePath $path, EntryKind $kind, ?RelativePath $base): void
    {
        $relative = $this->namedBase($path, $kind);
        $this->capture->confirmBase($path, $kind, $base, $relative);
        $excluded = $this->scanEntry($path, $kind, $this->namedAdmission($kind), $relative, 'run', $base);
        if ($excluded !== null) {
            $this->outcome->namedExcluded($excluded);
        }
    }

    public function scanOutside(AbsolutePath $target): void
    {
        if ($this->directoryCases->confirms($target->value())) {
            return;
        }
        $this->scan($target, 'outside');
    }

    public function scanProject(AbsolutePath $root): void
    {
        $this->scan($root, 'project');
    }

    private function scan(AbsolutePath $path, string $zone, ?RelativePath $runBase = null): void
    {
        if ($zone === 'outside' && ($this->coveredByRun)($path)) {
            return;
        }
        $kind = $this->inspector->inspect($path->value());
        $this->scanEntry($path, $kind, $kind, $this->relative($path, $kind), $zone, $runBase);
    }

    private function scanEntry(AbsolutePath $path, EntryKind $originalKind, EntryKind $admittedKind, ?RelativePath $relative, string $zone, ?RelativePath $runBase): ?RelativePath
    {
        $matching = $relative === null ? [] : $this->ledger->matching($relative);
        if ($relative !== null) {
            $this->ledger->bind($relative, $matching);
        }
        if ($relative !== null && SelectionRoots::builtInFloor($relative, $runBase)) {
            $this->request->pruned($zone, \dirname($path->value()), $originalKind);
            return null;
        }
        if ($matching !== []) {
            if ($zone === 'run') {
                $this->recordRemovedRunEntry($path, $originalKind, $admittedKind, $relative, $matching);
            }
            $this->outcome->recordMatched($path, $admittedKind, $relative, $matching, $zone);

            return $relative;
        }
        if ($admittedKind === EntryKind::Directory) {
            $this->scanDirectory($path, $relative, $zone, $runBase);
        } else {
            $this->outcome->recordLeaf($path, $admittedKind, $relative, $zone);
        }

        return null;
    }

    /** @param non-empty-list<string> $matching */
    private function recordRemovedRunEntry(AbsolutePath $path, EntryKind $kind, EntryKind $admittedKind, RelativePath $relative, array $matching): void
    {
        if ($admittedKind === EntryKind::Directory || $kind === EntryKind::RegularFile) {
            $removed = $this->request->run->projectScope->universe->projectRoot->joinRelative($relative);
            $this->visited['removed:' . $removed->value()] = true;
        }
        if ($kind !== $admittedKind && $admittedKind === EntryKind::RegularFile) {
            // A named file link would have been analysed, but its target is not read for namespaces.
            $this->survey->close();
        }
        if (!($this->inUniverse)($path)) {
            // Outside the measured universe the removal judges no selector, yet its code still leaves the run.
            $this->evidence->surveyOnly($path, $kind);

            return;
        }
        $evidence = $this->survey->isOpen() || $this->ledger->needsPhpEvidence($matching) ? $this->evidence->search($path, $kind) : null;
        $this->ledger->removedFromRun($relative, $matching, $evidence);
    }

    private function scanDirectory(AbsolutePath $path, ?RelativePath $relative, string $zone, ?RelativePath $runBase): void
    {
        $canonical = $this->canonical($path)->value();
        if (isset($this->visited[$zone . ':' . $canonical])) {
            return;
        }
        $this->visited[$zone . ':' . $canonical] = true;
        $matches = $this->directoryCases->before($zone, $canonical);
        $children = $this->inspector->list($path->value());
        if ($children === null) {
            $this->outcome->unlistable($path, $relative, $zone, EntryKind::Directory);
            return;
        }
        // Beyond the project root the floor has no project path to test. The root has none either, but its entries do.
        $beyondRoot = $relative === null && $canonical !== $this->canonical($this->request->run->projectScope->universe->projectRoot)->value();
        foreach ($children as $name) {
            if ($beyondRoot && EntryInspector::reservedName($name)) {
                $this->request->pruned($zone, $canonical);
                continue;
            }
            $child = AbsolutePath::fromString($path->value() . '/' . $name);
            $this->scan($child, $zone, $runBase);
        }
        $this->directoryCases->completed($path->value(), $canonical, $matches);
    }

    private function namedAdmission(EntryKind $kind): EntryKind
    {
        return match ($kind) {
            EntryKind::FileLink => EntryKind::RegularFile,
            EntryKind::DirectoryLink => EntryKind::Directory,
            default => $kind,
        };
    }

    private function canonical(AbsolutePath $path): AbsolutePath
    {
        $resolved = realpath($path->value());

        return $resolved === false ? $path : AbsolutePath::fromString($resolved);
    }

    private function relative(AbsolutePath $path, EntryKind $kind): ?RelativePath
    {
        $root = $this->request->run->projectScope->universe->projectRoot;
        if ($path->equals($root)) {
            return null;
        }
        $canonicalRoot = $this->canonical($root);
        if ($kind === EntryKind::Directory) {
            return $this->canonical($path)->tryRelativizeTo($canonicalRoot);
        }

        try {
            return PathFactory::published($path, $canonicalRoot);
        } catch (LogicException) {
            return null;
        }
    }
}
