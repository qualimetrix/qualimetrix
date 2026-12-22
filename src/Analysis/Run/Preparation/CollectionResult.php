<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuild;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression;
use Qualimetrix\Analysis\Policy\Inline\Contract\Threshold\ThresholdDiagnostic;
use Qualimetrix\Analysis\Run\Collection\MatchedSourceVersion;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Measurement\CompletedMeasurements;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;

/**
 * The measured state and source observations produced by collection.
 *
 * @phpstan-import-type AssignmentFacts from ObservedPreparation
 */
final readonly class CollectionResult
{
    /**
     * @param array{inputs: list<SplFileInfo>, files: list<RelativePath>, matches: array<string, MatchedSourceVersion>, failures: list<FileProcessingResult>} $sourceOutcomes
     * @param array<string, list<Suppression>> $suppressions
     * @param array<string, list<ThresholdOverride>> $thresholdOverrides
     * @param array<string, list<ThresholdDiagnostic>> $thresholdDiagnostics
     */
    public function __construct(
        public MetricRepositoryInterface $repository,
        public DependencyGraphBuild $graphBuild,
        public CompletedMeasurements $measurements,
        public array $sourceOutcomes,
        public array $suppressions,
        public array $thresholdOverrides,
        public array $thresholdDiagnostics,
    ) {}

    /** @param AssignmentFacts|null $assignment */
    public function observations(PreparedSelection|CollectionEvidence|null $evidence, ?ObservedPreparation $observation, ?array $assignment): PreparedObservations
    {
        return new PreparedObservations($evidence, $this->graphBuild->input, $observation?->confirm($assignment));
    }
}
