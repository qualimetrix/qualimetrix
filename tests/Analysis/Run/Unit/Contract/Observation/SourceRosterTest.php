<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Contract\Observation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRoster;

#[CoversClass(SourceRoster::class)]
final class SourceRosterTest extends TestCase
{
    /**
     * @param list<string> $removed
     * @param list<string> $inspection
     */
    #[Test]
    #[TestWith([[], [], true])]
    #[TestWith([['first.php', 'second.php'], [], false])]
    #[TestWith([[], ['late.php'], false])]
    public function itChecksRetriesAndInspectionEvenWithoutASelectionProblem(array $removed, array $inspection, bool $reusable): void
    {
        $roster = new SourceRoster(
            [],
            ['outcomes' => [], 'removedPaths' => $removed, 'inspectionFailures' => $inspection],
            ['analyzedFiles' => [], 'generatedExcludedFiles' => [], 'excluded' => [], 'failures' => []],
            [
                'policy' => 'Include', 'problem' => null, 'candidates' => [], 'winnerLinks' => '',
                'roots' => [['/src', 'Directory']], 'addresses' => ['/src' => '/src'], 'links' => ['/src' => false],
                'skips' => [], 'skippedEntries' => [], 'namedExcluded' => [], 'selectorVerdicts' => [],
                'missingByPaths' => [], 'unlistableOutside' => [], 'hiddenOutsideDirectories' => [],
                'namedFilesOnly' => false, 'generatedExcluded' => 0, 'unlistableOutsideRoot' => null, 'missingBeyondRoot' => 0, 'removedCode' => null,
            ],
            new ProjectScopeJudgement(),
        );
        self::assertSame(\count($removed), $roster->retries);
        self::assertSame($reusable, $roster->reusable);
    }
}
