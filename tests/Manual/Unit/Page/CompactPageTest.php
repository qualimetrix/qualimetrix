<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Manual\Unit\Page;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Manual\Page\CompactPage;
use Qualimetrix\Manual\Page\Fence;
use Qualimetrix\Manual\Page\MalformedPage;

#[CoversClass(CompactPage::class)]
#[CoversClass(Fence::class)]
#[CoversClass(MalformedPage::class)]
final class CompactPageTest extends TestCase
{
    #[Test]
    public function itLeavesOutASkipBlockThatBeginsInOneSectionAndEndsInAnother(): void
    {
        $page = CompactPage::fromSource(<<<'MD'
            ## Rule
            text
            <!-- llms:skip-begin -->
            ### Example
            hidden
            ### How to fix
            hidden
            <!-- llms:skip-end -->
            ### Configuration
            MD);

        self::assertSame(['## Rule', 'text', '', '### Configuration'], self::texts($page));
    }

    #[Test]
    public function itUnfoldsATextWrittenForAgentsOnly(): void
    {
        $page = CompactPage::fromSource("a\n<!-- llms-only\n- compact\n-->\nb");

        self::assertSame(['a', '- compact', 'b'], self::texts($page));
    }

    #[Test]
    public function itNumbersRepeatedHeadingsOverTheWholePageIncludingSkippedOnes(): void
    {
        $page = CompactPage::fromSource(<<<'MD'
            <!-- llms:skip-begin -->
            ### Example
            <!-- llms:skip-end -->
            ### Example
            MD);

        self::assertSame(['example_1'], self::anchors($page));
    }

    #[Test]
    public function itFindsNoHeadingInsideFencedCode(): void
    {
        $page = CompactPage::fromSource(<<<'MD'
            ````markdown
            # one
            ```
            # two
            ```
            # three
            ````
            # Real
            ~~~
            # four
            ~~~
            MD);

        self::assertSame(['real'], self::anchors($page));
    }

    #[Test]
    public function itLeavesMarkersInsideFencedCodeAlone(): void
    {
        $source = "```\n<!-- llms:skip-begin -->\nx\n<!-- llms:skip-end -->\n<!-- llms:skip-end -->\n<!-- llms-only\n-->\n```";

        self::assertSame(explode("\n", $source), self::texts(CompactPage::fromSource($source)));
    }

    #[Test]
    public function itCountsTheIdOfALinkAsTaken(): void
    {
        self::assertSame(['a_1'], self::anchors(CompactPage::fromSource("[x](x.md \"y (z)\"){ #a }\n## A")));
    }

    #[Test]
    public function itLeavesArrowsAndCommentSyntaxInTheTextAlone(): void
    {
        $source = "The edge `A --> B` is forbidden, A --> C is not.\nWrite `<!--` first. <!-- note -->\nSee `[y]: x` and [z].";

        self::assertSame(explode("\n", $source), self::texts(CompactPage::fromSource($source)));
    }

    #[Test]
    public function itReadsAnyLineEndings(): void
    {
        self::assertSame(['# A', 'b', 'c'], self::texts(CompactPage::fromSource("# A\r\nb\rc")));
    }

    #[Test]
    #[DataProvider('provideMalformedPages')]
    public function itRefusesMarkersThatDoNotPairUp(string $source, string $message): void
    {
        $this->expectException(MalformedPage::class);
        $this->expectExceptionMessage($message);

        CompactPage::fromSource($source);
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideMalformedPages(): iterable
    {
        yield 'skip block without an end' => ["a\n<!-- llms:skip-begin -->\nb", 'line 2: the block opened here is never closed'];
        yield 'end without a beginning' => ["a\n<!-- llms:skip-end -->", 'line 2: a marker that opens no block'];
        yield 'nested block' => ["<!-- llms:skip-begin -->\n<!-- llms:skip-begin -->", 'line 2: a marker inside the llms:skip block opened at line 1'];
        yield 'marker beside text' => ['text <!-- llms:skip-begin -->', 'line 1: a marker that opens no block, or shares its line with text'];
        yield 'compact text without an end' => ["<!-- llms-only\nb", 'line 1: the block opened here is never closed'];
        yield 'compact text closed beside text' => ["<!-- llms-only\nb -->", 'line 2: a closing sequence beside text or in code inside the llms-only block opened at line 1'];
        yield 'compact text closed in code' => ["<!-- llms-only\n```\n-->\n```\n-->", 'line 3: a closing sequence beside text or in code'];
        yield 'nested compact text' => ["<!-- llms-only\n<!-- llms-only\na\n-->\n-->", 'line 2: a marker inside the llms-only block opened at line 1'];
        yield 'heading in compact text' => ["<!-- llms-only\n## A\n-->", 'line 2: a heading or an id, which the website does not have'];
        yield 'id in compact text' => ["<!-- llms-only\n[x](x.md){ #a }\n-->", 'line 2: a heading or an id, which the website does not have'];
        yield 'nested skip block in compact text' => ["<!-- llms-only\n<!-- llms:skip-begin -->\n-->", 'line 2: a closing sequence beside text'];
        yield 'compact text without a beginning' => ["a\n-->", 'line 2: a marker that opens no block'];
        yield 'link with a title in other quotes' => ["a\n[x](x.md 'y')", 'line 2: a link in a form the manual does not support'];
        yield 'link by a label' => ["See [x][y].\n\n[y]: x.md", 'line 3: a link in a form the manual does not support'];
        yield 'comment over several lines' => ["a\n<!--\nb\n-->", 'line 2: a comment has to fit on one line'];
        yield 'link with a space after the address' => ['[x](x.md )', 'line 1: a link in a form the manual does not support'];
        yield 'code without an end' => ["a\n````\n```\n<!-- llms:skip-begin -->", 'line 2: the code block opened here is never closed'];
    }

    /** @return list<string> */
    private static function texts(CompactPage $page): array
    {
        return array_column($page->lines, 'text');
    }

    /** @return list<string> */
    private static function anchors(CompactPage $page): array
    {
        return array_values(array_filter(array_column($page->lines, 'anchor'), is_string(...)));
    }
}
