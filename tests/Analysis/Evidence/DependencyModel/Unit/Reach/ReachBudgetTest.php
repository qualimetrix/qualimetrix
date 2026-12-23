<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\DependencyModel\Unit\Reach;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\Allowance;

#[CoversClass(ReachWork::class)]
#[CoversClass(ReachOutput::class)]
#[CoversClass(ReachLimit::class)]
#[CoversClass(Allowance::class)]
final class ReachBudgetTest extends TestCase
{
    #[Test]
    public function itRefusesBeforeMultiplicationCanOverflow(): void
    {
        $work = new ReachWork(\PHP_INT_MAX);
        $work->charge(\PHP_INT_MAX, 0);
        $this->expectException(ReachLimit::class);
        $work->charge(\PHP_INT_MAX, 2);
    }

    #[Test]
    public function itDoesNotRefundWorkForNegativeInputs(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ReachWork())->charge(-1);
    }

    #[Test]
    public function itChargesEveryRepeatedByteAcrossResults(): void
    {
        $output = new ReachOutput(8208);
        $output->reserveResult(['AA', 'AA']);
        $output->reserveResult([]);
        try {
            $output->reserveText('B');
            self::fail('No bytes remain.');
        } catch (ReachLimit $error) {
            self::assertSame('output_bytes', $error->dimension);
            self::assertSame(8208, $error->limit);
        }
    }
}
