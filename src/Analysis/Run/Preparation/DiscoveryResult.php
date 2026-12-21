<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\SkippedEntry;
use Qualimetrix\Core\Path\RelativePath;

/** The path and scope facts established by one discovery pass. */
final readonly class DiscoveryResult
{
    /**
     * @param list<RelativePath> $eligiblePaths
     * @param array<string, RelativePath> $publishedByInput
     * @param list<AnalysisFailure> $skippedFailures
     */
    public function __construct(
        public ProjectScopeMeasurement $measuredScope,
        public array $eligiblePaths,
        public array $publishedByInput,
        public array $skippedFailures,
        public DiscoveredProjectFiles $discoveredFiles,
    ) {}

    /**
     * @param list<RelativePath> $eligiblePaths
     * @param array<string, RelativePath> $publishedByInput
     */
    public static function fromDiscovery(
        RunConfiguration $configuration,
        ProjectScopeMeasurement $measuredScope,
        DiscoveredProjectFiles $discoveredFiles,
        array $eligiblePaths,
        array $publishedByInput,
    ): self {
        $skipped = array_map(
            static fn(SkippedEntry $skip): AnalysisFailure => new AnalysisFailure(
                $skip->relativeTo($configuration->projectRoot),
                $skip->reason,
                $skip->detail,
            ),
            $discoveredFiles->skippedEntries,
        );

        return new self($measuredScope, $eligiblePaths, $publishedByInput, $skipped, $discoveredFiles);
    }

    /**
     * @param list<RelativePath> $analyzedFiles
     * @param list<\Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult> $collectionFailures
     * @param list<AnalysisFailure> $inspectionFailures
     */
    public function coverage(array $analyzedFiles, array $collectionFailures, array $inspectionFailures): AnalysisCoverage
    {
        $failures = array_map(
            static function ($failure): AnalysisFailure {
                return new AnalysisFailure(
                    $failure->filePath,
                    match ($failure->failureKind()) {
                        FileProcessingFailureKind::Parse => AnalysisFailureKind::Parse,
                        FileProcessingFailureKind::UnreadableFile => AnalysisFailureKind::UnreadableFile,
                        FileProcessingFailureKind::Processing => AnalysisFailureKind::Processing,
                    },
                    $failure->error(),
                );
            },
            $collectionFailures,
        );

        $collectionFailurePaths = [];
        foreach ($failures as $failure) {
            $collectionFailurePaths[$failure->path->value()] = true;
        }

        $lateFailures = [];
        foreach ($inspectionFailures as $failure) {
            $key = $failure->path->value();
            if (!isset($collectionFailurePaths[$key])) {
                $lateFailures[$key] ??= $failure;
            }
        }

        $analyzed = array_values(array_filter(
            $analyzedFiles,
            static fn(RelativePath $path): bool => !isset($lateFailures[$path->value()]),
        ));

        $coverage = new AnalysisCoverage(
            $analyzed,
            $this->discoveredFiles->generatedExcludedFiles,
            [...$failures, ...array_values($lateFailures)],
            $this->discoveredFiles->namedExcluded,
        );

        // A skipped entry is a discovered path with a terminal state, so it
        // belongs on both sides of the invariant below — not only in the
        // coverage it is recorded in.
        $skippedPaths = [];
        foreach ($this->skippedFailures as $skip) {
            $skippedPaths[] = $skip->path;
            $coverage = $coverage->withSkipped($skip->path, $skip->kind, $skip->message);
        }

        $this->assertCoverageMatchesDiscovery($coverage, [...$this->eligiblePaths, ...$skippedPaths]);

        return $coverage;
    }

    /** @param list<RelativePath> $eligiblePaths */
    private function assertCoverageMatchesDiscovery(AnalysisCoverage $coverage, array $eligiblePaths): void
    {
        $expected = array_map(static fn(RelativePath $path): string => $path->value(), $eligiblePaths);
        sort($expected);

        $actual = array_map(
            static fn(RelativePath $path): string => $path->value(),
            $coverage->analyzedFiles,
        );
        foreach ($coverage->failures as $failure) {
            $actual[] = $failure->path->value();
        }
        sort($actual);

        if ($actual !== $expected) {
            throw new LogicException('Collection terminal states do not match the discovered analysis paths');
        }
    }
}
