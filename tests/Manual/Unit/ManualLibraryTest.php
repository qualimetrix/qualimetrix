<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Manual\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Manual\ManualLibrary;
use Qualimetrix\Manual\ManualUnavailable;

#[CoversClass(ManualLibrary::class)]
final class ManualLibraryTest extends TestCase
{
    #[Test]
    public function itListsThePagesOfTheIndexOnce(): void
    {
        $pages = array_map(
            static fn(RelativePath $page): string => $page->value(),
            new ManualLibrary(\dirname(__DIR__, 3) . '/manual')->pages(),
        );

        self::assertContains('rules/architecture/index.md', $pages);
        self::assertSame(array_values(array_unique($pages)), $pages);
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
        $this->expectException(ManualUnavailable::class);
        $this->expectExceptionMessage('"rules/none.md" is missing or not readable');

        new ManualLibrary('/nonexistent')->source(RelativePath::fromString('rules/none.md'));
    }

    #[Test]
    public function itRefusesAMissingDirectoryInsteadOfAnEmptyManual(): void
    {
        $this->expectException(ManualUnavailable::class);
        $this->expectExceptionMessage('"llms.txt" is missing or not readable');

        new ManualLibrary('/nonexistent')->pages();
    }
}
