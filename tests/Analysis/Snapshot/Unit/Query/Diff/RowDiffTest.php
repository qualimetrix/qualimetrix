<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Query\Diff;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Query\Diff\RowDiff;
use RuntimeException;

#[CoversClass(RowDiff::class)]
final class RowDiffTest extends TestCase
{
    #[Test]
    public function itReservesTheSortCopyBeforeProjectingAnyRow(): void
    {
        $failure = new RuntimeException('Insufficient memory.');
        $diff = new RowDiff(1, static function (int $bytes) use ($failure): void {
            if ($bytes >= 16 * 1024) {
                throw $failure;
            }
        });
        $this->expectExceptionObject($failure);
        $diff->project(range(1, 1024), [], static fn(int $value): never => self::fail('Unexpected projection.'));
    }

    #[Test]
    public function itCancelsOccurrencesBeforeTakingEachPreview(): void
    {
        $a = ['name' => 'A', 'line' => 10];
        $b = ['name' => 'A', 'line' => 2];
        $c = ['name' => 'B', 'line' => 2];
        $before = [$a, $b, $a, $b, $b];
        $after = [$c, $b, $a, $c, $c];
        $result = (new RowDiff(2))->rows($before, $after);
        self::assertSame([$b, $b], $result['removed']);
        self::assertSame([$c, $c], $result['added']);
        self::assertSame(['added' => 1, 'removed' => 1], $result['omitted']);
        self::assertSame($result, (new RowDiff(2))->rows(array_reverse($before), array_reverse($after)));
    }

    #[Test]
    public function itPreservesRawBytesAndDistinctScalarTypes(): void
    {
        $values = ["\xff", '01', '1', '0', false, null, 0];
        $rows = array_map(static fn($value): array => ['value' => $value], $values);
        $changes = (new RowDiff(10))->rows($rows, [['value' => '1'], ['value' => false]]);
        self::assertSame([null, 0, '0', '01', "\xff"], array_column($changes['removed'], 'value'));
        self::assertSame([], $changes['added']);
    }
}
