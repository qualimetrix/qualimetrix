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
use RuntimeException;

#[CoversClass(ClosedInstall::class)]
final class ClosedInstallTest extends TestCase
{
    #[Test]
    public function itReservesTheWholeAnswerIndexBeforeSpellingAndAncestryShareIt(): void
    {
        $miss = new InstallAnswer(ExternalSupertypes::notPlaced(), null, null, null);
        $answers = [];
        for ($i = 0; $i <= 32; ++$i) {
            $answers['Type' . $i] = $miss;
        }
        $install = new InstallEvidence(true, $answers, ['Type0', 'Type32'], [], false);
        $failure = new RuntimeException('Insufficient memory.');
        $caught = null;
        try {
            new ClosedInstall($install, static function (int $bytes) use ($failure): void {
                if ($bytes >= 32 * 80) {
                    throw $failure;
                }
            });
        } catch (RuntimeException $error) {
            $caught = $error;
        }
        self::assertSame($failure, $caught);

        $reader = new ClosedInstall($install);
        for ($i = 0; $i < 32; ++$i) {
            self::assertNull($reader->declaredSpelling('Type' . $i));
        }
        self::assertFalse($reader->supertypesOf('Type0')->placed);
        self::assertFalse($reader->exhausted());
        self::assertFalse($reader->supertypesOf('Type32')->placed);
        self::assertTrue($reader->exhausted());
    }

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
