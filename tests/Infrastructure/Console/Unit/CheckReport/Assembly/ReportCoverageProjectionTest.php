<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit\CheckReport\Assembly;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\SubjectCoverageFacts;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MeasuredRunResult;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Infrastructure\Console\CheckReport\Assembly\ReportCoverageProjection;

#[CoversClass(ReportCoverageProjection::class)]
final class ReportCoverageProjectionTest extends TestCase
{
    #[Test]
    public function itProjectsNamedExclusionsFromProductionCoverage(): void
    {
        $coverage = new AnalysisCoverage([], [], [], [RelativePath::fromString('src/Legacy.php')]);
        $result = new MeasuredRunResult(
            repository: self::createStub(MetricRepositoryInterface::class),
            coverage: $coverage,
            namespaceTree: null,
            projectScope: null,
            duration: 0.1,
            subjectCoverage: SubjectCoverageFacts::fromMeasured(new ProjectScopeJudgement(), [], []),
        );

        self::assertSame(
            1,
            ReportCoverageProjection::of($result, AbsolutePath::fromString('/project'))->toArray()['excluded'],
        );
    }

    /**
     * A file inside the project is shown relative, because the rest of the
     * report is; a dependency outside it has no relative form and keeps the
     * absolute one.
     */
    #[Test]
    public function itRelativizesProjectPathsInAFailureMessageAndKeepsOutsidersAbsolute(): void
    {
        $projectRoot = '/project';
        $outsider = '/elsewhere/vendor/Dependency.php';

        $relativized = ReportCoverageProjection::failureMessage(
            'Parse error in ' . $projectRoot . '/src/Broken.php; dependency ' . $outsider,
            AbsolutePath::fromString($projectRoot),
        );

        self::assertStringNotContainsString($projectRoot . '/', $relativized);
        self::assertStringContainsString('src/Broken.php', $relativized);
        self::assertStringContainsString($outsider, $relativized);
    }
}
