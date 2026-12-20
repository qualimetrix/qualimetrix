<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Coverage;

use LogicException;
use Qualimetrix\Core\Path\RelativePath;

/**
 * Canonical coverage of a complete analysis run.
 *
 * Every discovered path has exactly one terminal state. Generated exclusions
 * are intentional and therefore keep the run complete; failures do not.
 */
final readonly class AnalysisCoverage
{
    /** @var list<RelativePath> */
    public array $analyzedFiles;

    /** @var list<RelativePath> */
    public array $generatedExcludedFiles;

    /** @var list<AnalysisFailure> */
    public array $failures;

    /** @var list<RelativePath> */
    public array $excluded;

    /**
     * @param list<RelativePath> $analyzedFiles
     * @param list<RelativePath> $generatedExcludedFiles
     * @param list<AnalysisFailure> $failures
     * @param list<RelativePath> $excluded Named entries intentionally removed by authored excludes
     */
    public function __construct(
        array $analyzedFiles,
        array $generatedExcludedFiles,
        array $failures,
        array $excluded = [],
    ) {
        usort($analyzedFiles, self::comparePaths(...));
        usort($generatedExcludedFiles, self::comparePaths(...));
        usort($excluded, self::comparePaths(...));
        usort(
            $failures,
            static fn(AnalysisFailure $left, AnalysisFailure $right): int => strcmp(
                $left->path->value(),
                $right->path->value(),
            ),
        );

        $this->analyzedFiles = $analyzedFiles;
        $this->generatedExcludedFiles = $generatedExcludedFiles;
        $this->failures = $failures;
        $this->excluded = $excluded;

        $terminalPaths = [];
        foreach ($this->analyzedFiles as $path) {
            self::claimPath($terminalPaths, $path, 'analyzed');
        }
        foreach ($this->generatedExcludedFiles as $path) {
            self::claimPath($terminalPaths, $path, 'generated-excluded');
        }
        foreach ($this->failures as $failure) {
            self::claimPath($terminalPaths, $failure->path, 'failure');
        }
        foreach ($this->excluded as $path) {
            self::claimPath($terminalPaths, $path, 'excluded');
        }
    }

    public function discoveredFiles(): int
    {
        return $this->analyzedFilesCount()
            + $this->generatedExcludedFilesCount()
            + $this->failedFilesCount();
    }

    public function analyzedFilesCount(): int
    {
        return \count($this->analyzedFiles);
    }

    public function generatedExcludedFilesCount(): int
    {
        return \count($this->generatedExcludedFiles);
    }

    public function failedFilesCount(): int
    {
        return \count($this->failures);
    }

    /** @return list<RelativePath> Includes directories whose contents could not be enumerated. */
    public function failurePaths(): array
    {
        return self::pathsOf($this->failures);
    }

    /**
     * The analysed files beside the entries the run could not analyse, those
     * that may be a directory whose contents it never saw kept apart, and the
     * files it discovered but left out as generated.
     *
     * @return array{analysed: list<RelativePath>, failedFiles: list<RelativePath>, failedDirectories: list<RelativePath>, generatedExcluded: list<RelativePath>}
     */
    public function fileUniverse(): array
    {
        return [
            'analysed' => $this->analyzedFiles,
            'failedFiles' => self::pathsOf(array_filter($this->failures, static fn(AnalysisFailure $failure): bool => !$failure->kind->hidesEntriesBeneath())),
            'failedDirectories' => self::pathsOf(array_filter($this->failures, static fn(AnalysisFailure $failure): bool => $failure->kind->hidesEntriesBeneath())),
            'generatedExcluded' => $this->generatedExcludedFiles,
        ];
    }

    /**
     * @param array<int, AnalysisFailure> $failures
     *
     * @return list<RelativePath>
     */
    private static function pathsOf(array $failures): array
    {
        return array_values(array_map(static fn(AnalysisFailure $failure): RelativePath => $failure->path, $failures));
    }

    public function excludedCount(): int
    {
        return \count($this->excluded);
    }

    public function skippedFilesCount(): int
    {
        return $this->generatedExcludedFilesCount() + $this->failedFilesCount();
    }

    public function isComplete(): bool
    {
        return $this->failures === [];
    }

    public function isIntentionallyEmpty(): bool
    {
        return $this->analyzedFiles === [] && $this->isComplete()
            && ($this->excluded !== [] || $this->generatedExcludedFiles !== []);
    }

    /**
     * Records an entry that never became a unit of analysis — a directory
     * symlink, a non-regular file, a directory that could not be listed.
     *
     * It lands among the failures rather than in a bucket of its own so that
     * it reaches every reader that already reports incompleteness: the exit
     * code, the machine formats and the text report. A skip that only a new
     * field knows about is the same silence with a different name.
     */
    public function withSkipped(RelativePath $path, AnalysisFailureKind $reason, string $detail): self
    {
        return new self(
            $this->analyzedFiles,
            $this->generatedExcludedFiles,
            [...$this->failures, new AnalysisFailure($path, $reason, $detail)],
            $this->excluded,
        );
    }

    public function merge(self $other): self
    {
        return new self(
            [...$this->analyzedFiles, ...$other->analyzedFiles],
            [...$this->generatedExcludedFiles, ...$other->generatedExcludedFiles],
            [...$this->failures, ...$other->failures],
            [...$this->excluded, ...$other->excluded],
        );
    }

    /** @param array<string, string> $claimed */
    private static function claimPath(array &$claimed, RelativePath $path, string $state): void
    {
        $value = $path->value();
        if (isset($claimed[$value])) {
            throw new LogicException(\sprintf(
                'Analysis path "%s" has multiple terminal states: %s and %s',
                $value,
                $claimed[$value],
                $state,
            ));
        }

        $claimed[$value] = $state;
    }

    private static function comparePaths(RelativePath $left, RelativePath $right): int
    {
        return strcmp($left->value(), $right->value());
    }
}
