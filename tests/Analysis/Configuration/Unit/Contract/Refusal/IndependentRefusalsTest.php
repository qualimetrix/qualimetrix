<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Configuration\Unit\Contract\Refusal;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\IndependentRefusals;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;
use RuntimeException;

#[CoversClass(IndependentRefusals::class)]
#[CoversClass(ConfigurationRefusal::class)]
final class IndependentRefusalsTest extends TestCase
{
    #[Test]
    public function itReturnsEveryResultUnderItsKeyWhenNothingIsRefused(): void
    {
        self::assertSame(
            ['a' => 'a1', 'b' => 'b2'],
            IndependentRefusals::each(['a' => 1, 'b' => 2], static fn(int $value, string $key): string => $key . $value),
        );
    }

    #[Test]
    public function itThrowsTheOnlyRefusalAsItIs(): void
    {
        $only = self::refusal('only');

        self::assertSame($only, self::caught(['fine' => null, 'bad' => $only]));
        self::assertSame([], $only->further());
    }

    #[Test]
    public function itVisitsEveryItemAndCarriesTheOthersInOrder(): void
    {
        $refusal = self::caught([self::refusal('first'), null, self::refusal('second'), self::refusal('third')]);

        self::assertSame('first', $refusal->summary());
        self::assertSame(['second', 'third'], self::summaries($refusal));
    }

    #[Test]
    public function itLaysNestedRefusalsOutFlatInTheOrderTheyWereFound(): void
    {
        $refusal = self::caught([
            self::refusal('1')->followedBy([self::refusal('2')]),
            self::refusal('3')->followedBy([self::refusal('4')->followedBy([self::refusal('5')])]),
        ]);

        self::assertSame('1', $refusal->summary());
        self::assertSame(['2', '3', '4', '5'], self::summaries($refusal));
    }

    #[Test]
    public function itKeepsWhatTheFirstRefusalSaysAndItsCause(): void
    {
        $cause = new RuntimeException('cause');
        $position = RefusedPosition::closed(['format'], 'nope', ['json']);
        $otherCause = new RuntimeException('other cause');
        $refusal = self::caught([
            ConfigurationRefusal::atConfigFileKey('qmx.yaml', $position, 'first', $cause),
            ConfigurationRefusal::aboutCommandLineInput('--x', 'second', $otherCause),
        ]);

        self::assertSame($position, $refusal->position());
        self::assertSame('qmx.yaml', $refusal->sources()[0]->locator());
        self::assertSame($cause, $refusal->getPrevious());
        self::assertSame($otherCause, $refusal->further()[0]->getPrevious());
        self::assertSame('--x', $refusal->further()[0]->sources()[0]->locator());
    }

    #[Test]
    public function itLetsAnyOtherFailureEndTheVisitAtOnce(): void
    {
        $visited = [];

        try {
            IndependentRefusals::each([1, 2, 3], static function (int $item) use (&$visited): void {
                $visited[] = $item;
                if ($item === 2) {
                    throw new LogicException('defect');
                }
            });
            self::fail('A defect was swallowed.');
        } catch (LogicException $failure) {
            self::assertSame('defect', $failure->getMessage());
        }
        self::assertSame([1, 2], $visited);
    }

    /** @param array<array-key, ?ConfigurationRefusal> $items */
    private static function caught(array $items): ConfigurationRefusal
    {
        try {
            IndependentRefusals::each($items, static fn(?ConfigurationRefusal $refusal): bool => $refusal === null ? true : throw $refusal);
        } catch (ConfigurationRefusal $refusal) {
            return $refusal;
        }

        self::fail('Nothing was refused.');
    }

    /** @return list<string> */
    private static function summaries(ConfigurationRefusal $refusal): array
    {
        return array_map(static fn(ConfigurationRefusal $one): string => $one->summary(), $refusal->further());
    }

    private static function refusal(string $summary): ConfigurationRefusal
    {
        return ConfigurationRefusal::aboutResolvedInput($summary);
    }
}
