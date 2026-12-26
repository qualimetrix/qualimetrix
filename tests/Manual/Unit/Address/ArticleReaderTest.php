<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Manual\Unit\Address;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Manual\Address\Article;
use Qualimetrix\Manual\Address\ArticleReader;
use Qualimetrix\Manual\Address\PagePlaces;
use Qualimetrix\Manual\Address\Section;
use Qualimetrix\Manual\Contract\ManualAddress;
use Qualimetrix\Manual\Page\CompactPage;
use Qualimetrix\Manual\Page\MalformedPage;
use Qualimetrix\Manual\Page\PageLine;

#[CoversClass(ArticleReader::class)]
#[CoversClass(Article::class)]
#[CoversClass(Section::class)]
#[CoversClass(PagePlaces::class)]
final class ArticleReaderTest extends TestCase
{
    private const string PAGE = <<<'MD'
        # Coupling
        <!-- man: rule coupling -->
        intro [x](#x){ #tip }
        ## CBO
        <!-- man: rule coupling.cbo -->
        <!-- man: guide cbo -->
        about cbo
        ### Notes
        cbo notes
        <!-- llms:skip-begin -->
        ### Example
        hidden
        <!-- llms:skip-end -->
        ## Notes
        page notes <a id="fail"></a>
        #### Deep
        deep
        ## Ce { #ce }
        <!-- man: rule coupling.ce -->
        about ce
        ### Notes
        ce notes
        MD;

    #[Test]
    public function itKeepsNestedArticlesOutOfTheTextOfTheOuterOne(): void
    {
        $article = self::read(self::PAGE);

        self::assertSame(['coupling'], self::names($article));
        self::assertSame(['Notes', 'Deep'], array_column($article->text->descendants(), 'title'));
        self::assertStringNotContainsString('about cbo', self::text($article->text->lines()));
        self::assertStringContainsString('about cbo', self::text($article->wholeText));
        self::assertSame([['coupling.cbo', 'cbo'], ['coupling.ce']], array_map(self::names(...), $article->nested));
    }

    #[Test]
    public function itNamesSectionsWithinTheirArticle(): void
    {
        foreach (self::read(self::PAGE)->flattened() as $article) {
            self::assertNotNull($article->text->named('notes'), self::names($article)[0]);
        }
        self::assertNull(self::read(self::PAGE)->text->named('example'));
    }

    #[Test]
    #[DataProvider('provideAnchors')]
    public function itFindsThePlaceForAnAnchorOfTheWebsite(?string $anchor, string $address, ?string $section): void
    {
        $place = PagePlaces::onPage(RelativePath::fromString('rules/coupling.md'), self::PAGE)->at($anchor);

        self::assertSame([$address, $section], [self::names($place->article)[0], $place->section?->name]);
    }

    /** @return iterable<string, array{?string, string, ?string}> */
    public static function provideAnchors(): iterable
    {
        yield 'the page' => [null, 'coupling', null];
        yield 'an article' => ['ce', 'coupling.ce', null];
        yield 'a repeated heading, numbered over the page' => ['notes_1', 'coupling', 'notes'];
        yield 'a repeated heading in an article' => ['notes_2', 'coupling.ce', 'notes'];
        yield 'a heading left out for agents' => ['example', 'coupling.cbo', null];
        yield 'an id on a link' => ['tip', 'coupling', null];
        yield 'an id on an element' => ['fail', 'coupling', 'notes'];
        yield 'an anchor the page does not have' => ['none', 'coupling', null];
    }

    #[Test]
    #[DataProvider('provideMalformedPages')]
    public function itRefusesAMisplacedAddress(string $source, string $message): void
    {
        $this->expectException(MalformedPage::class);
        $this->expectExceptionMessage($message);

        self::read($source);
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideMalformedPages(): iterable
    {
        yield 'page without an address' => ["# A\ntext", 'line 1: the page has to begin with a heading that has an address'];
        yield 'not directly below' => ["# A\n<!-- man: rule a -->\ntext\n<!-- man: rule b -->", 'line 4: an address that is not directly below a heading'];
        yield 'unknown catalog' => ["# A\n<!-- man: rules a -->", 'line 2: an address that'];
        yield 'two names in one marker' => ["# A\n<!-- man: rule a b -->", 'line 2: an address that'];
    }

    private static function read(string $source): Article
    {
        return ArticleReader::read(RelativePath::fromString('rules/coupling.md'), CompactPage::fromSource($source));
    }

    /** @return list<string> */
    private static function names(Article $article): array
    {
        return array_map(static fn(ManualAddress $address): string => $address->name, $article->addresses);
    }

    /** @param list<PageLine> $lines */
    private static function text(array $lines): string
    {
        return implode("\n", array_column($lines, 'text'));
    }
}
