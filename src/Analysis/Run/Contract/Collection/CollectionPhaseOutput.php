<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression;
use Qualimetrix\Analysis\Policy\Inline\Contract\Threshold\ThresholdDiagnostic;
use Qualimetrix\Analysis\Run\Collection\MatchedSourceVersion;
use Qualimetrix\Core\Path\RelativePath;

/** Complete output of the collection phase. */
final class CollectionPhaseOutput
{
    /** @var array<string, MatchedSourceVersion> */
    public private(set) array $versionMatches = [];

    /** @var list<SourceOutcome>|null */
    public private(set) ?array $observations = null;

    /** @var array<string, SourceOutcome> Verified replies by original pathname; missing entries are unknown. */
    public private(set) array $requestedObservations = [];

    public readonly int $filesAnalyzed;
    public readonly int $filesSkipped;

    /**
     * @param list<RelativePath> $analyzedFiles
     * @param list<FileProcessingResult> $failures
     * @param list<ClassLikeDeclaration> $classLikeDeclarations
     * @param array<string, list<Suppression>> $suppressions
     * @param array<string, list<ThresholdOverride>> $thresholdOverrides
     * @param array<string, list<ThresholdDiagnostic>> $thresholdDiagnostics
     * @param list<Dependency> $dependencies
     */
    public function __construct(
        public readonly array $analyzedFiles,
        public readonly array $failures,
        public readonly array $classLikeDeclarations,
        public readonly array $suppressions = [],
        public readonly array $thresholdOverrides = [],
        public readonly array $thresholdDiagnostics = [],
        public readonly array $dependencies = [],
    ) {
        $terminalPaths = [];
        foreach ($this->analyzedFiles as $path) {
            self::claimPath($terminalPaths, $path, 'analyzed');
        }
        foreach ($this->failures as $failure) {
            if ($failure->isSuccessful()) {
                throw new LogicException('Collection failure list contains a successful result');
            }
            self::claimPath($terminalPaths, $failure->filePath, 'failure');
        }
        $this->filesAnalyzed = \count($this->analyzedFiles);
        $this->filesSkipped = \count($this->failures);
    }

    /**
     * @param list<SourceOutcome>|null $observations
     * @param array<string, SourceOutcome> $requestedObservations
     */
    public function withObservations(?array $observations, array $requestedObservations = []): self
    {
        if ($observations === null && $requestedObservations === []) {
            return $this;
        }
        $copy = clone $this;
        $copy->observations = $observations;
        $copy->requestedObservations = $requestedObservations;

        return $copy;
    }

    /** @param array<string, MatchedSourceVersion> $versionMatches */
    public function withVersionMatches(array $versionMatches): self
    {
        if ($versionMatches === $this->versionMatches) {
            return $this;
        }
        MatchedSourceVersion::assertAnalyzed($this->analyzedFiles, $versionMatches);
        $copy = clone $this;
        $copy->versionMatches = $versionMatches;

        return $copy;
    }

    /**
     * @param list<FileProcessingResult> $compositionFailures
     *
     * @return array{files: list<RelativePath>, matches: array<string, MatchedSourceVersion>, failures: list<FileProcessingResult>}
     */
    public function sourceOutcomes(array $compositionFailures): array
    {
        return [
            'files' => $this->analyzedFiles,
            'matches' => $this->versionMatches,
            'failures' => [...$this->failures, ...$compositionFailures],
        ];
    }

    public function totalFiles(): int
    {
        return $this->filesAnalyzed + $this->filesSkipped;
    }

    public function hasErrors(): bool
    {
        return $this->filesSkipped > 0;
    }

    /** @param array<string, string> $claimed */
    private static function claimPath(array &$claimed, RelativePath $path, string $state): void
    {
        $value = $path->value();
        if (isset($claimed[$value])) {
            throw new LogicException(\sprintf('Collection path "%s" has multiple terminal states: %s and %s', $value, $claimed[$value], $state));
        }
        $claimed[$value] = $state;
    }
}
