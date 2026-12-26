<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Manual\Unit\Page;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Manual\Page\Heading;
use Qualimetrix\Manual\Page\HeadingAnchors;

/** The expected anchors are those of the built website. */
#[CoversClass(HeadingAnchors::class)]
#[CoversClass(Heading::class)]
final class HeadingAnchorsTest extends TestCase
{
    /**
     * @param list<string> $lines
     * @param list<string> $anchors
     */
    #[Test]
    #[DataProvider('provideHeadings')]
    public function itNamesHeadingsLikeTheWebsite(array $lines, array $anchors): void
    {
        $headings = array_values(array_filter(array_map(Heading::tryFromLine(...), $lines)));

        self::assertSame($anchors, HeadingAnchors::of($headings));
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function provideHeadings(): iterable
    {
        yield 'punctuation is dropped and spaces stay' => [['## LCOM -- Lack of Cohesion of Methods'], ['lcom----lack-of-cohesion-of-methods']];
        yield 'code and emphasis' => [['### The `rules` *key*'], ['the-rules-key']];
        yield 'a link gives its text' => [['## See [the guide](x.md#y)'], ['see-the-guide']];
        yield 'a type parameter is dropped as a tag' => [['## `list<string>` type'], ['list-type']];
        yield 'an explicit id wins' => [['### Every key {#every-key-id}', '## Cycles { #cycle-edge }'], ['every-key-id', 'cycle-edge']];
        yield 'repetitions are numbered' => [['## A', '## A', '## A'], ['a', 'a_1', 'a_2']];
        yield 'an explicit id is taken before it appears' => [['## A', '## B {#a}'], ['a_1', 'a']];
    }

    #[Test]
    public function itKeepsTheExplicitIdOutOfTheTitle(): void
    {
        $heading = Heading::tryFromLine('### Every key {#every-key}');

        self::assertNotNull($heading);
        self::assertSame([3, 'Every key', 'every-key'], [$heading->level, $heading->title, $heading->explicitId]);
        self::assertNull(Heading::tryFromLine('#not a heading'));
    }
}
