<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Observation\Measurement;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MeasuredRunResult;
use Qualimetrix\Analysis\Run\Observation\Measurement\MeasurementDefinitions;
use Qualimetrix\Analysis\Run\Observation\Measurement\MeasurementSubjects;
use Qualimetrix\Analysis\Run\Observation\Measurement\MeasurementValues;
use WeakReference;

/**
 * Synchronous loan of the final result. Consume all iterators before releasing the pair.
 *
 * @phpstan-type DefinitionRow array{int, string, string, array{string, string, ?string, ?string}}
 * @phpstan-type SubjectRow array{int, string, string, ?int, array{?string, ?string, ?string, ?string, ?int, ?int, ?string, ?string, bool}}
 * @phpstan-type ValueRow array{int, int, int|float, 0|1|2|3}
 */
final class MeasurementRecords
{
    /** Keys with local evidence that a reader can check independently. */
    public const string DEPTH = MetricName::DESIGN_DIT;
    public const string UNRESOLVED = MetricName::DESIGN_DIT_UNRESOLVED;
    public const string PATHS = MetricName::COMPLEXITY_NPATH;

    private ?MeasurementDefinitions $catalog = null;

    private function __clone() {}

    /**
     * @param WeakReference<AnalysisResult> $result
     * @param WeakReference<MeasuredRunResult> $measured
     */
    private function __construct(
        private readonly WeakReference $result,
        private readonly WeakReference $measured,
        private readonly MetricDefinitionCatalogInterface $definitions,
        private readonly ResolvedComputedMetricDefinitions $formulas,
    ) {}

    public static function fromResult(AnalysisResult $result, MetricDefinitionCatalogInterface $definitions, ResolvedComputedMetricDefinitions $formulas): self
    {
        return new self(WeakReference::create($result), WeakReference::create($result->measured), $definitions, $formulas);
    }

    /** @return Closure(AnalysisResult): self */
    public static function pinned(MetricDefinitionCatalogInterface $definitions, ResolvedComputedMetricDefinitions $formulas): Closure
    {
        return static fn(AnalysisResult $result): self => self::fromResult($result, $definitions, $formulas);
    }

    public function measures(object $scope): bool
    {
        $result = $this->result->get();

        return $result !== null && $this->measured->get() === $result->measured && $result->measured->projectScope === $scope;
    }

    private function result(): AnalysisResult
    {
        return $this->result->get() ?? throw new LogicException('Released result.');
    }

    private function catalog(): MeasurementDefinitions
    {
        return $this->catalog ??= new MeasurementDefinitions($this->definitions->all(), $this->formulas->metadata());
    }

    public function mode(): MeasurementMode
    {
        return $this->reason() === null ? MeasurementMode::Full : MeasurementMode::None;
    }

    public function reason(): ?string
    {
        return $this->result()->measured->metricsNotCollectedReason;
    }

    /** @return iterable<list<mixed>> */
    public function summary(): iterable
    {
        $scope = $this->result()->measured->projectScope ?? throw new LogicException('Expected a measured scope.');
        yield ['scope', $scope->state()->value];
        foreach ($scope->reasonEntries() as $reason) {
            yield ['reason', $reason->kind->value];
        }
        foreach ($this->result()->computedMetricEvaluation->absences as $absence) {
            yield ['absence', $absence->level->value, $absence->metricName, $absence->missingKeysCount, $absence->noValueCount];
            foreach ($absence->missingKeys as $key) {
                yield ['missing', $key];
            }
            foreach ($absence->subjects as $subject) {
                yield ['sample', $subject->toCanonical()];
            }
        }
    }

    /** @return iterable<DefinitionRow> */
    public function definitions(): iterable
    {
        return $this->catalog()->rows();
    }

    /** @return iterable<SubjectRow> */
    public function subjects(): iterable
    {
        return MeasurementSubjects::rows($this->result()->measured->repository);
    }

    /** @return iterable<ValueRow> */
    public function values(): iterable
    {
        return MeasurementValues::rows($this->result()->measured->repository, $this->catalog());
    }
}
