<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Selection;

use Qualimetrix\Analysis\Run\Discovery\Observation\CandidatePasses;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionCapture;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;

/** Candidate count remains known even when the walk cannot be replayed. */
final readonly class CandidateSelection
{
    private function __construct(
        public int $count,
        public ?SelectedSources $sources,
    ) {}

    public static function unavailable(int $count): self
    {
        return new self($count, null);
    }

    /**
     * @param list<SplFileInfo> $candidates
     *
     * @return array{array<string, SplFileInfo>, self}
     */
    public static function capture(array $candidates, AbsolutePath $root, ?SelectionRoots $roots, ?SelectionCapture $capture = null, ?CandidatePasses $passes = null): array
    {
        $regularTargets = self::regularTargets($candidates, $capture, $passes);
        $files = [];
        $aliases = [];
        $linkTargets = [];
        foreach ($candidates as $index => $file) {
            $relative = CandidateAddress::published($file->getPathname(), $root);
            $target = self::alias($file, $relative, $aliases);
            $capture?->published($index, [$relative->value(), $target !== null, $target ?? false]);
            $passes?->published($index, $file->getPathname(), [$relative->value(), $target !== null, $target ?? false]);
            $loss = $target === null ? null : self::claimLink($regularTargets, $linkTargets, $target);
            if ($loss !== null || isset($files[$relative->value()])) {
                self::discard($capture, $passes, $index, $loss);
                continue;
            }
            $files[$relative->value()] = $file;
        }

        return [$files, new self(\count($files), SelectedSources::capture($roots, $files, $aliases))];
    }

    private static function discard(?SelectionCapture $capture, ?CandidatePasses $passes, int $index, ?string $loss): void
    {
        $loss ??= 'published-collision';
        $capture?->discard($index, $loss);
        $passes?->discard($index, $loss);
    }

    /**
     * @param array<string, string|false> $aliases
     *
     * @return string|false|null Null for a regular route, false for an unresolved link.
     */
    private static function alias(SplFileInfo $file, RelativePath $relative, array &$aliases): string|false|null
    {
        if (!$file->isLink()) {
            return null;
        }
        $target = realpath($file->getPathname());
        $aliases[$relative->value()] = isset($aliases[$relative->value()]) ? false : $target;

        return $target;
    }

    /**
     * @param array<string, true> $regular
     * @param array<string, true> $links
     */
    private static function claimLink(array $regular, array &$links, string|false $target): ?string
    {
        if ($target === false) {
            return null;
        }
        if (isset($regular[$target])) {
            return 'regular-target';
        }
        if (isset($links[$target])) {
            return 'earlier-link';
        }
        $links[$target] = true;

        return null;
    }

    /**
     * @param list<SplFileInfo> $candidates
     *
     * @return array<string, true>
     */
    private static function regularTargets(array $candidates, ?SelectionCapture $capture, ?CandidatePasses $passes): array
    {
        $targets = [];
        foreach ($candidates as $file) {
            $link = $file->isLink();
            $target = !$link && $file->isFile() ? realpath($file->getPathname()) : false;
            $capture?->candidate([$file->getPathname(), $link, $target]);
            $passes?->candidate([$file->getPathname(), $link, $target]);
            if ($target !== false) {
                $targets[$target] = true;
            }
        }

        return $targets;
    }

}
