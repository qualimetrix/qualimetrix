<?php

declare(strict_types=1);

namespace Qualimetrix\ManualPublication\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Manual\ManualLibrary;
use Qualimetrix\ManualPublication\PageCopies;
use Qualimetrix\ManualPublication\PageCopyLinks;

#[CoversClass(PageCopies::class)]
#[CoversClass(PageCopyLinks::class)]
final class PageCopiesTest extends TestCase
{
    private const array NAVIGATION = ['index.md', 'rules/index.md', 'rules/size.md', 'changelog.md'];

    private const array FILES = [
        'llms.txt' => '[all](https://qualimetrix.dev/rules/index.md) [size](https://qualimetrix.dev/rules/size.md#limits "Limits")',
        'rules/index.md' => '[size](size.md#limits) [home](../index.md) [changes](../changelog.md)',
        'rules/size.md' => '[all](index.md) [here](#limits) [copy](https://qualimetrix.dev/rules/index.md)',
        'rules/size.ru.md' => '[нет](none.md)',
    ];

    private string $directory;

    protected function setUp(): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'qmx-manual-');
        self::assertIsString($directory);
        unlink($directory);
        mkdir($directory . '/rules', 0o777, true);
        $this->directory = $directory;
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::FILES) as $path) {
            @unlink($this->directory . '/' . $path);
        }
        rmdir($this->directory . '/rules');
        rmdir($this->directory);
    }

    #[Test]
    public function itLinksToCopiesAndToHtmlPagesThatHaveNone(): void
    {
        $copies = $this->copies(self::FILES, self::NAVIGATION);

        self::assertSame([], $copies->problems);
        self::assertSame(
            [
                'rules/index.md' => "[size](https://qualimetrix.dev/rules/size.md#limits) [home](https://qualimetrix.dev/) [changes](https://qualimetrix.dev/changelog/)\n",
                'rules/size.md' => "[all](https://qualimetrix.dev/rules/index.md) [here](#limits) [copy](https://qualimetrix.dev/rules/index.md)\n",
            ],
            $copies->texts,
        );
    }

    /**
     * @param array<string, string> $changed
     * @param list<string> $navigation
     */
    #[Test]
    #[DataProvider('provideProblems')]
    public function itNamesWhatIsInvisibleOnTheSite(array $changed, array $navigation, string $problem): void
    {
        self::assertSame([$problem], $this->copies([...self::FILES, ...$changed], $navigation)->problems);
    }

    /** @return iterable<string, array{array<string, string>, list<string>, string}> */
    public static function provideProblems(): iterable
    {
        yield 'page missing from the index' => [
            ['llms.txt' => '[all](https://qualimetrix.dev/rules/index.md)'],
            self::NAVIGATION,
            'llms.txt: no link to rules/size.md, so agents cannot find the page',
        ];
        yield 'index names a page without a copy' => [
            ['llms.txt' => self::FILES['llms.txt'] . ' [x](https://qualimetrix.dev/rules/x.md)'],
            self::NAVIGATION,
            'llms.txt: link to rules/x.md, which has no copy',
        ];
        yield 'unfinished link in the index' => [
            ['llms.txt' => self::FILES['llms.txt'] . ' [size](https://qualimetrix.dev/rules/size.md'],
            self::NAVIGATION,
            'llms.txt: https://qualimetrix.dev/rules/size.md is not written as a complete link',
        ];
        yield 'link without an opening bracket in the index' => [
            ['llms.txt' => self::FILES['llms.txt'] . ' size](https://qualimetrix.dev/rules/size.md)'],
            self::NAVIGATION,
            'llms.txt: https://qualimetrix.dev/rules/size.md is not written as a complete link',
        ];
        yield 'absolute link to nothing' => [
            ['rules/size.md' => '[x](https://qualimetrix.dev/rules/x.md)'],
            self::NAVIGATION,
            'rules/size.md: link to rules/x.md, which the site does not have',
        ];
        yield 'link out of the documentation' => [
            ['rules/size.md' => '[x](../../README.md)'],
            self::NAVIGATION,
            'rules/size.md: link to ../../README.md, which is no page inside the documentation',
        ];
        yield 'link to nothing' => [
            ['rules/size.md' => '[x](x.md)'],
            self::NAVIGATION,
            'rules/size.md: link to rules/x.md, which the site does not have',
        ];
        yield 'unbalanced marker' => [
            ['rules/size.md' => '<!-- llms:skip-begin -->'],
            self::NAVIGATION,
            'rules/size.md: line 1: the block opened here is never closed',
        ];
        yield 'page the site does not show' => [
            [],
            ['index.md', 'rules/index.md', 'changelog.md'],
            'rules/size.md: not in the navigation of the site',
        ];
        yield 'navigation names a missing page' => [
            [],
            [...self::NAVIGATION, 'rules/x.md'],
            'rules/x.md: in the navigation, but not in the manual',
        ];
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $navigation
     */
    private function copies(array $files, array $navigation): PageCopies
    {
        foreach ($files as $path => $content) {
            file_put_contents($this->directory . '/' . $path, $content);
        }

        return PageCopies::of(new ManualLibrary($this->directory), $navigation);
    }
}
