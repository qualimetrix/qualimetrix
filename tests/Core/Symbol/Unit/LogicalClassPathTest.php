<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\Symbol\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use ReflectionClass;

#[CoversClass(LogicalClassPath::class)]
final class LogicalClassPathTest extends TestCase
{
    #[Test]
    public function itWrapsOnlyAClassSymbol(): void
    {
        $path = new LogicalClassPath(SymbolPath::forClass('App', 'Service'));

        self::assertSame('class:App\\Service', $path->toCanonical());
    }

    #[Test]
    public function itTransfersOnlyTheSharedClassSymbol(): void
    {
        $symbol = SymbolPath::forClass('App', 'Service');
        $path = new LogicalClassPath($symbol);
        self::assertSame([$symbol], $path->__serialize());
        [$restored, $shared] = unserialize(serialize([$path, $symbol]));
        self::assertSame($shared, $restored->symbolPath);
        self::assertSame($path->toCanonical(), $restored->toCanonical());
    }

    #[Test]
    public function itRejectsACallableFromAWorker(): void
    {
        $path = (new ReflectionClass(LogicalClassPath::class))->newInstanceWithoutConstructor();
        $this->expectException(InvalidArgumentException::class);
        $path->__unserialize([SymbolPath::forMethod('App', 'Service', 'handle')]);
    }

    #[Test]
    public function itRejectsACallableSymbol(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new LogicalClassPath(SymbolPath::forMethod('App', 'Service', 'handle'));
    }
}
