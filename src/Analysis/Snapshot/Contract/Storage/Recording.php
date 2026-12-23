<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Format\ObservationWriter;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use RuntimeException;

/**
 * One synchronous transfer. The caller must discard in finally, including on refusal.
 *
 * @phpstan-import-type Summary from SnapshotSummary
 */
final class Recording
{
    private readonly PendingFileInterface $pending;
    private readonly ObservationWriter $writer;
    private ?RuntimeException $error = null;
    /** @var list<SourceOutcome>|null Shared with the accepted roster until the handoff. */
    private ?array $sources = null;
    public private(set) ?string $candidate = null;

    public function __construct(private readonly ProjectFilesInterface $files, private readonly string $build, AssignmentRecordsInterface $assignments)
    {
        $this->writer = new ObservationWriter($assignments);
        $this->pending = $files->begin();
    }

    /** @param list<SourceOutcome> $outcomes */
    public function sources(array $outcomes): void
    {
        if ($this->sources !== null) {
            throw new LogicException('Duplicate source transfer.');
        }
        $this->sources = $outcomes;
        try {
            $this->pending->append($this->writer->sources($outcomes));
        } catch (RuntimeException $error) {
            // Preserve the ordinary check result. The failed document cannot be published.
            $this->error = $error;
        }
    }

    /**
     * @param Closure(): void $checkCancellation
     *
     * @return Summary
     */
    public function publish(AnalysisObservation $observation, ?string $pin, Closure $checkCancellation): array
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
            $pin === null ? HistoryCategory::Explicit : HistoryCategory::Pin,
            $pin,
            time(),
        );
        $this->candidate = $publication->id;
        $this->pending->publish($this->writer->finish($observation, $publication), $publication->suffix(), $checkCancellation);

        return SnapshotSummary::describe($publication, $observation);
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
