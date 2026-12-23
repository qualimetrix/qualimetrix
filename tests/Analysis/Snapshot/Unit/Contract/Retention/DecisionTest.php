<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Contract\Retention;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Decision;
use ReflectionMethod;

#[CoversClass(Decision::class)]
final class DecisionTest extends TestCase
{
    #[Test]
    public function itCopiesRowsFieldsAndDirectoriesWithoutReorderingOrDeduplicating(): void
    {
        $key = '0';
        $order = 1;
        $row = ['x', 2];
        $directory = 'a';
        $decision = Decision::accepted([&$row, [&$key, &$order], ['x', 2]], ['z', &$directory, 'z']);
        $row = ['y', 3];
        $key = 'other';
        $order = 7;
        $directory = 'b';

        self::assertSame([['x', 2], ['0', 1], ['x', 2]], $decision->removals);
        self::assertSame(['z', 'a', 'z'], $decision->directories);
    }

    /** @return iterable<string, array{array<mixed>, array<mixed>}> */
    public static function malformed(): iterable
    {
        yield 'sparse files' => [[1 => ['a', 1]], []];
        yield 'sparse directories' => [[], [1 => 'a']];
        yield 'empty directory' => [[], ['a', '']];
        yield 'numeric directory' => [[], [0]];
        yield 'scalar row' => [['a'], []];
        yield 'sparse pair' => [[[1 => 'a', 2 => 1]], []];
        yield 'missing order' => [[['a']], []];
        yield 'extra field' => [[['a', 1, null]], []];
        yield 'empty key' => [[['', 1]], []];
        yield 'numeric key' => [[[0, 1]], []];
        foreach (['1', 1.0, true, 0, -1] as $i => $order) {
            yield 'invalid order ' . $i => [[['a', 1], ['b', $order]], []];
        }
    }

    /**
     * @param array<mixed> $files
     * @param array<mixed> $directories
     */
    #[Test]
    #[DataProvider('malformed')]
    public function itRejectsMalformedSelections(array $files, array $directories): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ReflectionMethod(Decision::class, 'accepted'))->invoke(null, $files, $directories);
    }
}
