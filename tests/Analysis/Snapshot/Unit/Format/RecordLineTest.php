<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Format;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Format\RecordLine;
use UnexpectedValueException;

#[CoversClass(RecordLine::class)]
final class RecordLineTest extends TestCase
{
    #[Test]
    public function itPreservesBytesAndTupleTypesAcrossOnePhysicalLine(): void
    {
        $row = ['site', 0, '0', null, false, true, ['', 'α/β', "\n", "\xff", "\0", "\0AA=="], \PHP_INT_MAX];
        $line = RecordLine::encode($row);
        self::assertSame(1, substr_count($line, "\n"));
        self::assertSame($row, RecordLine::decode($line));
    }

    #[Test]
    public function itIncludesTheTerminatorInTheLimit(): void
    {
        $row = [str_repeat('a', RecordLine::MAX_BYTES - 5)];
        self::assertSame($row, RecordLine::decode(RecordLine::encode($row)));
        $this->expectException(UnexpectedValueException::class);
        RecordLine::encode([$row[0] . 'b']);
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        yield 'partial' => ['[]'];
        yield 'invalid syntax' => ["[1,]\n"];
        yield 'multiple rows' => ["[]\n[]\n"];
        yield 'pretty printed' => ["[\n]\n"];
        yield 'map' => ["[{\"0\":true}]\n"];
        yield 'numeric overflow' => ["[9223372036854775808]\n"];
        yield 'binary escape' => ["[\"\\u0000?\"]\n"];
        yield 'alternate spelling' => ["[\"\\u0000YQ==\"]\n"];
        yield 'depth' => [str_repeat('[', 17) . str_repeat(']', 17) . "\n"];
        yield 'oversize' => [str_repeat(' ', RecordLine::MAX_BYTES) . "[]\n"];
    }

    #[Test]
    #[DataProvider('malformed')]
    public function itRejectsMalformedRecords(string $line): void
    {
        $this->expectException(UnexpectedValueException::class);
        RecordLine::decode($line);
    }
}
