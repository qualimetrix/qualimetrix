<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Selection;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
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
    public static function capture(array $candidates, AbsolutePath $root, ?SelectionRoots $roots): array
    {
        $regularTargets = self::regularTargets($candidates);
        $files = [];
        $aliases = [];
        $linkTargets = [];
        foreach ($candidates as $file) {
            $relative = self::relative($file, $root);
            if ($file->isLink()) {
                $target = realpath($file->getPathname());
                $aliases[$relative->value()] = isset($aliases[$relative->value()]) ? false : $target;
                if ($target !== false) {
                    if (isset($regularTargets[$target]) || isset($linkTargets[$target])) {
                        continue;
                    }
                    $linkTargets[$target] = true;
                }
            }
            $files[$relative->value()] ??= $file;
        }

        return [$files, new self(\count($files), SelectedSources::capture($roots, $files, $aliases))];
    }

    /**
     * @param list<SplFileInfo> $candidates
     *
     * @return array<string, true>
     */
    private static function regularTargets(array $candidates): array
    {
        $targets = [];
        foreach ($candidates as $file) {
            if ($file->isLink() || !$file->isFile()) {
                continue;
            }
            $target = realpath($file->getPathname());
            if ($target !== false) {
                $targets[$target] = true;
            }
        }

        return $targets;
    }

    private static function relative(SplFileInfo $file, AbsolutePath $root): RelativePath
    {
        return PathFactory::published(AbsolutePath::fromString($file->getPathname()), $root);
    }
}
