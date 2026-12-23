<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Contract\Observation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceBinding;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceProof;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRecord;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use UnexpectedValueException;

#[CoversClass(SourceRecord::class)]
final class SourceRecordTest extends TestCase
{
    private const string ATTEMPT = "\0\xff12345678901234";
    private const string INPUT = "/alias/\xfe.php";
    private const string PUBLISHED = "src/\xfe.php";
    private const array SAMPLE = ['/target/other.php', 17, \PHP_INT_MAX, 5, -12, 42];

    #[Test]
    public function itPreservesRawBytesAndSharesTheBindingWithTheParserProof(): void
    {
        $binding = new SourceBinding(...self::SAMPLE);
        $slot = new SourceSlot(
            self::ATTEMPT,
            7,
            AbsolutePath::fromString(self::INPUT),
            RelativePath::fromString(self::PUBLISHED),
            $binding,
        );
        $digest = hash('sha256', 'bytes');
        $proof = new SourceProof($digest, 5, true, $binding);
        $outcome = SourceOutcome::forResult($slot, FileProcessingFailureKind::Parse, $proof);
        self::assertNotNull($outcome);
        $record = SourceRecord::encode($outcome);
        self::assertSame([self::ATTEMPT, 7, self::INPUT, self::PUBLISHED, self::SAMPLE, 'parse', [$digest, 5, true]], $record);
        $decoded = SourceRecord::decode($record);
        self::assertEquals($outcome, $decoded);
        self::assertSame($decoded->slot->binding, $decoded->proof?->binding);
    }

    #[Test]
    public function itKeepsAttemptLocalOrdinalsAndMissingEvidence(): void
    {
        $removed = [self::ATTEMPT, 0, '/old.php', 'old.php', self::SAMPLE, null, [hash('sha256', 'bytes'), 5, false]];
        $survivor = [str_repeat("\0", 16), 0, '/new.php', 'new.php', null, null, null];
        foreach ([
            $removed,
            $survivor,
            array_replace($survivor, [5 => 'unreadable-file']),
            array_replace($survivor, [4 => self::SAMPLE, 5 => 'processing']),
            array_replace($survivor, [5 => 'parse']),
        ] as $record) {
            self::assertSame($record, SourceRecord::encode(SourceRecord::decode($record)));
        }
    }

    /** @param array<array-key, mixed> $record */
    #[Test]
    #[DataProvider('invalidRecords')]
    public function itRefusesMalformedRecordsWithoutDisclosingInput(array $record): void
    {
        try {
            SourceRecord::decode($record);
            self::fail('Expected an invalid record to be refused.');
        } catch (UnexpectedValueException $error) {
            self::assertSame('Invalid source record.', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }

    /** @return iterable<string, array{array<array-key, mixed>}> */
    public static function invalidRecords(): iterable
    {
        $digest = hash('sha256', 'bytes');
        $valid = [self::ATTEMPT, 0, self::INPUT, self::PUBLISHED, self::SAMPLE, null, [$digest, 5, false]];
        yield 'short' => [\array_slice($valid, 0, 6)];
        yield 'extra' => [[...$valid, null]];
        yield 'wrong keys' => [array_reverse($valid, true)];
        foreach ([
            'short correlation' => [0 => 'private'],
            'wrong correlation type' => [0 => []],
            'negative ordinal' => [1 => -1],
            'numeric string' => [1 => '0'],
            'relative input' => [2 => 'private.php'],
            'normalized input' => [2 => "/private/../alias/\xfe.php"],
            'nul input' => [2 => "/private\0/\xfe.php"],
            'absolute publication' => [3 => self::INPUT],
            'normalized publication' => [3 => './' . self::PUBLISHED],
            'foreign basename' => [3 => 'src/private.php'],
            'nul publication' => [3 => "src\0/\xfe.php"],
            'unbound proof' => [4 => null],
            'short binding' => [4 => []],
            'named binding' => [4 => array_reverse(self::SAMPLE, true)],
            'relative target' => [4 => ['private', 1, 2, 5, 3, 4]],
            'normalized target' => [4 => ['/private//a', 1, 2, 5, 3, 4]],
            'zero inode' => [4 => ['/a', 1, 0, 5, 3, 4]],
            'negative size without proof' => [4 => ['/a', 1, 2, -1, 3, 4], 6 => null],
            'float timestamp' => [4 => ['/a', 1, 2, 5, 3.0, 4]],
            'unknown failure' => [5 => 'private'],
            'wrong failure type' => [5 => false],
            'unexpected proof' => [5 => 'processing'],
            'short proof' => [6 => [$digest, 5]],
            'unordered proof' => [6 => [1 => 5, 0 => $digest, 2 => false]],
            'invalid digest' => [6 => [strtoupper($digest), 5, false]],
            'length mismatch' => [6 => [$digest, 4, false]],
            'generated integer' => [6 => [$digest, 5, 0]],
        ] as $name => $changes) {
            yield $name => [array_replace($valid, $changes)];
        }
    }
}
