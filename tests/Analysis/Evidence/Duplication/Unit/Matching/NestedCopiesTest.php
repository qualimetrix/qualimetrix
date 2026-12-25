<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Duplication\Unit\Matching;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Duplication\Index\PackedPosition;
use Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateLocation;
use Qualimetrix\Analysis\Evidence\Duplication\Matching\NestedCopies;
use Qualimetrix\Core\Path\RelativePath;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * A match is written as its token length and the token offsets of its copies
 * by file. A copy reads as `file:start-end` in tokens, its end exclusive.
 */
#[CoversClass(NestedCopies::class)]
#[CoversClass(DuplicateLocation::class)]
final class NestedCopiesTest extends TestCase
{
    /**
     * @param list<array{int, array<int, list<int>>}> $matches
     * @param array<string, list<string>> $published each copy left to report => the partial places it names
     */
    #[Test]
    #[DataProvider('provideMatches')]
    public function itCoversNestedCopiesAndNamesTheirOtherPlacesOnTheLongestCover(array $matches, array $published): void
    {
        self::assertSame($published, self::published($matches));
    }

    /** @return iterable<string, array{list<array{int, array<int, list<int>>}>, array<string, list<string>>}> */
    public static function provideMatches(): iterable
    {
        yield 'a core shared by one more file than its extension' => [
            [[20, [0 => [0], 1 => [0]]], [10, [0 => [0], 1 => [0], 2 => [5]]]],
            ['0:0-20' => ['2:5-15'], '1:0-20' => ['2:5-15'], '2:5-15' => []],
        ];
        yield 'every copy of a core covered by different longer matches' => [
            [[20, [0 => [0], 1 => [0]]], [18, [2 => [0], 3 => [0]]], [10, [0 => [5], 1 => [5], 2 => [5], 3 => [5]]]],
            [
                '0:0-20' => ['2:5-15', '3:5-15'],
                '1:0-20' => ['2:5-15', '3:5-15'],
                '2:0-18' => ['0:5-15', '1:5-15'],
                '3:0-18' => ['0:5-15', '1:5-15'],
            ],
        ];
        yield 'three nested levels name each place once, at its widest' => [
            [
                [30, [0 => [0], 1 => [0]]],
                [20, [0 => [0], 1 => [0], 2 => [0]]],
                [10, [0 => [0], 1 => [0], 2 => [0], 3 => [0]]],
            ],
            [
                '0:0-30' => ['2:0-20', '3:0-10'],
                '1:0-30' => ['2:0-20', '3:0-10'],
                '2:0-20' => ['3:0-10'],
                '3:0-10' => [],
            ],
        ];
        yield 'a core repeated inside its cover is held by the cover' => [
            [[30, [0 => [0], 1 => [0]]], [10, [0 => [0, 15], 1 => [0, 15], 2 => [0, 40]]]],
            ['0:0-30' => ['2:0-10', '2:40-50'], '1:0-30' => ['2:0-10', '2:40-50'], '2:0-10' => [], '2:40-50' => []],
        ];
        yield 'a periodic run keeps the copies no longer copy holds' => [
            [[12, [0 => [0, 12]]], [10, [0 => [0, 10]]], [8, [0 => [0, 8, 16]]]],
            ['0:0-12' => ['0:10-20', '0:8-16'], '0:12-24' => ['0:8-16'], '0:10-20' => [], '0:8-16' => []],
        ];
        yield 'staggered copies cover each other nowhere' => [
            [[20, [0 => [0], 1 => [0]]], [15, [0 => [10], 2 => [0]]]],
            ['0:0-20' => [], '1:0-20' => [], '0:10-25' => [], '2:0-15' => []],
        ];
        yield 'a copy covered only by two copies together stays' => [
            [[20, [0 => [0], 1 => [0]]], [19, [0 => [18], 2 => [0]]], [6, [0 => [16], 3 => [0]]]],
            ['0:0-20' => [], '1:0-20' => [], '0:18-37' => [], '2:0-19' => [], '0:16-22' => [], '3:0-6' => []],
        ];
        yield 'the longest of several covers takes the note' => [
            [[25, [0 => [5], 1 => [0]]], [20, [0 => [0], 2 => [0]]], [10, [0 => [8], 3 => [0]]]],
            ['0:5-30' => ['3:0-10'], '1:0-25' => [], '0:0-20' => [], '2:0-20' => [], '3:0-10' => []],
        ];
        yield 'the first of equally long covers takes the note' => [
            [[20, [0 => [5], 1 => [0]]], [20, [0 => [0], 2 => [0]]], [10, [0 => [8], 3 => [0]]]],
            ['0:5-25' => [], '1:0-20' => [], '0:0-20' => ['3:0-10'], '2:0-20' => [], '3:0-10' => []],
        ];
        yield 'an interval of another file covers nothing' => [
            [[20, [0 => [0], 1 => [0]]], [10, [2 => [5], 3 => [5]]]],
            ['0:0-20' => [], '1:0-20' => [], '2:5-15' => [], '3:5-15' => []],
        ];
    }

    /** The file index follows discovery, the reported order must not. */
    #[Test]
    public function itOrdersPlacesByLengthThenPath(): void
    {
        $matches = [
            [30, [0 => [0], 1 => [0]]],
            [20, [0 => [0], 4 => [0]]],
            [10, [0 => [0], 2 => [0], 3 => [0]]],
        ];

        self::assertSame(
            ['4:0-20', '3:0-10', '2:0-10'],
            self::published($matches, [2 => 'z', 3 => 'a'])['0:0-30'],
        );
    }

    /** Equally long blocks are numbered in discovery order, the reported order must not follow it. */
    #[Test]
    public function itOrdersEquallyLongBlocksByTheirFirstCopy(): void
    {
        $matches = [
            [30, [0 => [0], 1 => [0]]],
            [10, [0 => [0], 2 => [0]]],
            [10, [0 => [15], 3 => [0]]],
        ];

        self::assertSame(
            ['3:0-10', '2:0-10'],
            self::published($matches, [2 => 'z', 3 => 'a'])['0:0-30'],
        );
    }

    /**
     * The places are read in order and only as far as the limit; this takes
     * the widest of all places outside the block and cuts them afterwards.
     */
    #[Test]
    public function itAgreesWithThePlacesDerivedFromTheirDefinition(): void
    {
        $random = new Randomizer(new Mt19937(166));
        $noted = 0;
        for ($round = 0; $round < 300; $round++) {
            $matches = self::randomMatches($random);
            $expected = self::placesByDefinition($matches);
            self::assertSame($expected, self::published($matches), json_encode($matches, \JSON_THROW_ON_ERROR));
            $noted += \count(array_filter($expected));
        }
        self::assertGreaterThan(300, $noted);
    }

    /** @return list<array{int, array<int, list<int>>}> */
    private static function randomMatches(Randomizer $random): array
    {
        $matches = [];
        $taken = [];
        foreach ([14, 11, 11, 9, 7, 7, 5, 4, 3, 3, 2] as $length) {
            $files = [];
            for ($file = 0; $file < 5; $file++) {
                $offsets = [];
                for ($offset = $random->getInt(0, 6); $offset < 26; $offset += $length + $random->getInt(0, 9)) {
                    // Blocks of one length never share an interval
                    if (!isset($taken[$length][$file][$offset])) {
                        $offsets[] = $offset;
                    }
                }
                if ($offsets !== [] && $random->getInt(0, 2) > 0) {
                    $files[$file] = $offsets;
                    $taken[$length][$file] = ($taken[$length][$file] ?? []) + array_fill_keys($offsets, true);
                }
            }
            if ($files !== []) {
                $matches[] = [$length, $files];
            }
        }

        return $matches;
    }

    /**
     * @param list<array{int, array<int, list<int>>}> $matches longest first
     *
     * @return array<string, list<string>>
     */
    private static function placesByDefinition(array $matches): array
    {
        $copies = [];
        $firsts = [];
        foreach ($matches as $match => [$length, $files]) {
            foreach ($files as $file => $offsets) {
                foreach ($offsets as $offset) {
                    $firsts[$match] ??= [$file, $offset];
                    $copies[] = [$file, $offset, $offset + $length, $match];
                }
            }
        }
        $holds = static fn(array $outer, array $inner): bool => $outer !== $inner && $outer[0] === $inner[0] && $outer[1] <= $inner[1] && $inner[2] <= $outer[2];
        $nested = [];
        $uncovered = [];
        foreach ($copies as $copy) {
            $covers = array_values(array_filter($copies, static fn(array $other): bool => $holds($other, $copy)));
            usort($covers, static fn(array $a, array $b): int => [$b[2] - $b[1], $a[1]] <=> [$a[2] - $a[1], $b[1]]);
            if ($covers === []) {
                $uncovered[] = $copy;
            } else {
                $nested[implode(':', $covers[0])][] = $copy[3];
            }
        }

        $published = [];
        foreach ($uncovered as $copy) {
            $own = \count(array_filter($copies, static fn(array $other): bool => $other[3] === $copy[3]));
            $room = max(0, 11 - $own);
            $candidates = array_filter($copies, static fn(array $place): bool => \in_array($place[3], $nested[implode(':', $copy)] ?? [], true)
                && !array_any($copies, static fn(array $own): bool => $own[3] === $copy[3] && $holds($own, $place)));
            $places = array_values(array_filter($candidates, static fn(array $place): bool => !array_any($candidates, static fn(array $wider): bool => $holds($wider, $place))));
            $rank = static fn(array $place): array => [$place[1] - $place[2], $firsts[$place[3]], $place[0], $place[1]];
            usort($places, static fn(array $a, array $b): int => $rank($a) <=> $rank($b));
            $names = array_map(static fn(array $place): string => \sprintf('%d:%d-%d', $place[0], $place[1], $place[2]), $places);
            $published[\sprintf('%d:%d-%d', $copy[0], $copy[1], $copy[2])] = \count($names) > $room
                ? [...\array_slice($names, 0, $room), 'more']
                : $names;
        }

        return $published;
    }

    /**
     * @param list<array{int, array<int, list<int>>}> $matches
     * @param array<int, string> $directories directory of a file, `src` unless given
     *
     * @return array<string, list<string>>
     */
    private static function published(array $matches, array $directories = []): array
    {
        $packed = [];
        $locations = [];
        foreach ($matches as $match => [$length, $files]) {
            $copies = [];
            foreach ($files as $file => $offsets) {
                foreach ($offsets as $offset) {
                    $copies[] = PackedPosition::pack($file, $offset);
                    $locations[$match][] = new DuplicateLocation(
                        RelativePath::fromString(($directories[$file] ?? 'src') . "/{$file}.php"),
                        $offset,
                        $offset + $length,
                        $length,
                        null,
                    );
                }
            }
            $packed[] = [$length, $copies];
        }
        $locations = array_values($locations);

        $nested = new NestedCopies($packed);
        $published = [];
        foreach ($locations as $match => $copies) {
            $notes = $nested->partialCopies($match, $locations);
            foreach ($copies as $copy => $location) {
                $places = array_map(self::describe(...), $notes[$copy]['first']);
                if ($notes[$copy]['more']) {
                    $places[] = 'more';
                }
                if ($nested->isCovered($match, $copy)) {
                    self::assertSame([], $places, 'a covered copy carries no note');
                    continue;
                }
                $published[self::describe($location)] = $places;
            }
        }

        return $published;
    }

    private static function describe(DuplicateLocation $location): string
    {
        return \sprintf('%s:%d-%d', basename($location->pathString(), '.php'), $location->startLine, $location->endLine);
    }
}
