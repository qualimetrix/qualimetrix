<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation;

use Qualimetrix\Analysis\Run\Contract\Observation\RosterRecords;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedSelection;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionFacts;
use Qualimetrix\Core\Path\RelativePath;

/** @phpstan-import-type Projection from RosterRecords */
final class CurrentCoverage
{
    /** @param Projection $roster */
    public static function matches(ObservedSelection $live, array $roster): bool
    {
        $facts = $live->evidence->facts;
        $saved = $roster['selection'];
        if (!self::outside($facts, $saved) || !self::skips($facts, $saved)) {
            return false;
        }
        $excluded = self::names($facts->namedExcluded);
        if ($excluded !== $saved['namedExcluded']) {
            return false;
        }
        $generated = self::names($live->files->generatedExcludedFiles);
        sort($excluded, \SORT_STRING);
        sort($generated, \SORT_STRING);

        return $excluded === $roster['excluded'] && $generated === $roster['generatedExcludedFiles']
            && self::terminals($live, $roster);
    }

    /** @param array<string,mixed> $saved */
    private static function outside(SelectionFacts $facts, array $saved): bool
    {
        $walk = $facts->scopeFacts;

        return $walk->namedFilesOnly === $saved['namedFilesOnly'] && $walk->generatedExcluded === $saved['generatedExcluded']
            && $walk->beyondRoot->unlistable?->value() === $saved['unlistableOutsideRoot']
            && $walk->beyondRoot->missingFiles === $saved['missingBeyondRoot']
            && self::names($walk->missingByPaths) === $saved['missingByPaths']
            && self::names($walk->unlistableOutside) === $saved['unlistableOutside']
            && self::names($walk->hiddenOutsideDirectories) === $saved['hiddenOutsideDirectories'];
    }

    /** @param array<string,mixed> $saved */
    private static function skips(SelectionFacts $facts, array $saved): bool
    {
        foreach ($facts->walkSkips as $index => $skip) {
            $row = [$skip['name'], $skip['kind']->name, $skip['link'], $skip['target']];
            if (($saved['skips'][$index] ?? null) !== $row) {
                return false;
            }
        }
        foreach ($facts->skippedEntries as $index => $entry) {
            if (($saved['skippedEntries'][$index] ?? null) !== [$entry->path->value(), $entry->reason->value]) {
                return false;
            }
        }

        return \count($facts->walkSkips) === \count($saved['skips']) && \count($facts->skippedEntries) === \count($saved['skippedEntries']);
    }

    /**
     * Only a proved parser failure can survive. Its bytes have already been checked
     * against the corresponding live winner; discovery failures come from this walk.
     *
     * @param Projection $roster
     */
    private static function terminals(ObservedSelection $live, array $roster): bool
    {
        $facts = $live->evidence->facts;
        $analyzed = $failures = [];
        foreach ($facts->walkSkips as $index => $skip) {
            $failures[] = [$skip['name'], $facts->skippedEntries[$index]->reason->value];
        }
        $index = 0;
        foreach ($live->evidence->candidates as $candidate) {
            if (!\in_array($candidate->decision, ['eligible', 'include'], true)) {
                continue;
            }
            $failure = $roster['outcomes'][$index++]->failure;
            if ($failure === null) {
                $analyzed[] = $candidate->published;
            } else {
                $failures[] = [$candidate->published, $failure->value];
            }
        }
        sort($analyzed, \SORT_STRING);
        usort($failures, static fn(array $a, array $b): int => strcmp($a[0], $b[0]));

        return $analyzed === $roster['analyzedFiles'] && $failures === $roster['failures'];
    }

    /**
     * @param list<RelativePath> $paths
     *
     * @return list<string>
     */
    private static function names(array $paths): array
    {
        return array_map(static fn(RelativePath $path): string => $path->value(), $paths);
    }
}
