<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Retention;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryCategory;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryEntry;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryAction;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryRetention;
use ReflectionMethod;

#[CoversClass(HistoryEntry::class)]
#[CoversClass(HistoryRetention::class)]
final class HistoryRetentionTest extends TestCase
{
    #[Test]
    public function itAcceptsEmptyHistory(): void
    {
        $policy = new HistoryRetention();
        foreach (HistoryAction::cases() as $action) {
            self::assertSame([], $policy->removals([], $action, 0));
        }
    }

    #[Test]
    public function itPrunesOldExplicitEntries(): void
    {
        $entries = [new HistoryEntry(1, 'a', HistoryCategory::Explicit, 0)];
        foreach (range(2, 6) as $order) {
            $entries[] = new HistoryEntry($order, 'a', HistoryCategory::Automatic, 1);
        }

        $policy = new HistoryRetention();
        self::assertSame([1], $policy->removals($entries, HistoryAction::Prune, 0));
        self::assertSame([], $policy->removals($entries, HistoryAction::Trim, 0));
    }

    #[Test]
    public function itSeparatesExplicitPruneFromAutomaticTrim(): void
    {
        $entries = [];
        foreach (range(1, 5) as $order) {
            $entries[] = new HistoryEntry($order, 'a', HistoryCategory::Automatic, 1);
            $entries[] = new HistoryEntry($order + 5, 'a', HistoryCategory::Explicit, 2);
        }
        $entries[] = new HistoryEntry(11, 'a', HistoryCategory::Pin, 0);
        $policy = new HistoryRetention();
        self::assertSame([], $policy->removals($entries, HistoryAction::Trim, 0));
        self::assertSame(range(1, 5), $policy->removals($entries, HistoryAction::Prune, 0));
        self::assertSame(range(1, 10), $policy->removals($entries, HistoryAction::Clear, 0));
    }

    #[Test]
    public function itCountsEachScopeByPublicationOrderAcrossPermutations(): void
    {
        $entries = [];
        foreach (range(0, 5) as $round) {
            foreach (['0', '00', '1', '01'] as $index => $scope) {
                $entries[] = new HistoryEntry(1 + 10 * $round + $index, $scope, HistoryCategory::Automatic, 6 - $round);
            }
        }
        $entries[] = new HistoryEntry(\PHP_INT_MAX, '0', HistoryCategory::Pin, 0);
        $policy = new HistoryRetention();
        foreach ([$entries, array_reverse($entries), [...\array_slice($entries, 9), ...\array_slice($entries, 0, 9)]] as $inventory) {
            foreach (HistoryAction::cases() as $action) {
                $removed = $policy->removals($inventory, $action, 0);
                self::assertNotContains(\PHP_INT_MAX, $removed);
                if ($action === HistoryAction::Age) {
                    self::assertSame([], $removed);
                } elseif ($action !== HistoryAction::Clear) {
                    self::assertSame([1, 2, 3, 4], $removed);
                }
                $remaining = array_filter($inventory, static fn(HistoryEntry $entry): bool => !\in_array($entry->order, $removed, true));
                self::assertSame([], $policy->removals(array_values($remaining), $action, 0));
            }
        }
    }

    #[Test]
    public function itExpiresByIndividualTimestampEvenAfterClockRollback(): void
    {
        $now = \PHP_INT_MAX - 1;
        $entries = [
            new HistoryEntry(1, 'a', HistoryCategory::Automatic, $now - 10 * 86400),
            new HistoryEntry(2, 'a', HistoryCategory::Automatic, $now - 31 * 86400),
            new HistoryEntry(3, 'b', HistoryCategory::Explicit, $now - 2592000),
            new HistoryEntry(4, 'b', HistoryCategory::Explicit, $now - 2592001),
            new HistoryEntry(5, 'b', HistoryCategory::Pin, 0),
            new HistoryEntry(\PHP_INT_MAX, 'b', HistoryCategory::Automatic, \PHP_INT_MAX),
        ];
        $policy = new HistoryRetention();
        self::assertSame([2, 4], $policy->removals($entries, HistoryAction::Age, $now));
        self::assertSame([], $policy->removals($entries, HistoryAction::Prune, $now));
        self::assertSame([], $policy->removals($entries, HistoryAction::Trim, $now));
    }

    /** @return iterable<string, array{array<mixed>, int}> */
    public static function invalidInventories(): iterable
    {
        $pin = new HistoryEntry(1, 'a', HistoryCategory::Pin, 0);
        yield 'duplicate across scopes' => [[$pin, new HistoryEntry(1, 'b', HistoryCategory::Automatic, 1)], 0];
        yield 'sparse list' => [[1 => $pin], 0];
        yield 'invalid tail' => [[$pin, null], 0];
        yield 'negative time' => [[], -1];
    }

    /** @param array<mixed> $entries */
    #[Test]
    #[DataProvider('invalidInventories')]
    public function itRejectsInvalidInventory(array $entries, int $now): void
    {
        $this->expectException(InvalidArgumentException::class);
        // Exercise the runtime guard with inputs outside the declared list type.
        $method = new ReflectionMethod(HistoryRetention::class, 'removals');
        $method->invoke(new HistoryRetention(), $entries, HistoryAction::Clear, $now);
    }

    /** @return iterable<array{int, string, int}> */
    public static function invalidEntries(): iterable
    {
        yield [0, 'a', 0];
        yield [1, '', 0];
        yield [1, 'a', -1];
    }

    #[Test]
    #[DataProvider('invalidEntries')]
    public function itRejectsInvalidEntries(int $order, string $scope, int $publishedAt): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HistoryEntry($order, $scope, HistoryCategory::Automatic, $publishedAt);
    }
}
