<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Finding\Unit\Contract\ProjectScope;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\SubjectCoverageFacts;
use Qualimetrix\Core\Path\RelativePath;

#[CoversClass(SubjectCoverageFacts::class)]
final class SubjectCoverageFactsTest extends TestCase
{
    #[Test]
    public function itPreservesWithheldOccurrencesThroughEveryCoverageCopy(): void
    {
        $file = RelativePath::fromString('src/A.php');
        $measured = SubjectCoverageFacts::fromMeasured(new ProjectScopeJudgement(), [$file], []);
        $first = $measured->withWithheldValues([['channel' => 'audit', 'occurrence' => 'first']]);
        $channel = $first->withChannelGap('missing');
        $files = $channel->withFileGaps('partial', [$file]);
        $second = $files->withWithheldValues([['channel' => 'audit', 'occurrence' => 'second']]);

        self::assertFalse($measured->withheldValue('audit', 'first'));
        foreach ([$first, $channel, $files, $second] as $copy) {
            self::assertTrue($copy->withheldValue('audit', 'first'));
            self::assertFalse($copy->withheldValue('other', 'first'));
            self::assertFalse($copy->withheldValue('audit', null));
        }
        self::assertFalse($files->withheldValue('audit', 'second'));
        self::assertTrue($second->withheldValue('audit', 'second'));
        self::assertFalse($second->canProveAbsence('missing'));
        self::assertFalse($second->canProveAbsence('partial', $file));
    }

    #[Test]
    public function itMergesWithheldOccurrencesFromBothSidesWithinAndAcrossChannels(): void
    {
        $measured = SubjectCoverageFacts::fromMeasured(new ProjectScopeJudgement(), [], []);
        $left = $measured->withWithheldValues([['channel' => 'audit', 'occurrence' => 'left']]);
        $right = $measured->withWithheldValues([
            ['channel' => 'audit', 'occurrence' => 'right'],
            ['channel' => 'other', 'occurrence' => 'second'],
        ]);
        foreach ([$left->withGapsFrom($right), $right->withGapsFrom($left)] as $merged) {
            self::assertTrue($merged->withheldValue('audit', 'left'));
            self::assertTrue($merged->withheldValue('audit', 'right'));
            self::assertTrue($merged->withheldValue('other', 'second'));
            self::assertFalse($merged->withheldValue('audit', 'second'));
            self::assertFalse($merged->withheldValue('other', 'right'));
        }
    }
}
