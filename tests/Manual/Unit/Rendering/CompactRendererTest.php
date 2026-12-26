<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Manual\Unit\Rendering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Manual\Page\MalformedPage;
use Qualimetrix\Manual\Page\PageLine;
use Qualimetrix\Manual\Rendering\CompactRenderer;
use Qualimetrix\Manual\Rendering\LinkTarget;
use Qualimetrix\Manual\Rendering\PageLink;

#[CoversClass(CompactRenderer::class)]
#[CoversClass(PageLink::class)]
final class CompactRendererTest extends TestCase
{
    #[Test]
    #[DataProvider('provideTexts')]
    public function itRendersCompactMarkdown(string $source, string $expected): void
    {
        self::assertSame($expected . "\n", self::render($source));
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideTexts(): iterable
    {
        yield 'callout without a title' => ["!!! note\n    text\n\nafter", "> **Note:**\n> text\n\nafter"];
        yield 'folded callout with a table' => [
            "??? tip \"Title\"\n    | a    | b   |\n    | ---- | :-----: |\n",
            "> **Title:**\n> | a | b |\n> | --- | :---: |",
        ];
        yield 'callout with a paragraph break' => ["!!! warning \"W\"\n    one\n\n    two", "> **W:**\n> one\n>\n> two"];
        yield 'tab with a code block' => [
            "=== \"CLI\"\n\n    ```bash\n    qmx check\n    ```\n=== \"YAML\"\n    x",
            "**CLI:**\n\n```bash\nqmx check\n```\n\n**YAML:**\n\nx",
        ];
        yield 'fenced code is not touched' => [
            "```\n!!! note\n---\n| a    | b |\n[x](y.md)\n<!-- c -->\n```",
            "```\n!!! note\n---\n| a    | b |\n[x](y.md)\n<!-- c -->\n```",
        ];
        yield 'blank lines collapse outside code only' => ["a\n\n\n\n```\nb\n\n\nc\n```\n\n\nd", "a\n\n```\nb\n\n\nc\n```\n\nd"];
        yield 'rulers and comments go' => ["a\n\n---\n\n<!-- man: rule x -->\nb", "a\n\nb"];
    }

    #[Test]
    #[DataProvider('provideLinks')]
    public function itAddressesLinksBetweenPages(string $source, string $expected): void
    {
        self::assertSame($expected . "\n", self::render($source));
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideLinks(): iterable
    {
        yield 'sibling' => ['[a](cbo.md)', '[a](rules/cbo.md|)'];
        yield 'parent with an anchor' => ['[a](../usage/x.md#b-c)', '[a](usage/x.md|b-c)'];
        yield 'within the page' => ['[a](#b)', '[a](rules/page.md|b)'];
        yield 'absolute address of a page' => ['[a](https://qualimetrix.dev/usage/x.md#b)', '[a](usage/x.md|b)'];
        yield 'address of an HTML page is external' => ['[a](https://qualimetrix.dev/usage/x/)', '[a](https://qualimetrix.dev/usage/x/)'];
        yield 'other site' => ['[a](https://example.com/x.md)', '[a](https://example.com/x.md)'];
        yield 'mail' => ['[a](mailto:a@example.com)', '[a](mailto:a@example.com)'];
        yield 'link with a title' => ['[a](x.md#b "see it"){ #here }', '[a](rules/x.md|b "see it")'];
        yield 'compact id on a link' => ['[a](x.md){#here}', '[a](rules/x.md|)'];
        yield 'id on a link' => ['| [a](x.md){ #here } | b |', '| [a](rules/x.md|) | b |'];
    }

    #[Test]
    #[DataProvider('provideLinksOutside')]
    public function itRefusesALinkThatDoesNotStayInside(string $address): void
    {
        $this->expectException(MalformedPage::class);
        $this->expectExceptionMessage(\sprintf('link to %s, which is no page inside the documentation', $address));

        self::render(\sprintf('[a](%s)', $address));
    }

    /** @return iterable<string, array{string}> */
    public static function provideLinksOutside(): iterable
    {
        yield 'above the root' => ['../../README.md'];
        yield 'the root itself' => ['../'];
        yield 'from the root of the site' => ['/usage/x.md'];
    }

    #[Test]
    public function itShowsAnchorsOnlyWhereAddressesNameThem(): void
    {
        $source = "## Events { #events }\n\n<a id=\"old\"></a>\nText {#kept}\n\n```\n# x {#y}\n```";

        self::assertSame("## Events\n\nText {#kept}\n\n```\n# x {#y}\n```\n", self::render($source, false));
        self::assertSame($source . "\n", self::render($source, true));
    }

    private static function render(string $source, bool $anchors = true): string
    {
        $links = new class ($anchors) implements LinkTarget {
            public function __construct(private bool $anchors) {}

            public function usesAnchors(): bool
            {
                return $this->anchors;
            }

            public function addressOf(PageLink $link): string
            {
                return $link->page->value() . '|' . $link->anchor;
            }
        };

        return new CompactRenderer($links)->render(RelativePath::fromString('rules/page.md'), array_map(static fn(string $text): PageLine => new PageLine($text), explode("\n", $source)));
    }
}
