<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Observation\Roster;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterBudget;
use Qualimetrix\Analysis\Run\Preparation\CollectionEvidence;
use Qualimetrix\Analysis\Run\Preparation\CollectionTerminals;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;

#[CoversClass(CollectionTerminals::class)]
final class CollectionTerminalsTest extends TestCase
{
    private function outcome(string $file, int $ordinal, ?FileProcessingFailureKind $failure = null): SourceOutcome
    {
        $slot = new SourceSlot('attempt', $ordinal, AbsolutePath::fromString('/' . $file), RelativePath::fromString($file), null);
        $outcome = SourceOutcome::forResult($slot, $failure, null);
        self::assertNotNull($outcome);

        return $outcome;
    }

    #[Test]
    public function itKeepsLateFailuresInTheGraphAndPreservesEarlierParseFailures(): void
    {
        $rows = [$this->outcome('removed.php', 0), $this->outcome('late.php', 0), $this->outcome('bad.php', 1, FileProcessingFailureKind::Parse)];
        $attempt = new CollectionTerminals(new RosterBudget(6, 1000));
        self::assertTrue($attempt->collect(new CollectionEvidence($rows, ['removed.php'], ['late.php', 'bad.php'])));
        self::assertSame(['late.php' => true], $attempt->sources);
        self::assertSame(['removed.php' => 'parse', 'late.php' => 'unreadable-file', 'bad.php' => 'parse'], $attempt->terminals);
    }

    #[Test]
    public function itRejectsForeignFailuresAndDuplicateOrMisorderedOutcomes(): void
    {
        $first = $this->outcome('a.php', 0);
        $second = $this->outcome('b.php', 1);
        foreach ([
            new CollectionEvidence([$first, $first], [], []),
            new CollectionEvidence([$second, $first], [], []),
            new CollectionEvidence([$first], ['b.php'], []),
            new CollectionEvidence([$first], ['a.php', 'a.php'], []),
            new CollectionEvidence([$first], [], ['b.php']),
            new CollectionEvidence([$first], ['a.php'], ['a.php']),
        ] as $evidence) {
            self::assertFalse((new CollectionTerminals(new RosterBudget(10, 1000)))->collect($evidence));
        }
    }
}
