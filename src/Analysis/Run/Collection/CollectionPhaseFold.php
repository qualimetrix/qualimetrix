<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Collection;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression;
use Qualimetrix\Analysis\Policy\Inline\Contract\Threshold\ThresholdDiagnostic;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionPhaseOutput;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Core\Path\RelativePath;

/**
 * Accumulates per-file results, in arrival order, into the collection phase
 * output. Inline controls are keyed by file path and a file without any is
 * left out of their maps.
 */
final class CollectionPhaseFold
{
    /** @var list<RelativePath> */
    private array $analyzedFiles = [];

    /** @var list<FileProcessingResult> */
    private array $failures = [];

    /** @var list<Dependency> */
    private array $dependencies = [];

    /** @var list<ClassLikeDeclaration> */
    private array $classLikeDeclarations = [];

    /** @var array<string, list<Suppression>> */
    private array $suppressions = [];

    /** @var array<string, list<ThresholdOverride>> */
    private array $thresholdOverrides = [];

    /** @var array<string, list<ThresholdDiagnostic>> */
    private array $thresholdDiagnostics = [];

    /** @var array<string, MatchedSourceVersion> */
    private array $versionMatches = [];

    /** @param array<string, SourceVersionInterface> $sourceVersions */
    public function __construct(private readonly array $sourceVersions = []) {}

    public function absorb(FileProcessingResult $result): void
    {
        if (!$result->isSuccessful()) {
            $this->failures[] = self::publishedFailure($result);

            return;
        }

        $filePathKey = $result->filePath->value();
        if ($result->matchedVersion !== null) {
            $expected = $this->sourceVersions[$filePathKey] ?? null;
            if ($expected?->key() !== $result->matchedVersion->key) {
                throw new LogicException('Unexpected version returned for ' . $filePathKey);
            }
            $this->versionMatches[$filePathKey] = $result->matchedVersion;
        }
        $this->analyzedFiles[] = $result->filePath;
        array_push($this->dependencies, ...$result->dependencies());
        array_push($this->classLikeDeclarations, ...$result->classLikeDeclarations());
        if ($result->suppressions() !== []) {
            $this->suppressions[$filePathKey] = $result->suppressions();
        }
        if ($result->thresholdOverrides() !== []) {
            $this->thresholdOverrides[$filePathKey] = $result->thresholdOverrides();
        }
        if ($result->thresholdDiagnostics() !== []) {
            $this->thresholdDiagnostics[$filePathKey] = $result->thresholdDiagnostics();
        }
    }

    /** Publish transport evidence through verified observations, never the failure list. */
    private static function publishedFailure(FileProcessingResult $result): FileProcessingResult
    {
        return $result->observation === null
            ? $result
            : FileProcessingResult::failure($result->filePath, $result->error(), $result->failureKind());
    }

    public function output(): CollectionPhaseOutput
    {
        return (new CollectionPhaseOutput(
            $this->analyzedFiles,
            $this->failures,
            $this->classLikeDeclarations,
            $this->suppressions,
            $this->thresholdOverrides,
            $this->thresholdDiagnostics,
            $this->dependencies,
        ))->withVersionMatches($this->versionMatches);
    }
}
