<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\Publication\Structured;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Reporting\Publication\Structured\PublishedNumber;

#[CoversClass(PublishedNumber::class)]
final class PublishedNumberTest extends TestCase
{
    #[Test]
    public function itSanitizesFloatPassesThroughNormalValue(): void
    {
        self::assertSame(3.14, PublishedNumber::finite(3.14));
    }

    #[Test]
    public function itSanitizesFloatPassesThroughZero(): void
    {
        self::assertSame(0.0, PublishedNumber::finite(0.0));
    }

    #[Test]
    public function itSanitizesFloatPassesThroughNegative(): void
    {
        self::assertSame(-42.5, PublishedNumber::finite(-42.5));
    }

    #[Test]
    public function itSanitizesFloatConvertsNanToNull(): void
    {
        self::assertNull(PublishedNumber::finite(\NAN));
    }

    #[Test]
    public function itSanitizesFloatConvertsInfinityToNull(): void
    {
        self::assertNull(PublishedNumber::finite(\INF));
    }

    #[Test]
    public function itSanitizesFloatConvertsNegativeInfinityToNull(): void
    {
        self::assertNull(PublishedNumber::finite(-\INF));
    }

    // --- finite ---

    #[Test]
    public function itSanitizesNumericPassesThroughInt(): void
    {
        self::assertSame(42, PublishedNumber::finite(42));
    }

    #[Test]
    public function itSanitizesNumericPassesThroughFloat(): void
    {
        self::assertSame(1.5, PublishedNumber::finite(1.5));
    }

    #[Test]
    public function itSanitizesNumericPassesThroughNull(): void
    {
        self::assertNull(PublishedNumber::finite(null));
    }

    #[Test]
    public function itSanitizesNumericConvertsNanToNull(): void
    {
        self::assertNull(PublishedNumber::finite(\NAN));
    }

    #[Test]
    public function itSanitizesNumericConvertsInfinityToNull(): void
    {
        self::assertNull(PublishedNumber::finite(\INF));
    }

    #[Test]
    public function itSanitizesNumericConvertsNegativeInfinityToNull(): void
    {
        self::assertNull(PublishedNumber::finite(-\INF));
    }

    // --- map ---

    #[Test]
    public function itSanitizesFloatArrayPassesThroughCleanValues(): void
    {
        $input = ['a' => 1.0, 'b' => 2, 'c' => 3.5];
        $expected = ['a' => 1.0, 'b' => 2, 'c' => 3.5];

        self::assertSame($expected, PublishedNumber::map($input));
    }

    #[Test]
    public function itSanitizesFloatArrayConvertsNonFiniteValues(): void
    {
        $input = ['ok' => 5.0, 'nan' => \NAN, 'inf' => \INF, 'neg_inf' => -\INF, 'int' => 10];
        $result = PublishedNumber::map($input);

        self::assertSame(5.0, $result['ok']);
        self::assertNull($result['nan']);
        self::assertNull($result['inf']);
        self::assertNull($result['neg_inf']);
        self::assertSame(10, $result['int']);
    }

    #[Test]
    public function itSanitizesFloatArrayHandlesEmptyArray(): void
    {
        self::assertSame([], PublishedNumber::map([]));
    }
}
