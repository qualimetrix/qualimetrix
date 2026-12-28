<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Format\ImageCandidate;
use Qualimetrix\Analysis\Snapshot\Format\ObservationWriter;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use RuntimeException;

/**
 * One synchronous transfer. The caller must discard in finally, including on refusal.
 */
final class Recording
{
    private readonly PendingFileInterface|ImageCandidate $pending;
    private readonly ObservationWriter $writer;
    private ?RuntimeException $error = null;
    /** @var list<SourceOutcome>|null Shared with the accepted roster until the handoff. */
    private ?array $sources = null;
    public private(set) ?string $candidate = null;
    public private(set) ?string $maintenanceWarning = null;

    public function __construct(
        private readonly ProjectFilesInterface $files,
        private readonly string $build,
        AssignmentRecordsInterface $assignments,
        ?InstallLimits $imageLimits = null,
    ) {
        $this->writer = new ObservationWriter($assignments);
        if ($imageLimits === null) {
            $this->pending = $files->begin();
        } else {
            $this->pending = new ImageCandidate($files, $this->writer->verifier($imageLimits, $build));
        }
    }

    /** @param list<SourceOutcome> $outcomes */
    public function sources(array $outcomes): void
    {
        if ($this->sources !== null) {
            throw new LogicException('Duplicate source transfer.');
        }
        $this->sources = $outcomes;
        if ($this->pending instanceof ImageCandidate) {
            $this->error = $this->pending->sources($this->writer->sourceRows($outcomes));

            return;
        }
        try {
            $this->pending->append($this->writer->sources($outcomes));
        } catch (RuntimeException $error) {
            // Preserve the ordinary check result. The failed document cannot be published.
            $this->error = $error;
        }
    }

    /**
     * @param Closure(): void $checkCancellation
     */
    public function publish(AnalysisObservation $observation, ?string $pin, Closure $checkCancellation): SnapshotSelection
    {
        $category = $pin === null ? HistoryCategory::Explicit : HistoryCategory::Pin;

        $publication = $this->finish($observation, $category, $pin, $checkCancellation);

        $this->maintain($publication);

        return new SnapshotSelection(SnapshotSelection::createdSummary($publication, $observation, $this->maintenanceWarning), $observation);
    }

    /**
     * @param Closure(): void $checkCancellation
     */
    public function refresh(AnalysisObservation $observation, string $reason, Closure $checkCancellation): SnapshotSelection
    {
        $publication = $this->finish($observation, HistoryCategory::Automatic, null, $checkCancellation);
        $this->maintain($publication);
        $summary = SnapshotSelection::createdSummary($publication, $observation, $this->maintenanceWarning);
        $summary['status'] = 'refreshed';
        $summary['reason'] = $reason;
        if (!$observation->hasReuseProof()) {
            $summary['warning'] = trim(($summary['warning'] ?? '') . ' The new snapshot lacks reusable evidence.');
        }

        return new SnapshotSelection($summary, $observation);
    }

    /** @param Closure(): void $checkCancellation */
    public function publishAutomatic(AnalysisObservation $observation, Closure $checkCancellation): string
    {
        $publication = $this->finish($observation, HistoryCategory::Automatic, null, $checkCancellation);
        $this->maintain($publication);

        return $publication->id;
    }

    private function maintain(Publication $publication): void
    {
        $history = new SnapshotHistory($this->files);
        try {
            $skipped = $history->age($publication->created)['skipped'];
            if ($publication->category === HistoryCategory::Automatic) {
                $skipped = max($skipped, $history->trim()['skipped']);
            }
            if ($skipped > 0) {
                $this->maintenanceWarning = \sprintf('Snapshot cleanup skipped %d entries.', $skipped);
            }
        } catch (RuntimeException $error) {
            // A maintenance failure cannot undo an already published snapshot.
            $this->maintenanceWarning = $error->getMessage();
        }

    }

    /** @param Closure(): void $checkCancellation */
    private function finish(AnalysisObservation $observation, HistoryCategory $category, ?string $pin, Closure $checkCancellation): Publication
    {
        if ($this->error !== null) {
            throw $this->error;
        }
        if ($this->candidate !== null || $this->sources !== $observation->roster->evidence['outcomes']) {
            throw new LogicException('Expected one complete source transfer.');
        }
        $this->sources = null;
        $publication = $this->writer->publication(
            $observation,
            $this->files->projectKey(),
            $this->build,
            $category,
            $pin,
            time(),
        );
        $this->candidate = $publication->id;
        if ($this->pending instanceof PendingFileInterface) {
            $this->pending->publish($this->writer->finish($observation, $publication), $publication->suffix(), $checkCancellation);
        } else {
            $this->pending->publish($this->writer->sections($observation, $publication), $observation, $publication, $checkCancellation);
        }

        return $publication;
    }

    /** @return 'pending'|'attempting'|'committed' */
    public function publicationState(): string
    {
        return $this->pending->publicationState();
    }

    public function discard(): void
    {
        $this->sources = null;
        $this->pending->discard();
    }
}
