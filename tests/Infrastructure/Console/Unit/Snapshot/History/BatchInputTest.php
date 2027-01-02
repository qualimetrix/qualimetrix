<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit\Snapshot\History;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Infrastructure\Console\Snapshot\History\BatchInput;

#[CoversClass(BatchInput::class)]
final class BatchInputTest extends TestCase
{
    #[Test]
    public function itKeepsOrderDuplicatesAndExactOptionSpellings(): void
    {
        $criteria = ['key' => 'complexity.wmc', 'level' => 'class'];
        self::assertSame([
            ['show'],
            ['deps', 'App\Order'],
            ['metrics:show', 'class:App\Order'],
            ['metrics:rank', $criteria + ['minimum' => '1.0000000000001', 'consumers' => 'default', 'marked' => null]],
            ['metrics:rank', $criteria + ['minimum' => null, 'consumers' => null, 'marked' => 'api']],
            ['metrics:rank', $criteria + ['minimum' => null, 'consumers' => null, 'marked' => null]],
            ['show'],
        ], BatchInput::parse([
            '["show"]', '["deps","App\\\\Order"]', '["metrics:show","class:App\\\\Order"]',
            '["metrics:rank","complexity.wmc","class","consumers=default","min=1.0000000000001"]',
            '["metrics:rank","complexity.wmc","class","marked=api"]',
            '["metrics:rank","complexity.wmc","class"]', '["show"]',
        ]));
    }

    #[Test]
    public function itLimitsEncodedBytesIncludingWhitespacePerQuestion(): void
    {
        $raw = str_pad('["show"]', 16384);
        self::assertCount(32, BatchInput::parse(array_fill(0, 32, $raw)));
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('Question 2:');
        BatchInput::parse([$raw, $raw . ' ']);
    }

    #[Test]
    #[TestWith([0])]
    #[TestWith([33])]
    public function itRejectsAnInvalidQuestionCount(int $count): void
    {
        $this->expectException(ConfigurationRefusal::class);
        BatchInput::parse(array_fill(0, $count, '["show"]'));
    }

    #[Test]
    #[TestWith(['{'])]
    #[TestWith(['{"0":"show"}'])]
    #[TestWith(['[]'])]
    #[TestWith(['"show"'])]
    #[TestWith(['["deps",["A"]]'])]
    #[TestWith(['["deps",null]'])]
    #[TestWith(['["deps",42]'])]
    #[TestWith(['["deps"," "]'])]
    #[TestWith(['["show","--verify"]'])]
    #[TestWith(['["validate"]'])]
    #[TestWith(['["metrics:show"]'])]
    #[TestWith(['["metrics:rank","key"]'])]
    #[TestWith(['["metrics:rank","key","class","limit=1"]'])]
    #[TestWith(['["metrics:rank","key","class","min=0","min=0"]'])]
    #[TestWith(['["metrics:rank","key","class","marked"]'])]
    #[TestWith(['["metrics:rank","key","class","consumers= "]'])]
    #[TestWith(['["metrics:rank","key","class","marked=a","consumers=b"]'])]
    #[TestWith([false])]
    public function itIdentifiesTheFirstInvalidItem(mixed $raw): void
    {
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('Question 2:');
        BatchInput::parse(['["show"]', $raw, '[]']);
    }
}
