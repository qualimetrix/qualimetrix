<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery;

use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\SkippedEntry;
use Qualimetrix\Analysis\Run\Discovery\Observation\CandidatePasses;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionCapture;
use Qualimetrix\Analysis\Run\Source\RequiredHeaders;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;

/** Classify each winning input under the name published by candidate selection. */
final class GeneratedSelection
{
    /**
     * @param array<string, SplFileInfo> $files
     * @param list<SkippedEntry> $skipped
     *
     * @return array{list<SplFileInfo>, list<RelativePath>, list<SkippedEntry>}
     */
    public static function apply(GeneratedFileFilterInterface $filter, array $files, array $skipped, GeneratedFilePolicy $policy, RemovedNamespaceSurvey $removedNamespaces, ?SelectionCapture $capture, ?CandidatePasses $passes = null): array
    {
        $eligible = [];
        $generated = [];
        foreach ($files as $relative => $file) {
            if ($policy === GeneratedFilePolicy::Include) {
                $capture?->classified($relative, 'include');
                $eligible[] = $file;
                continue;
            }
            $classification = self::classify($filter, $file, $relative, $passes);
            if ($classification === null) {
                $capture?->classified($relative, 'unreadable');
                $skipped[] = SkippedEntry::unreadableFile(AbsolutePath::fromString($file->getPathname()), 'File header cannot be read');
            } elseif ($classification) {
                $capture?->classified($relative, 'generated');
                $generated[] = RelativePath::fromString($relative);
                // The header filter saw 2 KB; the `namespace` statement may lie anywhere in the file.
                $removedNamespaces->read($file->getPathname());
            } else {
                $capture?->classified($relative, 'eligible');
                $eligible[] = $file;
            }
        }

        return [$eligible, $generated, $skipped];
    }

    private static function classify(GeneratedFileFilterInterface $filter, SplFileInfo $file, string $relative, ?CandidatePasses $passes): ?bool
    {
        $classification = $filter instanceof RequiredHeaders ? $filter->isGenerated($file, $relative) : $filter->isGenerated($file);
        if ($classification === null) {
            $passes?->unreadable($relative, $file->getPathname());
        }

        return $classification;
    }
}
