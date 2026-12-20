<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery;

use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\SkippedEntry;
use Qualimetrix\Analysis\Run\Discovery\Selection\CandidateSelection;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;

/** Applies generated policy and candidate identity to one walked project. */
final readonly class ProjectFiles implements ProjectFilesInterface
{
    public function __construct(
        private ProjectWalk $walk,
        private GeneratedFileFilterInterface $generatedFilter,
    ) {}

    /** @param RemovedNamespaceSurvey|null $removedNamespaces a fresh survey; by default funded only when the run consults it */
    public function discover(RunConfiguration $run, ?RemovedNamespaceSurvey $removedNamespaces = null): DiscoveredProjectFiles
    {
        $removedNamespaces ??= $run->hasLiteralNamespaceSuppression ? new RemovedNamespaceSurvey() : RemovedNamespaceSurvey::unfunded();
        $walked = $this->walk->walk(new WalkRequest($run, $removedNamespaces));
        $root = $run->projectScope->universe->projectRoot;
        [$files, $candidates] = CandidateSelection::capture($walked->candidates, $root, $walked->selectionRoots);
        [$eligible, $generated, $skipped] = $this->applyGeneratedPolicy($files, $walked->skipped, $run->generatedFilePolicy, $removedNamespaces);

        $facts = new ScopeFacts(
            $walked->facts->missingByPaths,
            $walked->facts->unlistableOutside,
            $walked->facts->hiddenOutsideDirectories,
            $walked->facts->namedFilesOnly,
            \count($generated),
            $walked->facts->unlistableOutsideRoot,
            $removedNamespaces->namespaces(),
        );

        return new DiscoveredProjectFiles(
            $eligible,
            $generated,
            $walked->namedExcluded,
            $skipped,
            $walked->verdicts,
            $facts,
            $candidates,
        );
    }

    public function select(RunConfiguration $run): array
    {
        return $this->walk->walk(new WalkRequest($run, RemovedNamespaceSurvey::unfunded()))->candidates;
    }

    /**
     * @param array<string, SplFileInfo> $files
     * @param list<SkippedEntry> $skipped
     *
     * @return array{list<SplFileInfo>, list<RelativePath>, list<SkippedEntry>}
     */
    private function applyGeneratedPolicy(array $files, array $skipped, GeneratedFilePolicy $policy, RemovedNamespaceSurvey $removedNamespaces): array
    {
        $eligible = [];
        $generated = [];
        foreach ($files as $relative => $file) {
            if ($policy === GeneratedFilePolicy::Include) {
                $eligible[] = $file;
                continue;
            }
            $classification = $this->generatedFilter->isGenerated($file);
            if ($classification === null) {
                $skipped[] = SkippedEntry::unreadableFile(AbsolutePath::fromString($file->getPathname()), 'File header cannot be read');
            } elseif ($classification) {
                $generated[] = RelativePath::fromString($relative);
                // The header filter saw 2 KB; the `namespace` statement may lie anywhere in the file.
                $removedNamespaces->read($file->getPathname());
            } else {
                $eligible[] = $file;
            }
        }

        return [$eligible, $generated, $skipped];
    }
}
