<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

use LogicException;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression;
use Qualimetrix\Analysis\Policy\Inline\Contract\Threshold\ThresholdDiagnostic;
use Qualimetrix\Analysis\Run\Collection\MatchedSourceVersion;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Serializable terminal state of processing one file. */
final readonly class FileProcessingResult
{
    private function __construct(
        public RelativePath $filePath,
        private ?SuccessfulFileProcessing $success,
        private ?FileProcessingFailureKind $failureKind,
        private ?string $error,
        private CollectionMode $mode = CollectionMode::Full,
        public ?MatchedSourceVersion $matchedVersion = null,
        public ?SourceOutcome $observation = null,
    ) {
        $completeSuccess = $this->success !== null && $this->failureKind === null && $this->error === null;
        $completeFailure = $this->success === null && $this->failureKind !== null && $this->error !== null && $this->matchedVersion === null;
        if (!$completeSuccess && !$completeFailure) {
            throw new LogicException('File processing result must contain exactly one terminal state');
        }
    }

    public static function fromMeasurement(
        RelativePath $filePath,
        SuccessfulFileProcessing $payload,
        CollectionMode $mode,
        ?SourceRequest $request,
        string $source,
        ?SourceProof $proof = null,
    ): self {
        $matched = MatchedSourceVersion::fromBytes($request?->version, $source);
        $observation = SourceOutcome::forResult($request?->slot, null, $proof);

        return new self($filePath, $payload, null, null, $mode, $matched, $observation);
    }

    public static function success(
        RelativePath $filePath,
        SuccessfulFileProcessing $payload,
        CollectionMode $mode = CollectionMode::Full,
        ?MatchedSourceVersion $matchedVersion = null,
    ): self {
        return new self($filePath, $payload, null, null, $mode, $matchedVersion);
    }

    public static function failure(
        RelativePath $filePath,
        string $error,
        FileProcessingFailureKind $kind = FileProcessingFailureKind::Processing,
        ?SourceRequest $request = null,
        ?SourceProof $proof = null,
    ): self {
        return new self($filePath, null, $kind, $error, observation: SourceOutcome::forResult($request?->slot, $kind, $proof));
    }

    public function isSuccessful(): bool
    {
        return $this->success !== null;
    }

    public function assertMode(CollectionMode $mode): void
    {
        $payload = $this->successfulPayload();
        if ($this->mode !== $mode) {
            throw new LogicException('Incomplete collection evidence for ' . $this->filePath->value());
        }
        $payload->assertMode($mode, $this->filePath);
    }

    public function fileBag(): MetricBag
    {
        return $this->successfulPayload()->fileBag;
    }

    /** @return list<CallableWithMetrics> */
    public function callableMetrics(): array
    {
        return $this->successfulPayload()->callableMetrics;
    }

    /** @return array<string, array{subject: MetricSubject, metrics: MetricBag, line: int, start: int}> */
    public function classMetrics(): array
    {
        return $this->successfulPayload()->classMetrics;
    }

    /** @return array<string, array{symbolPath: SymbolPath, metrics: MetricBag, line: int}> */
    public function namespaceMetrics(): array
    {
        return $this->successfulPayload()->namespaceMetrics;
    }

    /** @return list<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency> */
    public function dependencies(): array
    {
        return $this->successfulPayload()->dependencies;
    }

    /** @return list<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration> */
    public function classLikeDeclarations(): array
    {
        return $this->successfulPayload()->classLikeDeclarations;
    }

    /** @return list<Suppression> */
    public function suppressions(): array
    {
        return $this->successfulPayload()->suppressions;
    }

    /** @return list<ThresholdOverride> */
    public function thresholdOverrides(): array
    {
        return $this->successfulPayload()->thresholdOverrides;
    }

    /** @return list<ThresholdDiagnostic> */
    public function thresholdDiagnostics(): array
    {
        return $this->successfulPayload()->thresholdDiagnostics;
    }

    public function failureKind(): FileProcessingFailureKind
    {
        return $this->failureKind ?? throw new LogicException('Successful file processing has no failure');
    }

    public function error(): string
    {
        return $this->error ?? throw new LogicException('Successful file processing has no failure');
    }

    private function successfulPayload(): SuccessfulFileProcessing
    {
        return $this->success ?? throw new LogicException('Failed file processing has no collected data');
    }
}
