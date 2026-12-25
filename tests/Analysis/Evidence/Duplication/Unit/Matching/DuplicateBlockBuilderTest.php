<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Duplication\Unit\Matching;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Duplication\Index\PackedPosition;
use Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateBlockBuilder;
use Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateSearchRequest;
use Qualimetrix\Analysis\Evidence\Duplication\Normalization\TokenNormalizer;
use Qualimetrix\Analysis\Evidence\Duplication\Token\RetokenizedFiles;

#[CoversClass(DuplicateBlockBuilder::class)]
final class DuplicateBlockBuilderTest extends TestCase
{
    private const int FILES = 2400;

    /**
     * A list of a core's places kept per longer match, or per set of nested
     * matches, grows with the square of the files: 85 MiB for one core kept
     * per match, 168 for two cores kept per set when a third block differs
     * between the sets. The blocks alone take 5 to 7.
     *
     * @param list<array{int, int, positive-int}> $nested length, offset and files per block of each nested match
     */
    #[Test]
    #[DataProvider('provideNestedCores')]
    public function itKeepsNoListOfAWidespreadCorePerLongerMatch(array $nested): void
    {
        $matches = [];
        foreach ([[4, 0, 2], ...$nested] as [$length, $offset, $filesPerBlock]) {
            foreach (array_chunk(range(0, self::FILES - 1), $filesPerBlock) as $files) {
                $matches[] = [$length, array_map(static fn(int $file): int => PackedPosition::pack($file, $offset), $files)];
            }
        }
        $request = new DuplicateSearchRequest(
            hashIndex: [],
            retokenized: new RetokenizedFiles(array_fill(0, self::FILES, (new TokenNormalizer())->normalize('<?php foo bar baz qux')), []),
            filePaths: array_map(static fn(int $file): string => \sprintf('src/F%04d.php', $file), range(0, self::FILES - 1)),
            minTokens: 1,
            minLines: 1,
        );
        $span = static fn(int $packed, int $length): array => [
            PackedPosition::fileIndex($packed),
            PackedPosition::offset($packed),
            PackedPosition::offset($packed) + $length,
        ];

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $blocks = (new DuplicateBlockBuilder($request, $matches, $span))->build();
        $added = memory_get_peak_usage() - $before;

        self::assertCount(\count($matches), $blocks);
        self::assertCount(9, $blocks[0]->locations[0]->partialCopies['first']);
        self::assertTrue($blocks[0]->locations[0]->partialCopies['more']);
        self::assertLessThan(16 * 1024 * 1024, $added);
    }

    /** @return iterable<string, array{list<array{int, int, positive-int}>}> */
    public static function provideNestedCores(): iterable
    {
        yield 'one core' => [[[1, 0, self::FILES]]];
        yield 'two cores in every set' => [[[2, 0, self::FILES], [1, 3, self::FILES]]];
        yield 'two cores and a block of four files' => [[[2, 0, self::FILES], [1, 2, 4], [1, 3, self::FILES]]];
    }
}
