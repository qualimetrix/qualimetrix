<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Pipeline;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\DeclarationAttemptsInterface;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Analysis\Run\Pipeline\RunTransfer;
use ReflectionClass;
use stdClass;

#[CoversClass(RunTransfer::class)]
final class RunTransferTest extends TestCase
{
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itReleasesOnlyItsGenerationEvenWithoutEvidence(bool $current): void
    {
        $attempts = self::createMock(DeclarationAttemptsInterface::class);
        $attempts->expects(self::once())->method('abort');
        $policy = self::createMock(LayerPolicyPreparationInterface::class);
        $key = new stdClass();
        $policy->expects(self::once())->method('isCurrentBinding')->with(self::identicalTo($key))->willReturn($current);
        $policy->expects($current ? self::once() : self::never())->method('reset')->willReturn(new stdClass());
        $owner = new ObservedPreparation($attempts, 1);
        $owner->disabledPolicy($policy, $key);
        $transfer = new RunTransfer(null, $owner, 1, 1, null);
        self::assertNull($transfer->take());
        $transfer->close();
        $transfer->close();
        self::assertNull($transfer->take());
        self::assertFalse((new ReflectionClass($transfer))->isCloneable());
        $this->expectException(LogicException::class);
        serialize($transfer);
    }
}
