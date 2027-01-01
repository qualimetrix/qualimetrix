<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootGaps;
use Qualimetrix\Analysis\Policy\Architecture\View\PathIndex;

#[CoversClass(RootGaps::class)]
#[CoversClass(PathIndex::class)]
final class RootGapsTest extends TestCase
{
    #[Test]
    public function itReturnsTheClosestGapIncludingExactAndNumericKeys(): void
    {
        $paths = [
            '2026/β' => 'child',
            2 => 'two',
            '2026/β/F.php' => 'file',
            '2026' => 'year',
            '02' => 'padded',
            -1 => 'negative',
            '.' => 'survey',
            0 => 'zero',
        ];
        foreach ([new RootGaps($paths), new RootGaps($paths, maxEntries: 1)] as $gaps) {
            self::assertSame('file', $gaps->gap('2026/β/F.php'));
            self::assertSame('child', $gaps->gap('2026/β/other/F.php'));
            self::assertSame('year', $gaps->gap('2026/β2/F.php'));
            self::assertSame('year', $gaps->gap('2026'));
            self::assertSame('two', $gaps->gap('2/F.php'));
            self::assertSame('padded', $gaps->gap('02/F.php'));
            self::assertSame('negative', $gaps->gap('-1/F.php'));
            self::assertSame('zero', $gaps->gap('0/F.php'));
            self::assertSame('survey', $gaps->gap('20260/F.php'));
            self::assertSame('survey', $gaps->gap('.'));
        }
    }

    #[Test]
    public function itBoundsTheFallbackAndNeverCertifiesAnUnverifiedParent(): void
    {
        $deep = str_repeat('a/', 32_000) . 'file.php';
        self::assertNull((new RootGaps([]))->gap($deep));
        $paths = ['a' => 'ancestor', 'src' => 'other'];
        self::assertSame('ancestor', (new RootGaps($paths, maxEntries: 2, maxBytes: 4))->gap($deep));
        foreach ([new RootGaps($paths, maxEntries: 1), new RootGaps($paths, maxBytes: 3)] as $gaps) {
            self::assertSame('ancestor', $gaps->gap('a'));
            self::assertNull($gaps->gap('ab/F.php'));
            self::assertSame('ancestor', $gaps->gap(str_repeat('a/', 16) . 'F.php'));
            self::assertStringContainsString('Insufficient resources', (string) $gaps->gap(str_repeat('a/', 17) . 'F.php'));
            self::assertStringContainsString('Insufficient resources', (string) $gaps->gap($deep));
        }
        self::assertSame('exact', (new RootGaps([$deep => 'exact'], maxEntries: 0))->gap($deep));
    }
}
