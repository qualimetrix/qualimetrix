<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\SkippedEntry;
use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\EntryKind;
use Qualimetrix\Core\Path\AbsolutePath;

/** Recheck physical routes after the live filter has finished. No content reads. */
final readonly class SelectionChecks
{
    public function __construct(private EntryInspector $inspector = new EntryInspector()) {}

    public function finish(AbsolutePath $root, DiscoveredProjectFiles $files, SelectionCapture $capture): SelectionEvidence
    {
        $routes = $files->candidates->sources?->roots->addresses();
        $problem = $routes === null || !$routes->matchesObservation() ? 'unconfirmed-roots' : null;
        $candidates = $capture->finish($problem);
        if ($problem === 'unconfirmed-roots') {
            return new SelectionEvidence($root, $files, $capture->roots, [], $candidates, $problem);
        }
        $names = array_map(strval(...), array_keys($capture->skips));
        $skips = $this->skips($root, $files->skippedEntries, $names, array_values($capture->skips), $problem);
        $problem ??= $this->check($files, $capture->roots, $candidates);

        return new SelectionEvidence($root, $files, $capture->roots, $skips, $candidates, $problem);
    }

    /**
     * @param list<AbsolutePath> $paths
     * @param list<string> $skipNames
     */
    public function recheck(SelectionEvidence $selection, AbsolutePath $root, array $paths, array $skipNames): ?string
    {
        $facts = $selection->facts;
        if ($facts->addresses?->matchesObservation() !== true || \count($facts->roots) !== \count($paths)) {
            return 'unconfirmed-roots';
        }
        foreach ($facts->roots as $index => [$path, $kind]) {
            if ($paths[$index]->value() !== $path || $this->inspector->inspect($path) !== $kind) {
                return 'changed-root';
            }
        }
        return $this->recheckEntries($selection, $root, $skipNames);
    }

    /** @param list<string> $skipNames */
    private function recheckEntries(SelectionEvidence $selection, AbsolutePath $root, array $skipNames): ?string
    {
        $facts = $selection->facts;
        if ($skipNames !== array_column($facts->walkSkips, 'name')) {
            return 'changed-skip-order';
        }
        $problem = null;
        $current = $this->skips($root, $facts->skippedEntries, $skipNames, array_column($facts->walkSkips, 'kind'), $problem);
        if ($problem !== null || $current !== $facts->walkSkips) {
            return 'changed-skip';
        }
        foreach ($selection->candidates as $candidate) {
            if (!$candidate->stillMatches() || !$facts->publicationMatches($candidate)) {
                return 'changed-candidate';
            }
        }

        return null;
    }

    /**
     * @param list<SkippedEntry> $entries
     * @param list<string> $names
     * @param list<EntryKind> $kinds
     *
     * @return list<array{name: string, kind: EntryKind, link: bool, target: string|false}>
     */
    private function skips(AbsolutePath $root, array $entries, array $names, array $kinds, ?string &$problem): array
    {
        $rows = [];
        foreach ($names as $i => $name) {
            $entry = $entries[$i] ?? null;
            if ($entry === null) {
                $problem ??= 'missing-skip';
                break;
            }
            clearstatcache(true);
            $path = $entry->path->value();
            $kind = $kinds[$i];
            $link = is_link($path);
            $target = realpath($path);
            $rows[] = compact('name', 'kind', 'link', 'target');
            $problem ??= $this->skipProblem($root, $entry, $kind, $name, $target);
        }

        return $rows;
    }

    private function skipProblem(AbsolutePath $root, SkippedEntry $entry, EntryKind $kind, string $name, string|false $target): ?string
    {
        if ($target === false || !\in_array($kind, [EntryKind::DirectoryLink, EntryKind::FileLink, EntryKind::Special], true)) {
            return 'unverified-skip';
        }
        try {
            $published = $entry->relativeTo($root);
        } catch (LogicException) {
            return 'unpublished-skip';
        }

        return $name === $published->value() && $this->inspector->inspect($entry->path->value()) === $kind ? null : 'changed-skip';
    }

    /**
     * @param list<array{string, EntryKind}> $roots
     * @param list<SelectedCandidate> $candidates
     */
    private function check(DiscoveredProjectFiles $files, array $roots, array $candidates): ?string
    {
        clearstatcache(true);
        foreach ($roots as [$path, $kind]) {
            if ($this->inspector->inspect($path) !== $kind) {
                return 'changed-root-kind';
            }
        }
        $eligible = [];
        $generated = [];
        foreach ($candidates as $row) {
            if ($row->decision === 'eligible' || $row->decision === 'include') {
                $eligible[] = $row->input;
            } elseif ($row->decision === 'generated') {
                $generated[] = $row->published;
            }
        }
        return self::order($files, $eligible, $generated);
    }

    /**
     * @param list<string> $eligible
     * @param list<string> $generated
     */
    private static function order(DiscoveredProjectFiles $files, array $eligible, array $generated): ?string
    {
        if (\count($eligible) !== \count($files->eligibleFiles) || \count($generated) !== \count($files->generatedExcludedFiles)) {
            return 'missing-winner';
        }
        foreach ($files->eligibleFiles as $index => $file) {
            if (($eligible[$index] ?? null) !== $file->getPathname()) {
                return 'eligible-order';
            }
        }
        foreach ($files->generatedExcludedFiles as $index => $file) {
            if (($generated[$index] ?? null) !== $file->value()) {
                return 'generated-order';
            }
        }

        return null;
    }
}
