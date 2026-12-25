<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Duplication\Unit\Matching;

use PHPUnit\Framework\Attributes\CoversClass;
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
     * Every file shares one call and each pair of files the next one too, so
     * 1200 longer matches nest one core of 2400 copies. A list of the core's
     * places kept per longer match adds 85 MiB, against 6 in all without it.
     */
    #[Test]
    public function itKeepsNoListOfAWidespreadCorePerLongerMatch(): void
    {
        $matches = [];
        for ($file = 0; $file < self::FILES; $file += 2) {
            $matches[] = [2, [PackedPosition::pack($file, 0), PackedPosition::pack($file + 1, 0)]];
        }
        $matches[] = [1, array_map(static fn(int $file): int => PackedPosition::pack($file, 0), range(0, self::FILES - 1))];
        $request = new DuplicateSearchRequest(
            hashIndex: [],
            retokenized: new RetokenizedFiles(array_fill(0, self::FILES, (new TokenNormalizer())->normalize('<?php foo bar')), []),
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

        self::assertCount(self::FILES / 2 + 1, $blocks);
        self::assertNotSame([], $blocks[0]->locations[0]->partialCopies['first']);
        self::assertLessThan(12 * 1024 * 1024, $added);
    }
}
