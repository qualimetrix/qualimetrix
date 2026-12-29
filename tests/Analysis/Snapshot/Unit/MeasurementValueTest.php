<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementDigest;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementValue;
use UnexpectedValueException;

#[CoversClass(MeasurementValue::class)]
#[CoversClass(MeasurementDigest::class)]
final class MeasurementValueTest extends TestCase
{
    #[Test]
    public function itPreservesScalarIdentityAcrossTheSearchIndex(): void
    {
        $seen = [];
        foreach ([\PHP_INT_MIN, \PHP_INT_MAX, 0, 0.0, -0.0, \PHP_FLOAT_MAX, 5e-324, \INF, -\INF, \NAN] as $value) {
            $row = [1, 2, $value, 0];
            $expected = new MeasurementDigest();
            $expected->number($row);
            $stored = MeasurementValue::encode($row);
            if ($stored[2] === 1 && $stored[3] === 0.0) {
                $stored[3] = 0.0;
            }
            $actual = new MeasurementDigest();
            $actual->number(MeasurementValue::decode($stored));
            [$count, $digest] = $actual->finish();
            self::assertSame([1, $digest], $expected->finish());
            self::assertSame(1, $count);
            self::assertArrayNotHasKey($digest, $seen);
            $seen[$digest] = true;
        }
    }

    #[Test]
    #[TestWith([0, 1.0, null])]
    #[TestWith([1, 1.0, ''])]
    #[TestWith([1, 1.0, '12345678'])]
    #[TestWith([2, 0, null])]
    #[TestWith([3, null, ''])]
    #[TestWith([5, null, null])]
    public function itRejectsAnInconsistentSearchNumber(int $type, int|float|null $number, ?string $bits): void
    {
        $this->expectException(UnexpectedValueException::class);
        MeasurementValue::decode([1, 1, $type, $number, $bits, 0]);
    }
}
