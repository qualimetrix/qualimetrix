<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery;

use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\CandidateObserverInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\HeaderObservationInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedSelection;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionCapture;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionChecks;
use Qualimetrix\Analysis\Run\Discovery\Scope\ScopeFacts;
use Qualimetrix\Analysis\Run\Discovery\Selection\CandidateSelection;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;

/** Applies generated policy and candidate identity to one walked project. */
final readonly class ProjectFiles implements ProjectFilesInterface, ObservedProjectFilesInterface, HeaderObservationInterface
{
    public function __construct(
        private ProjectWalk $walk,
        public GeneratedFileFilterInterface $generatedFilter,
        private ?CandidateObserverInterface $winners = null,
    ) {}

    public function withGeneratedFilter(GeneratedFileFilterInterface $filter, CandidateObserverInterface $winners): self
    {
        return new self($this->walk, $filter, $winners);
    }

    /** @param RemovedNamespaceSurvey|null $removedNamespaces a fresh survey; by default funded only when the run consults it */
    public function discover(RunConfiguration $run, ?RemovedNamespaceSurvey $removedNamespaces = null): DiscoveredProjectFiles
    {
        return $this->discoverFiles($run, $removedNamespaces, null);
    }

    public function discoverObserved(RunConfiguration $run): ObservedSelection
    {
        $capture = new SelectionCapture();
        $files = $this->discoverFiles($run, null, $capture);

        return new ObservedSelection($files, (new SelectionChecks())->finish($run->projectRoot, $files, $capture));
    }

    public function discoverBounded(RunConfiguration $run, int $maxEntries, int $maxBytes): ObservedSelection|DiscoveredProjectFiles
    {
        $budget = new ObservationBudget($maxEntries, $maxBytes);
        $capture = new SelectionCapture($budget, $run->projectRoot->value());
        $files = $this->discoverFiles($run, null, $capture);
        if ($capture->lost || !self::fundRoutes($files, $budget)) {
            return $files;
        }

        return new ObservedSelection($files, (new SelectionChecks())->finish($run->projectRoot, $files, $capture));
    }

    private static function fundRoutes(DiscoveredProjectFiles $files, ObservationBudget $budget): bool
    {
        $routes = $files->candidates->sources?->roots->addresses();
        if ($routes === null) {
            return false;
        }
        // Visit the actual retained keys once here and twice in SelectionChecks.
        foreach ($routes->addresses as $input => $target) {
            if (!$budget->reserve(3, 2 * \PHP_MAXPATHLEN, $target, $input, $input)) {
                return false;
            }
        }
        foreach ($routes->links as $input => $_) {
            if (!$budget->reserve(3, 0, $input, $input)) {
                return false;
            }
        }

        return true;
    }

    private function discoverFiles(RunConfiguration $run, ?RemovedNamespaceSurvey $removedNamespaces, ?SelectionCapture $capture): DiscoveredProjectFiles
    {
        $passes = $this->winners?->passes();
        $removedNamespaces ??= $run->hasLiteralNamespaceSuppression || $passes?->direction !== null ? new RemovedNamespaceSurvey() : RemovedNamespaceSurvey::unfunded();
        $walked = $this->walk->walk(new WalkRequest($run, $removedNamespaces, $capture, $passes));
        $root = $run->projectScope->universe->projectRoot;
        [$files, $candidates] = CandidateSelection::capture($walked->candidates, $root, $walked->selectionRoots, $capture, $passes);
        $this->winners?->candidates($files);
        [$eligible, $generated, $skipped] = GeneratedSelection::apply($this->generatedFilter, $files, $walked->skipped, $run->generatedFilePolicy, $removedNamespaces, $capture, $passes);
        $passes?->direction?->coverage->complete(\count($generated), \count($skipped));

        $facts = new ScopeFacts(
            $walked->facts->missingByPaths,
            $walked->facts->unlistableOutside,
            $walked->facts->hiddenOutsideDirectories,
            $walked->facts->namedFilesOnly,
            \count($generated),
            $walked->facts->beyondRoot,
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
}
