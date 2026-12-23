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
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\WorkRows;

#[CoversClass(WorkRows::class)]
#[CoversClass(LedgerCodec::class)]
final class WorkRowsTest extends TestCase
{
    private const G = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private static function key(int $digit): string
    {
        return str_repeat((string) $digit, 64);
    }

    /** @return list<list<mixed>> */
    private static function before(): array
    {
        $rows = [
            ['qmx-ledger-v2', self::G, 6, 3, 3, 2, 2, 1, ['before', self::key(2), 3, 2, 1]],
            ['P', self::key(1), -1],
            ['P', self::key(2), -2],
        ];
        foreach ([1, 2, 3] as $i) {
            if ($i === 3) {
                $rows[] = ['R', 3, self::key(2), 'automatic', 9, null, 3, 'attempting'];
            }
            $rows[] = [
                $i === 3 ? 'I' : 'C', self::key($i === 3 ? 2 : 1), $i, $i, 'automatic', 8, 3,
                self::key(3), self::key(4), self::key(5), self::key($i + 5), self::key(6), self::key(7), 1, 2, 1, null,
            ];
        }
        $rows[] = ['F', self::key(1), 2];
        $rows[] = ['F', self::key(1), 1];
        $rows[] = ['D', self::key(1)];

        return $rows;
    }

    /** @param array<mixed> $row */
    private static function line(array $row): string
    {
        return json_encode($row, \JSON_THROW_ON_ERROR) . "\n";
    }

    /** @param array<array<mixed>> $rows
     * @return list<string>
     */
    private static function seal(array $rows): array
    {
        $lines = array_map(self::line(...), array_values($rows));
        $lines[] = self::line(['end', hash('sha256', implode('', $lines))]);

        return $lines;
    }

    #[Test]
    public function itPreservesTheExactOrderAcrossConfirmedPhases(): void
    {
        $lines = self::seal(self::before());
        $before = LedgerCodec::decode($lines, self::G);
        $files = PublicationProgress::confirmPublication($before);
        $directories = PublicationProgress::confirmFiles($files);
        $digests = [
            'before' => '5db5bb457141a0ae82ebae9e3888332b5d923e61a82367925c29aeac0866af06',
            'files' => '62416db46870cdd4cdb81ed7b3dfbdf8f3391f9c634f83658fc22fcb74f70c31',
            'directories' => '7c7c5678b29299f20c0f54c8036510f154450efc30fccc9d0ca02732b080d1ab',
        ];
        foreach (['before' => $before, 'files' => $files, 'directories' => $directories] as $phase => $image) {
            $encoded = iterator_to_array(LedgerCodec::encode($image), false);
            self::assertSame(self::line(['end', $digests[$phase]]), end($encoded));
            $decoded = LedgerCodec::decode($encoded, self::G);
            self::assertEquals($image, $decoded);
            self::assertSame($phase, $decoded->work?->phase);
            self::assertSame($phase === 'directories' ? [] : [[self::key(1), 2], [self::key(1), 1]], $decoded->work->files);
            self::assertSame([self::key(1)], $decoded->work->directories);
        }
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function impossibleHeaders(): iterable
    {
        $base = self::before()[0];
        foreach ([
            'missing decision' => null,
            'unknown phase' => ['after', self::key(2), 3, 2, 1],
            'bad project' => ['before', 'key', 3, 2, 1],
            'bad order' => ['before', self::key(2), 2, 2, 1],
            'extra field' => ['before', self::key(2), 3, 2, 1, 0],
            'negative' => ['before', self::key(2), 3, -1, 0],
            'string count' => ['before', self::key(2), 3, '2', 1],
            'too many files' => ['before', self::key(2), 3, 3, 0],
            'too many directories' => ['before', self::key(2), 3, 0, 2],
        ] as $case => $work) {
            yield $case => [[...\array_slice($base, 0, 8), $work]];
        }
        yield 'no headroom' => [['qmx-ledger-v2', self::G, \PHP_INT_MAX - 2, 3, 3, 2, 2, 1, $base[8]]];
        foreach (['files' => 1, 'directories' => 2] as $phase => $completed) {
            $work = [$phase, self::key(2), 3, 0, 1];
            yield $phase . ' too early' => [['qmx-ledger-v2', self::G, 6 + $completed - 1, 3, 3, 2, 1, 0, $work]];
            yield $phase . ' no released registration' => [['qmx-ledger-v2', self::G, 80, 40, 3, 2, 1, 32, $work]];
        }
    }

    /** @param array<mixed> $header */
    #[Test]
    #[DataProvider('impossibleHeaders')]
    public function itRejectsAnImpossibleHeaderBeforeReadingTheFirstProject(array $header): void
    {
        $source = static function () use ($header): Generator {
            yield self::line($header);
            self::fail('Read beyond the invalid work header.');
        };
        $this->expectException(InvalidLedger::class);
        LedgerCodec::decode($source(), self::G);
    }

    #[Test]
    public function itChecksEachPublicationBoundaryBeforeRequestingAnotherLine(): void
    {
        $rows = self::before();
        $wrong = \array_slice($rows, 0, 5);
        $wrong[4][2] = 3;
        self::rejectPrefix($wrong);
        $wrong = \array_slice($rows, 0, 3);
        $wrong[2][1] = self::key(3);
        self::rejectPrefix($wrong);
        $wrong[2] = ['P', self::key(2), null];
        self::rejectPrefix($wrong);
        foreach (['before', 'files', 'directories'] as $phase) {
            $header = ['qmx-ledger-v2', self::G, 12, 6, 3, 2, 2, 1, [$phase, self::key(2), 3, 0, 1]];
            self::rejectPrefix([$header, ['P', self::key(2), null]]);
            self::rejectPrefix([$header, ['P', self::key(3), -3]]);
            self::rejectPrefix([$header, ['P', self::key(0), -3], ['P', self::key(1), -1]]);
        }
        $pending = $rows;
        $pending[0] = ['qmx-ledger-v2', self::G, 9, 5, 3, 3, 2, 2, $rows[0][8]];
        array_splice($pending, 7, 0, [['R', 4, self::key(0), 'automatic', 9, null, null, 'reserved']]);
        array_splice($pending, 1, 0, [['P', self::key(0), null]]);
        self::assertCount(3, LedgerCodec::decode(self::seal($pending), self::G)->projects);
        foreach (['files', 'directories'] as $phase) {
            $prefix = \array_slice($rows, 0, 5);
            $prefix[0] = ['qmx-ledger-v2', self::G, 12, 6, 3, 2, 2, 1, [$phase, self::key(2), 3, 0, 1]];
            $prefix[3][1] = self::key(2);
            self::rejectPrefix($prefix);
            $prefix[4][2] = 3;
            self::rejectPrefix($prefix);
            $prefix[4][1] = self::key(2);
            $complete = [...$prefix, ['R', 4, self::key(2), 'automatic', 9, null, 4, 'bound'], $rows[9]];
            self::assertSame($phase, LedgerCodec::decode(self::seal($complete), self::G)->work?->phase);
            $failure = new JsonException('next row');
            $source = static function () use ($prefix, $failure): Generator {
                foreach ($prefix as $row) {
                    yield self::line($row);
                }
                throw $failure;
            };
            try {
                LedgerCodec::decode($source(), self::G);
                self::fail('Ignored a read error after the valid section.');
            } catch (JsonException $error) {
                self::assertSame($failure, $error);
            }
        }
        $rows[7][1] = self::key(2);
        self::rejectPrefix(\array_slice($rows, 0, 8));
    }

    /** @param array<array<mixed>> $prefix */
    private static function rejectPrefix(array $prefix): void
    {
        $source = static function () use ($prefix): Generator {
            foreach ($prefix as $row) {
                yield self::line($row);
            }
            self::fail('Advanced after a contradictory publication row.');
        };
        try {
            LedgerCodec::decode($source(), self::G);
            self::fail('Accepted an invalid prefix.');
        } catch (InvalidLedger $error) {
            self::assertNull($error->getPrevious());
        }
    }

    #[Test]
    public function itRefusesRehashedContradictionsAndOldIntentsWithoutADecision(): void
    {
        foreach ([
            'wrong publisher' => [0, ['qmx-ledger-v2', self::G, 6, 3, 3, 2, 2, 1, ['before', self::key(1), 3, 2, 1]]],
            'legacy intent' => [0, \array_slice(self::before()[0], 0, 8)],
            'duplicate' => [8, ['F', self::key(1), 2]],
            'wrong project' => [7, ['F', self::key(2), 2]],
            'candidate' => [7, ['F', self::key(2), 3]],
            'wrong order type' => [7, ['F', self::key(1), '2']],
            'wrong tag' => [7, ['D', self::key(1)]],
            'publisher directory' => [9, ['D', self::key(2)]],
            'missing directory' => [9, ['D', self::key(3)]],
        ] as $case => [$position, $row]) {
            $rows = self::before();
            $rows[$position] = $row;
            try {
                LedgerCodec::decode(self::seal($rows), self::G);
                self::fail("Accepted {$case}");
            } catch (InvalidLedger $failure) {
                self::assertNull($failure->getPrevious());
            }
        }
    }
}
