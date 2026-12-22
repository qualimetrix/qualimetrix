<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\ExternalAnswerUnavailable;
use Qualimetrix\Analysis\Snapshot\Capture\ClosedInstall;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallAnswer;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;

#[CoversClass(ClosedInstall::class)]
final class ClosedInstallTest extends TestCase
{
    #[Test]
    public function itRequiresAllQuestionsAndAllAnswersIncludingMisses(): void
    {
        $closed = $this->reader();
        self::assertFalse($closed->isConfigured());
        self::assertFalse($closed->supertypesOf('A')->placed);
        self::assertFalse($closed->exhausted());
        self::assertFalse($closed->supertypesOf('A')->placed);
        self::assertFalse($closed->exhausted());
        self::assertNull($closed->declaredSpelling('B'));
        self::assertTrue($closed->exhausted());
    }

    #[Test]
    #[TestWith(['spelling'])]
    #[TestWith(['order'])]
    #[TestWith(['case'])]
    #[TestWith(['surplus'])]
    public function itRefusesMissingOrOutOfSequenceQuestions(string $scenario): void
    {
        $closed = $this->reader();
        $this->expectException(ExternalAnswerUnavailable::class);
        if ($scenario === 'spelling') {
            $closed->declaredSpelling('b');
        }
        if ($scenario === 'order') {
            $closed->supertypesOf('A');
        }
        $closed->isConfigured();
        $closed->supertypesOf($scenario === 'case' ? 'a' : 'A');
        $closed->supertypesOf('A');
        if ($scenario === 'surplus') {
            $closed->isConfigured();
        }
    }

    private function reader(): ClosedInstall
    {
        $miss = new InstallAnswer(ExternalSupertypes::notPlaced(), null, null, null);

        return new ClosedInstall(new InstallEvidence(false, ['A' => $miss, 'B' => $miss], [false, 'A', 'A'], [], false));
    }
}
