<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\RecordedNumber;

#[CoversClass(RecordedNumber::class)]
final class RecordedNumberTest extends TestCase
{
    #[Test]
    public function itComparesTheExactIntegerWithTheStoredFloat(): void
    {
        $ordered = [
            -9223372036854777856.0, \PHP_INT_MIN, \PHP_INT_MIN + 1,
            -9007199254740993, -9007199254740992.0, -1.5, -1, -0.5, 0,
            0.5, 1, 1.5, 9007199254740992.0, 9007199254740993,
            \PHP_INT_MAX, 9223372036854775808.0,
        ];
        foreach ($ordered as $i => $left) {
            foreach ($ordered as $j => $right) {
                self::assertSame($i <=> $j, RecordedNumber::compare($left, $right));
            }
        }
        self::assertSame(0, RecordedNumber::compare(0, -0.0));
        self::assertSame(0, RecordedNumber::compare((float) \PHP_INT_MIN, \PHP_INT_MIN));
    }

    #[Test]
    public function itKeepsIntegerLiteralsExactAndAllowsFiniteExponents(): void
    {
        self::assertNull(RecordedNumber::minimum(null));
        self::assertSame(\PHP_INT_MAX, RecordedNumber::minimum('+0' . \PHP_INT_MAX));
        self::assertSame(\PHP_INT_MIN, RecordedNumber::minimum((string) \PHP_INT_MIN));
        self::assertSame(0, RecordedNumber::minimum('-000'));
        self::assertSame(-0.25, RecordedNumber::minimum('-2.5e-1'));
        self::assertSame(0.0, RecordedNumber::minimum('0.0E-9999'));
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith([' 1'])]
    #[TestWith(["1\n"])]
    #[TestWith(['NaN'])]
    #[TestWith(['INF'])]
    #[TestWith(['1e-9999'])]
    #[TestWith(['1e9999'])]
    #[TestWith(['1,5'])]
    #[TestWith(['0x10'])]
    #[TestWith(['9223372036854775808'])]
    #[TestWith(['-9223372036854775809'])]
    public function itRefusesLossyOrMalformedMinimums(string $literal): void
    {
        $this->expectException(InvalidArgumentException::class);
        RecordedNumber::minimum($literal);
    }
}
