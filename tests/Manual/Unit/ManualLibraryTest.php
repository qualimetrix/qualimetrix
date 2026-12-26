<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Manual\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Manual\ManualLibrary;
use RuntimeException;

#[CoversClass(ManualLibrary::class)]
final class ManualLibraryTest extends TestCase
{
    #[Test]
    public function itListsEnglishPagesInAFixedOrder(): void
    {
        $pages = array_map(
            static fn(RelativePath $page): string => $page->value(),
            new ManualLibrary(\dirname(__DIR__, 3) . '/manual')->pages(),
        );
        $sorted = $pages;
        sort($sorted, \SORT_STRING);

        self::assertContains('rules/architecture/index.md', $pages);
        self::assertNotContains('rules/architecture/index.ru.md', $pages);
        self::assertSame($sorted, $pages);
    }

    #[Test]
    public function itAcceptsATrailingSeparator(): void
    {
        $directory = \dirname(__DIR__, 3) . '/manual';

        self::assertEquals(new ManualLibrary($directory)->pages(), new ManualLibrary($directory . '/')->pages());
    }

    #[Test]
    public function itNamesWhatItCannotRead(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot read "rules/none.md" in the manual directory "/nonexistent"');

        new ManualLibrary('/nonexistent')->source(RelativePath::fromString('rules/none.md'));
    }

    #[Test]
    public function itRefusesAMissingDirectoryInsteadOfAnEmptyManual(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The manual directory "/nonexistent" does not exist.');

        new ManualLibrary('/nonexistent')->pages();
    }
}
