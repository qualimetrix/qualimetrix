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
            foreach ($copies as $copy => $location) {
                $places = array_map(self::describe(...), $nested->partialCopies($match, $copy, $locations));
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
