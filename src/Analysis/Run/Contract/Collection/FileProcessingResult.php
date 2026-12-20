<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

use LogicException;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionOwner;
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
        ?SourceVersionInterface $version,
        string $source,
    ): self {
        return self::success($filePath, $payload, $mode, MatchedSourceVersion::fromBytes($version, $source));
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
    ): self {
        return new self($filePath, null, $kind, $error);
    }

    public function isSuccessful(): bool
    {
        return $this->success !== null;
    }

    public function assertMode(CollectionMode $mode): void
    {
        $payload = $this->successfulPayload();
        $expected = [];
        if ($mode === CollectionMode::Declarations) {
            foreach (TraitCompositionOwner::cases() as $owner) {
                $expected[] = ['owner' => $owner->value, 'file' => $this->filePath->value()];
            }
        }
        if ($this->mode !== $mode || $payload->fileBag->entries(TraitCompositionOwner::FILE_COMPLETION) !== $expected) {
            throw new LogicException('Incomplete collection evidence for ' . $this->filePath->value());
        }
        if ($mode === CollectionMode::Declarations) {
            $this->verifyDeclarations($payload);
        }
    }

    private function verifyDeclarations(SuccessfulFileProcessing $payload): void
    {
        $roster = [];
        foreach ($payload->classLikeDeclarations as $class) {
            $key = MetricSubject::declaration($class->declaration)->toCanonical();
            if (!$class->declaration->file->equals($this->filePath) || isset($roster[$key]) || !isset($payload->classMetrics[$key]) || $payload->classMetrics[$key]['subject']->toCanonical() !== $key) {
                throw new LogicException("Invalid declaration evidence: $key");
            }
            $roster[$key] = true;
        }
        if (\count($roster) !== \count($payload->classMetrics) || $payload->callableMetrics !== []) {
            throw new LogicException('Unexpected declaration evidence for ' . $this->filePath->value());
        }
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
