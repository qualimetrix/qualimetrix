<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Contract\Coverage;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Core\Path\RelativePath;

#[CoversClass(AnalysisCoverage::class)]
#[CoversClass(AnalysisFailure::class)]
#[CoversClass(AnalysisFailureKind::class)]
final class AnalysisCoverageTest extends TestCase
{
    #[Test]
    public function itModelsEveryDiscoveredFileInExactlyOneTerminalState(): void
    {
        $coverage = new AnalysisCoverage(
            analyzedFiles: [RelativePath::fromString('src/B.php'), RelativePath::fromString('src/A.php')],
            generatedExcludedFiles: [RelativePath::fromString('var/Generated.php')],
            failures: [
                new AnalysisFailure(
                    RelativePath::fromString('src/Broken.php'),
                    AnalysisFailureKind::Parse,
                    'Unexpected token',
                ),
            ],
        );

        self::assertSame(4, $coverage->discoveredFiles());
        self::assertSame(2, $coverage->analyzedFilesCount());
        self::assertSame(1, $coverage->generatedExcludedFilesCount());
        self::assertSame(1, $coverage->failedFilesCount());
        self::assertFalse($coverage->isComplete());
        self::assertSame(['src/A.php', 'src/B.php'], self::pathValues($coverage->analyzedFiles));
    }

    /**
     * A failure that may be a directory hides whatever lies beneath it; any
     * other is one known file.
     */
    #[Test]
    public function itSeparatesFailedFilesFromFailedDirectories(): void
    {
        $failures = [];
        foreach (AnalysisFailureKind::cases() as $kind) {
            $failures[] = new AnalysisFailure(RelativePath::fromString('src/' . $kind->value), $kind, 'failed');
        }
        $coverage = new AnalysisCoverage([RelativePath::fromString('src/Ok.php')], [RelativePath::fromString('src/Gen.php')], $failures);

        self::assertSame(['src/Gen.php'], self::pathValues($coverage->fileUniverse()['generatedExcluded']));
        self::assertSame(
            [
                'src/directory-symlink', 'src/file-symlink', 'src/not-regular-file', 'src/parse',
                'src/processing', 'src/unreadable-directory', 'src/unreadable-entry', 'src/unreadable-file',
            ],
            self::pathValues($coverage->failurePaths()),
        );
        self::assertSame(
            ['src/directory-symlink', 'src/unreadable-directory', 'src/unreadable-entry'],
            self::pathValues($coverage->fileUniverse()['failedDirectories']),
        );
        self::assertSame(
            ['src/file-symlink', 'src/not-regular-file', 'src/parse', 'src/processing', 'src/unreadable-file'],
            self::pathValues($coverage->fileUniverse()['failedFiles']),
        );
    }

    #[Test]
    public function itTreatsGeneratedExclusionsAsCompleteCoverage(): void
    {
        $coverage = new AnalysisCoverage(
            analyzedFiles: [],
            generatedExcludedFiles: [RelativePath::fromString('Generated.php')],
            failures: [],
        );

        self::assertTrue($coverage->isComplete());
    }

    #[Test]
    public function itRejectsMoreThanOneTerminalStateForTheSamePath(): void
    {
        $path = RelativePath::fromString('src/Duplicate.php');

        $this->expectException(LogicException::class);

        new AnalysisCoverage(
            analyzedFiles: [$path],
            generatedExcludedFiles: [],
            failures: [new AnalysisFailure($path, AnalysisFailureKind::Processing, 'Worker crashed')],
        );
    }

    #[Test]
    public function itMergesCoverageDeterministically(): void
    {
        $left = new AnalysisCoverage(
            analyzedFiles: [RelativePath::fromString('src/Z.php')],
            generatedExcludedFiles: [],
            failures: [],
        );
        $right = new AnalysisCoverage(
            analyzedFiles: [RelativePath::fromString('src/A.php')],
            generatedExcludedFiles: [RelativePath::fromString('src/Generated.php')],
            failures: [],
        );

        $merged = $left->merge($right);

        self::assertSame(['src/A.php', 'src/Z.php'], self::pathValues($merged->analyzedFiles));
        self::assertSame(3, $merged->discoveredFiles());
    }

    #[Test]
    public function itGivesASkippedEntryATerminalStateThatMakesTheRunIncomplete(): void
    {
        $coverage = new AnalysisCoverage(
            analyzedFiles: [RelativePath::fromString('src/A.php')],
            generatedExcludedFiles: [],
            failures: [],
        );

        $withSkip = $coverage->withSkipped(
            RelativePath::fromString('src/linked'),
            AnalysisFailureKind::DirectorySymlink,
            'Symbolic link to a directory is not traversed',
        );

        self::assertTrue($coverage->isComplete(), 'The original is untouched');
        self::assertFalse($withSkip->isComplete());
        self::assertSame(2, $withSkip->discoveredFiles());
        self::assertSame(1, $withSkip->failedFilesCount());
        self::assertSame('src/linked', $withSkip->failures[0]->path->value());
        self::assertSame(AnalysisFailureKind::DirectorySymlink, $withSkip->failures[0]->kind);
    }

    #[Test]
    public function itRefusesASkipForAPathThatAlreadyHasATerminalState(): void
    {
        $coverage = new AnalysisCoverage(
            analyzedFiles: [RelativePath::fromString('src/A.php')],
            generatedExcludedFiles: [],
            failures: [],
        );

        $this->expectException(LogicException::class);

        $coverage->withSkipped(
            RelativePath::fromString('src/A.php'),
            AnalysisFailureKind::NotRegularFile,
            'Discovered entry is not a regular file',
        );
    }

    /**
     * @param list<RelativePath> $paths
     *
     * @return list<string>
     */
    private static function pathValues(array $paths): array
    {
        return array_map(static fn(RelativePath $path): string => $path->value(), $paths);
    }
}
