<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Unit\Snapshot;

use Generator;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;

#[CoversClass(LedgerCodec::class)]
final class LedgerCodecTest extends TestCase
{
    private const GENERATION = '0123456789abcdef0123456789abcdef';
    private const EMPTY_IMAGE = <<<'WIRE'
        ["qmx-ledger-v2","0123456789abcdef0123456789abcdef",0,0,0,0,0,0]
        ["end","cf335c0747df1fa2a210ea2fe9fd35e77d0538c671e4c7e04d28988e2a90cd93"]
        WIRE;

    // The two project keys compare equal when converted to floating point.
    private const POPULATED = <<<'WIRE'
        ["qmx-ledger-v2","0123456789abcdef0123456789abcdef",13,7,5,2,2,3,["before","1111111111111111111111111111111111111111111111111111111111111112",5,0,0]]
        ["P","1111111111111111111111111111111111111111111111111111111111111111",1]
        ["P","1111111111111111111111111111111111111111111111111111111111111112",2]
        ["C","1111111111111111111111111111111111111111111111111111111111111112",1,-9223372036854775808,"pin",42,0,"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc","3333333333333333333333333333333333333333333333333333333333333333","eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee","ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff",10,11,2,"123"]
        ["C","1111111111111111111111111111111111111111111111111111111111111111",3,4,"automatic",42,0,"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc","4444444444444444444444444444444444444444444444444444444444444444","eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee","ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff",10,11,2,null]
        ["R",2,"1111111111111111111111111111111111111111111111111111111111111111","explicit",50,null,null,"reserved"]
        ["R",5,"1111111111111111111111111111111111111111111111111111111111111112","pin",55," \/\"\\~",-5,"attempting"]
        ["I","1111111111111111111111111111111111111111111111111111111111111112",5,-5,"pin",42,0,"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc","5555555555555555555555555555555555555555555555555555555555555555","eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee","ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff",10,11,2," \/\"\\~"]
        ["R",7,"1111111111111111111111111111111111111111111111111111111111111111","explicit",90,null,6,"bound"]
        ["end","8289a2d7685daada4c2aec16d45574ad22d5191f65a7e6f267dc1492543d90ce"]
        WIRE;

    #[Test]
    public function itReproducesBothGoldenImagesOnEveryEncoding(): void
    {
        foreach ([self::EMPTY_IMAGE, self::POPULATED] as $image) {
            $lines = self::lines($image);
            $inventory = LedgerCodec::decode($lines, self::GENERATION);
            self::assertSame($lines, iterator_to_array(LedgerCodec::encode($inventory), false));
            self::assertSame($lines, iterator_to_array(LedgerCodec::encode($inventory), false));
            $copy = LedgerCodec::decode(LedgerCodec::encode($inventory), self::GENERATION);
            self::assertSame($lines, iterator_to_array(LedgerCodec::encode($copy), false));
        }
    }

    #[Test]
    public function itAssignsTheGoldenDigestsToTheirIndependentRoles(): void
    {
        $inventory = LedgerCodec::decode(self::lines(self::POPULATED), self::GENERATION);
        $intent = $inventory->reservations[1]->intent;
        self::assertNotNull($intent);
        foreach ([$inventory->records[0], $inventory->records[1], $intent] as $i => $record) {
            self::assertSame(str_repeat('a', 64), $record->observation->scope);
            self::assertSame(str_repeat('b', 64), $record->observation->compatibility);
            self::assertSame(str_repeat('c', 64), $record->payload->digest);
            self::assertSame(str_repeat((string) ($i + 3), 64), $record->payload->snapshot);
            self::assertSame(str_repeat('e', 64), $record->observation->roster);
            self::assertSame(str_repeat('f', 64), $record->observation->configuration);
        }
    }

    #[Test]
    public function itRejectsAnotherAttemptBeforeRequestingItsCandidate(): void
    {
        $prefix = \array_slice(self::lines(self::POPULATED), 0, 9);
        $prefix[8] = str_replace([str_repeat('1', 64), '"bound"'], [str_repeat('1', 63) . '2', '"attempting"'], $prefix[8]);
        $source = static function () use ($prefix): Generator {
            yield from $prefix;
            self::fail('Requested a second candidate.');
        };
        $this->expectException(InvalidLedger::class);
        LedgerCodec::decode($source(), self::GENERATION);
    }

    #[Test]
    public function itRejectsConflictingRegistrationsWithRecomputedTrailers(): void
    {
        $lines = self::lines(self::POPULATED);
        $lines[1] = str_replace(',1]', ',null]', $lines[1]);
        $lines[8] = str_replace('6,"bound"', 'null,"reserved"', $lines[8]);
        $lines[0] = str_replace('13,7,5,2,2,3', '13,7,5,2,1,3', $lines[0]);
        array_splice($lines, 4, 1);
        self::reject(self::reseal($lines), 'two registrations for pending mkdir');

        $lines = self::lines(self::POPULATED);
        $key = str_repeat('1', 64);
        $lines[8] = '["R",7,"' . $key . '","automatic",90,null,6,"attempting"]' . "\n";
        $candidate = str_replace(['["C",', ',3,4,', str_repeat('4', 64)], ['["I",', ',5,6,', str_repeat('6', 64)], $lines[4]);
        array_splice($lines, 9, 0, [$candidate]);
        self::reject(self::reseal($lines), 'two attempting registrations');

        $lines[0] = str_replace('13,7,5,2,2,3', '13,7,5,2,2,2', $lines[0]);
        $lines[0] = str_replace(str_repeat('1', 63) . '2', $key, $lines[0]);
        array_splice($lines, 6, 2);
        $valid = self::reseal($lines);
        self::assertCount(2, LedgerCodec::decode($valid, self::GENERATION)->reservations);
        $lines[6] = str_replace('automatic', 'explicit', $lines[6]);
        self::reject(self::reseal($lines), 'category mismatch with null pins');
    }

    #[Test]
    public function itPreservesFullWidthEpochAndSchema(): void
    {
        $lines = self::lines(self::POPULATED);
        $lines[3] = str_replace([',42,0,', ',11,2,'], [',42,9223372036854775807,', ',11,9223372036854775807,'], $lines[3]);
        $lines = self::reseal($lines);
        $inventory = LedgerCodec::decode($lines, self::GENERATION);
        self::assertSame($lines, iterator_to_array(LedgerCodec::encode($inventory), false));
    }

    #[Test]
    public function itRejectsEveryTruncatedPrefix(): void
    {
        $lines = self::lines(self::POPULATED);
        for ($length = 0; $length < \count($lines); ++$length) {
            self::reject(\array_slice($lines, 0, $length), "EOF after {$length} lines");
        }
    }

    #[Test]
    public function itRefusesOtherVersionsAndCorruption(): void
    {
        $body = "qmx-ledger-v1\n" . self::GENERATION . "\n0";
        self::reject(self::lines($body . "\n" . hash('sha256', $body . "\n")), 'provisional image');
        $lines = self::lines(self::POPULATED);
        $lines[4] = str_replace(',42,', ',43,', $lines[4]);
        self::reject($lines, 'stale checksum');
        [$header, $end] = self::lines(self::EMPTY_IMAGE);
        self::reject([$header, str_replace('END', 'end', strtoupper($end))], 'uppercase digest');
        self::reject(["[private-marker\n"], 'malformed JSON');
        self::reject([$header, str_replace('end', '\u0065nd', $end)], 'escaped trailer');
        self::reject([$header, rtrim($end)], 'missing final LF');
        self::reject([$header, $end . "\n"], 'extra final LF');
        self::reject([$header . $end], 'combined lines');
        self::reject([substr($header, 0, 5), substr($header, 5), $end], 'split line');
        self::reject([$header, $end, ''], 'empty element after trailer');
        self::reject([$header, $end, $end], 'duplicate trailer');
    }

    #[Test]
    public function itRejectsNonCanonicalRowsWithMatchingChecksums(): void
    {
        [$header, $end] = self::lines(self::EMPTY_IMAGE);
        $object = '{"0":"qmx-ledger-v2","1":"' . self::GENERATION . '","2":0,"3":0,"4":0,"5":0,"6":0,"7":0}';
        foreach ([
            'object' => $object . "\n",
            'duplicate key' => '{"0":"other",' . substr($object, 1) . "\n",
            'scalar' => "null\n",
            'empty list' => "[]\n",
            'deep nesting' => "[[[[[0]]]]]\n",
            'invalid UTF-8' => str_replace('qmx', "\xff", $header),
            'escaped ASCII' => str_replace('qmx', '\u0071mx', $header),
            'unknown version' => str_replace('v2', 'v3', $header),
            'BOM' => "\xef\xbb\xbf" . $header,
            'leading whitespace' => ' ' . $header,
            'trailing whitespace' => rtrim($header) . " \n",
            'internal whitespace' => str_replace(',', ', ', $header),
            'CRLF' => rtrim($header) . "\r\n",
            'missing LF' => rtrim($header),
            'second LF' => $header . "\n",
            'NUL' => rtrim($header) . "\0\n",
        ] as $case => $line) {
            self::reject(self::reseal([$line, $end]), $case);
        }
        foreach (['00', '-0', '0.0', '0e0', '+0', '9223372036854775808', '1e999'] as $number) {
            $line = str_replace(',0,0,0,0,0,0]', ",{$number},0,0,0,0,0]", $header);
            self::reject(self::reseal([$line, $end]), $number);
        }
        $lines = self::lines(self::POPULATED);
        $lines[6] = str_replace('\/', '/', $lines[6]);
        self::reject(self::reseal($lines), 'literal slash in pin');
        $lines = self::lines(self::POPULATED);
        $lines[3] = str_replace('-9223372036854775808', '-9223372036854775809', $lines[3]);
        self::reject(self::reseal($lines), 'inode underflow');
    }

    #[Test]
    public function itRequiresExactTagsArityAndScalarTypesAtEveryPosition(): void
    {
        $lines = self::lines(self::POPULATED);
        foreach ($lines as $index => $line) {
            /** @var non-empty-list<string|int|null> $fields */
            $fields = json_decode($line, false, 4, \JSON_THROW_ON_ERROR);
            $unknown = $fields;
            $unknown[0] = 'extension';
            $cases = ['tag' => $unknown, 'short' => \array_slice($fields, 0, -1), 'long' => [...$fields, null]];
            foreach ($fields as $position => $value) {
                $wrong = [true, false, [], (object) [], 1.5, \is_int($value) ? (string) $value : 123];
                if ($value !== null) {
                    $wrong[] = null;
                }
                foreach ($wrong as $replacement) {
                    $changed = $fields;
                    $changed[$position] = $replacement;
                    $cases["field {$position} as " . json_encode($replacement, \JSON_THROW_ON_ERROR)] = $changed;
                }
            }
            foreach ($cases as $case => $row) {
                $changed = $lines;
                $changed[$index] = json_encode($row, \JSON_THROW_ON_ERROR) . "\n";
                self::reject($index === array_key_last($lines) ? $changed : self::reseal($changed), "line {$index}: {$case}");
            }
        }
    }

    #[Test]
    public function itRequiresStrictRowOrderAndAdjacentIntentBeforeSorting(): void
    {
        $lines = self::lines(self::POPULATED);
        foreach ([
            'projects' => [1, 2],
            'committed' => [3, 4],
            'reservations' => [5, 8],
            'projects after records' => [2, 3],
            'reservations before records' => [4, 5],
            'intent before reservation' => [6, 7],
            'delayed intent' => [7, 8],
        ] as $case => [$a, $b]) {
            $changed = $lines;
            [$changed[$a], $changed[$b]] = [$changed[$b], $changed[$a]];
            self::reject(self::reseal($changed), $case);
        }
        foreach ([2 => [1, str_repeat('1', 64)], 4 => [2, 1], 8 => [1, 5]] as $index => [$position, $value]) {
            $changed = $lines;
            /** @var list<string|int|null> $row */
            $row = json_decode($lines[$index], false, 4, \JSON_THROW_ON_ERROR);
            $row[$position] = $value;
            $changed[$index] = json_encode($row, \JSON_THROW_ON_ERROR) . "\n";
            self::reject(self::reseal($changed), "equal sort key at line {$index}");
        }
        foreach ([1, 3, 5, 7] as $index) {
            $changed = $lines;
            array_splice($changed, $index, 1);
            self::reject(self::reseal($changed), "missing line {$index}");
            $changed = $lines;
            array_splice($changed, $index, 0, [$lines[$index]]);
            self::reject(self::reseal($changed), "extra line {$index}");
        }
    }

    /** @param list<string> $prefix */
    #[Test]
    #[DataProvider('invalidPrefixes')]
    public function itStopsAtTheFirstInvalidLine(array $prefix, string $generation = self::GENERATION): void
    {
        $source = static function () use ($prefix): Generator {
            yield from $prefix;
            self::fail('Read past a decisive error.');
        };
        $this->expectException(InvalidLedger::class);
        LedgerCodec::decode($source(), $generation);
    }

    /** @return iterable<string, array{list<string>, 1?: string}> */
    public static function invalidPrefixes(): iterable
    {
        [$header, $end] = self::lines(self::EMPTY_IMAGE);
        yield 'generation mismatch' => [[$header], str_repeat('f', 32)];
        $uppercase = strtoupper(self::GENERATION);
        yield 'matching malformed generation' => [[str_replace(self::GENERATION, $uppercase, $header)], $uppercase];
        yield 'bad JSON' => [["[private-marker\n"]];
        yield 'oversized including LF' => [[str_pad(rtrim($header), 2048) . "\n"]];
        yield 'invalid trailer' => [[$header, $header]];
        yield 'wrong digest' => [[$header, str_replace('cf33', 'af33', $end)]];
        yield 'one element beyond trailer' => [[$header, $end, "\n"]];
        $lines = self::lines(self::POPULATED);
        yield 'invalid project' => [[$lines[0], $lines[3]]];
        yield 'descending projects' => [[$lines[0], $lines[2], $lines[1]]];
        yield 'descending records' => [[...\array_slice($lines, 0, 3), $lines[4], $lines[3]]];
        yield 'descending reservations' => [[...\array_slice($lines, 0, 5), $lines[8], $lines[5]]];
        yield 'broken record' => [[...\array_slice($lines, 0, 3), "false\n"]];
        yield 'broken reservation' => [[...\array_slice($lines, 0, 5), "[]\n"]];
        yield 'order above floor' => [[...\array_slice($lines, 0, 3), str_replace(',1,-', ',6,-', $lines[3])]];
        yield 'missing parent' => [[...\array_slice($lines, 0, 3), str_replace(str_repeat('1', 63), str_repeat('2', 63), $lines[3])]];
        yield 'duplicate inode' => [[$lines[0], $lines[1], str_replace(',2]', ',1]', $lines[2])]];
        yield 'attempt above floor' => [[...\array_slice($lines, 0, 6), str_replace('["R",5,', '["R",8,', $lines[6])]];
        yield 'missing intent' => [[...\array_slice($lines, 0, 7), $lines[8]]];
        foreach (['1025,0,0', '1,10001,0', '1,0,33', '-1,0,0', '1,-1,0', '1,0,-1', '9223372036854775807,0,0'] as $counts) {
            yield $counts => [['["qmx-ledger-v2","' . self::GENERATION . '",40000,20000,10001,' . $counts . "]\n"]];
        }
    }

    #[Test]
    public function itPropagatesSourceFailuresEvenWhenCheckingEof(): void
    {
        $lines = self::lines(self::POPULATED);
        $failure = new JsonException('source');
        for ($length = 0; $length <= \count($lines); ++$length) {
            $source = static function () use ($lines, $length, $failure): Generator {
                yield from \array_slice($lines, 0, $length);
                throw $failure;
            };
            try {
                LedgerCodec::decode($source(), self::GENERATION);
                self::fail("Ignored source failure after {$length} lines.");
            } catch (JsonException $caught) {
                self::assertSame($failure, $caught);
            }
        }
    }

    /** @return list<string> */
    private static function lines(string $image): array
    {
        return array_map(static fn(string $row): string => $row . "\n", explode("\n", $image));
    }

    /**
     * @param array<int, string> $lines
     *
     * @return list<string>
     */
    private static function reseal(array $lines): array
    {
        array_pop($lines);
        $lines[] = '["end","' . hash('sha256', implode('', $lines)) . '"]' . "\n";

        return array_values($lines);
    }

    /** @param array<int, string> $lines */
    private static function reject(array $lines, string $case): void
    {
        try {
            LedgerCodec::decode($lines, self::GENERATION);
            self::fail("Accepted {$case}.");
        } catch (InvalidLedger $failure) {
            self::assertNull($failure->getPrevious(), $case);
            self::assertStringNotContainsString(self::GENERATION, $failure->getMessage(), $case);
            self::assertStringNotContainsString('private-marker', $failure->getMessage(), $case);
        }
    }
}
