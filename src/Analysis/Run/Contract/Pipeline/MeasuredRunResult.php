<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Pipeline;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceTree;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\SubjectCoverageFacts;
use Qualimetrix\Analysis\Run\Collection\MatchedSourceVersion;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementOutcome;

final class MeasuredRunResult
{
    /** @var array<string, string> */
    public private(set) array $matchedVersions = [];
    public private(set) ?MovementOutcome $movement = null;

    public function __construct(
        public readonly MetricRepositoryInterface $repository,
        public readonly AnalysisCoverage $coverage,
        public readonly ?NamespaceTree $namespaceTree,
        public readonly ?ProjectScopeMeasurement $projectScope,
        public readonly float $duration,
        public readonly SubjectCoverageFacts $subjectCoverage,
        public readonly ?string $metricsNotCollectedReason = null,
    ) {}

    public function isComplete(): bool
    {
        return $this->coverage->isComplete() && $this->movement?->status->isComplete() !== false;
    }

    /** @param array<string, string> $matchedVersions */
    public function withSourceEvidence(array $matchedVersions, ?MovementOutcome $movement = null): self
    {
        if ($this->movement !== null) {
            throw new InvalidArgumentException('Cannot replace evidence bound to a movement comparison.');
        }
        if ($matchedVersions === $this->matchedVersions && $movement === null) {
            return $this;
        }
        if ($matchedVersions !== []) {
            MatchedSourceVersion::assertAnalyzed($this->coverage->analyzedFiles, $matchedVersions);
        }
        $copy = clone $this;
        $copy->matchedVersions = $matchedVersions;
        $copy->movement = $movement;

        return $copy;
    }

    public function merge(self $other): self
    {
        if ($this->movement !== null || $other->movement !== null) {
            throw new InvalidArgumentException('Cannot merge a run bound to a movement comparison.');
        }
        if ($this->metricsNotCollectedReason !== $other->metricsNotCollectedReason) {
            throw new InvalidArgumentException('Cannot merge runs with different metric collection modes.');
        }

        $coverage = $this->coverage->merge($other->coverage);
        $projectScope = $this->projectScope ?? $other->projectScope;

        return new self(
            repository: $this->repository->mergedWith($other->repository) ?? $this->repository,
            coverage: $coverage,
            namespaceTree: $this->namespaceTree ?? $other->namespaceTree,
            projectScope: $projectScope,
            duration: max($this->duration, $other->duration),
            subjectCoverage: $this->mergedSubjectCoverage($other, $coverage, $projectScope),
            metricsNotCollectedReason: $this->metricsNotCollectedReason,
        );
    }

    private function mergedSubjectCoverage(self $other, AnalysisCoverage $coverage, ?ProjectScopeMeasurement $scope): SubjectCoverageFacts
    {
        return SubjectCoverageFacts::fromMeasured(
            $scope?->judgement() ?? new ProjectScopeJudgement(),
            $coverage->analyzedFiles,
            $coverage->failurePaths(),
        )->withGapsFrom($this->subjectCoverage)->withGapsFrom($other->subjectCoverage);
    }
}
