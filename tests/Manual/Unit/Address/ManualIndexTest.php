<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Manual\Unit\Address;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Manual\Address\CloseEntries;
use Qualimetrix\Manual\Address\Entry;
use Qualimetrix\Manual\Address\ManualIndex;
use Qualimetrix\Manual\Contract\Catalog;
use Qualimetrix\Manual\Contract\ManualAddress;
use Qualimetrix\Manual\ManualLibrary;
use Qualimetrix\Manual\ManualUnavailable;

#[CoversClass(ManualIndex::class)]
#[CoversClass(CloseEntries::class)]
#[CoversClass(ManualAddress::class)]
final class ManualIndexTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'qmx-manual-');
        self::assertIsString($directory);
        unlink($directory);
        mkdir($directory);
        $this->directory = $directory;
        file_put_contents($directory . '/llms.txt', "# Map\n[a](https://qualimetrix.dev/a.md) [b](https://qualimetrix.dev/b.md#x)\n## Architecture checks\nlist");
        file_put_contents($directory . '/a.md', <<<'MD'
            # Rules
            <!-- man: guide rules -->
            ## Coupling
            <!-- man: rule coupling -->
            ### CBO
            <!-- man: rule coupling.cbo -->
            counts collaborators
            ### Ce
            <!-- man: rule coupling.ce -->
            ## Architecture
            <!-- man: rule architecture -->
            MD);
        file_put_contents($directory . '/b.md', <<<'MD'
            # Configuration
            <!-- man: config rules -->
            ## Fail on
            <!-- man: config failOn -->
            ## Architecture
            <!-- man: config architecture -->
            MD);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), [$this->directory . '/llms.txt', $this->directory . '/a.md', $this->directory . '/b.md']);
        rmdir($this->directory);
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('provideNames')]
    public function itFindsAnExactName(?Catalog $catalog, string $name, array $expected): void
    {
        self::assertSame($expected, self::commands($this->index()->find($catalog, $name)));
    }

    /** @return iterable<string, array{?Catalog, string, list<string>}> */
    public static function provideNames(): iterable
    {
        yield 'one catalog' => [null, 'coupling.cbo', ['rule coupling.cbo']];
        yield 'several catalogs' => [null, 'architecture', ['rule architecture', 'config architecture']];
        yield 'a named catalog' => [Catalog::Config, 'architecture', ['config architecture']];
        yield 'as written' => [null, 'failOn', ['config failOn']];
        yield 'snake' => [null, 'fail_on', ['config failOn']];
        yield 'kebab' => [Catalog::Config, 'fail-on', ['config failOn']];
        yield 'the map' => [null, 'capabilities', ['guide capabilities']];
        yield 'a miss' => [null, 'coupling.cbx', []];
        yield 'another catalog' => [Catalog::Guide, 'coupling.cbo', []];
    }

    #[Test]
    public function itFindsTheLongestKnownBeginning(): void
    {
        $index = $this->index();

        self::assertSame('architecture', $index->enclosing(Catalog::Config, 'architecture.layers.patterns')?->address->name);
        self::assertNull($index->enclosing(Catalog::Config, 'nothing.at.all'));
    }

    #[Test]
    public function itOrdersCloseEntries(): void
    {
        $entries = $this->index()->entries();

        self::assertSame('rule coupling.cbo', self::commands(CloseEntries::to('coupling.cbx', $entries))[0]);
        self::assertSame(['rule coupling.cbo'], self::commands(CloseEntries::to('collaborators', $entries)));
        self::assertSame([], CloseEntries::to('zzz-qqq-xxx', $entries));
    }

    #[Test]
    public function itResolvesALinkIntoTheMap(): void
    {
        $place = $this->index()->placeOf(RelativePath::fromString('llms.txt'), 'architecture-checks');

        self::assertSame(['capabilities', 'architecture-checks'], [$place?->article->addresses[0]->name, $place?->section?->name]);
        self::assertNull($this->index()->placeOf(RelativePath::fromString('changelog.md'), null));
    }

    #[Test]
    public function itRefusesAnIncompleteManualInsteadOfMissingItsEntries(): void
    {
        rename($this->directory . '/a.md', $this->directory . '/moved');
        try {
            $this->index()->find(null, 'coupling.cbo');
            self::fail('The index was built without a page.');
        } catch (ManualUnavailable $failure) {
            self::assertStringContainsString('"a.md" is missing or not readable', $failure->getMessage());
        } finally {
            rename($this->directory . '/moved', $this->directory . '/a.md');
        }
    }

    #[Test]
    public function itAnswersForAFamilyWithoutListingIt(): void
    {
        file_put_contents($this->directory . '/b.md', "# Computed\n<!-- man: rule computed -->\n<!-- man: rule computed.* -->");
        $index = $this->index();

        self::assertSame('Computed', $index->family(null, 'computed.risk')?->article->text->title);
        self::assertNull($index->family(Catalog::Config, 'computed.risk'));
        self::assertNull($index->family(null, 'computedx'));
        self::assertNotContains('rule computed.*', self::commands($index->entries()));
    }

    #[Test]
    #[DataProvider('provideMisplacedFamilies')]
    public function itRefusesAFamilyThatIsNotBesideItsOwnName(string $page): void
    {
        file_put_contents($this->directory . '/b.md', $page);

        $this->expectException(ManualUnavailable::class);
        $this->expectExceptionMessage('"rule computed.*" is not beside the address without the asterisk');
        $this->index()->entries();
    }

    /** @return iterable<string, array{string}> */
    public static function provideMisplacedFamilies(): iterable
    {
        yield 'alone' => ["# B\n<!-- man: rule computed.* -->"];
        yield 'on another article' => ["# B\n<!-- man: rule computed -->\n## C\n<!-- man: rule computed.* -->"];
    }

    #[Test]
    #[DataProvider('provideKeysFromErrors')]
    public function itFindsTheKeyAroundAPlaceNamedInAnError(string $place, ?string $expected): void
    {
        file_put_contents($this->directory . '/b.md', "# B\n<!-- man: config architecture -->\n## L\n<!-- man: config architecture.layers -->\n## P\n<!-- man: config paths -->");

        self::assertSame($expected, $this->index()->enclosing(Catalog::Config, $place)?->address->name);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function provideKeysFromErrors(): iterable
    {
        yield 'a key below' => ['architecture.layers.name', 'architecture.layers'];
        yield 'an element' => ['paths[0]', 'paths'];
        yield 'a key of an element' => ['architecture.layers[0].exclude', 'architecture.layers'];
        yield 'an element of a key of an element' => ['architecture.layers[0].exclude.patterns[12]', 'architecture.layers'];
        yield 'nested lists' => ['architecture.layers[0][1]', 'architecture.layers'];
        yield 'a dot inside brackets' => ['architecture.layers[a.b].name', 'architecture.layers'];
        yield 'another key of the section' => ['architecture.other[0]', 'architecture'];
        yield 'a longer word' => ['pathsextra.x', null];
        yield 'an unclosed bracket' => ['paths[0', 'paths'];
        yield 'an unknown root' => ['unknown[0].name', null];
        yield 'a stray bracket' => ['unknown]b', null];
    }

    #[Test]
    public function itNamesAnArticleOnceByItsClosestName(): void
    {
        file_put_contents($this->directory . '/b.md', "# Two commands\n<!-- man: command graph:one -->\n<!-- man: command graph:two -->");

        self::assertSame(['command graph:two'], self::commands($this->index()->closeTo(null, 'graph:twa')));
    }

    #[Test]
    public function itNamesAnArticleFoundByItsTextOnce(): void
    {
        file_put_contents($this->directory . '/b.md', "# Two commands\n<!-- man: command one -->\n<!-- man: command two -->\n\nBoth take quokkas.");

        self::assertSame(['command one'], self::commands($this->index()->closeTo(null, 'quokkas')));
    }

    #[Test]
    public function itRefusesAnAddressDeclaredTwice(): void
    {
        file_put_contents($this->directory . '/b.md', "# B\n<!-- man: rule Coupling.CBO -->");

        $this->expectException(ManualUnavailable::class);
        $this->expectExceptionMessage('is declared twice');

        $this->index()->entries();
    }

    private function index(): ManualIndex
    {
        return new ManualIndex(new ManualLibrary($this->directory));
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<string>
     */
    private static function commands(array $entries): array
    {
        return array_map(static fn(Entry $entry): string => $entry->address->catalog->value . ' ' . $entry->address->name, $entries);
    }
}
