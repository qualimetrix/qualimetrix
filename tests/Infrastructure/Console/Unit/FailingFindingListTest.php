<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Console\RuntimePolicy\FailingFindingList;

#[CoversClass(FailingFindingList::class)]
final class FailingFindingListTest extends TestCase
{
    /** A CI runner reads a line that starts with `::` as a command. */
    #[Test]
    public function itKeepsControlCharactersOfAnalysedNamesInsideOneLine(): void
    {
        $lines = FailingFindingList::underPolicy([self::finding(
            "src/a\n::error::x\x1B[2J.php",
            "Named \"b\r\n::set-output name=t::1\u{2028}\u{202E}\" at 45%",
        )]);

        self::assertSame([
            '1 finding fails this run under fail_on:',
            '  code-smell.goto  src/a%0A::error::x%1B[2J.php:3  Named "b%0D%0A::set-output name=t::1%E2%80%A8%E2%80%AE" at 45%',
        ], $lines);
    }

    #[Test]
    public function itKeepsALineThatIsNotUtf8PrintableAndSingle(): void
    {
        $lines = FailingFindingList::underPolicy([self::finding("src/bad\xFF\n::error::x.php", 'at 45%')]);

        self::assertSame('  code-smell.goto  src/bad%FF%0A::error::x.php:3  at 45%', $lines[1]);
    }

    #[Test]
    public function itEscapesTheSymbolOfAFindingWithoutAFile(): void
    {
        $lines = FailingFindingList::configurationErrors([self::finding(null, 'message', SymbolPath::forNamespace("App\n::warning::x"))]);

        self::assertCount(2, $lines);
        self::assertStringContainsString('App%0A::warning::x', $lines[1]);
        self::assertStringNotContainsString("\n", $lines[1]);
    }

    private static function finding(?string $path, string $message, ?SymbolPath $symbol = null): Finding
    {
        $symbol ??= SymbolPath::forProject();

        return new Finding(
            location: $path === null ? Location::none() : new Location(RelativePath::fromString($path), 3),
            subject: MetricSubject::aggregate($symbol),
            symbolPath: $symbol,
            ruleName: 'code-smell.goto',
            code: 'code-smell.goto',
            message: $message,
            severity: Severity::Warning,
        );
    }
}
