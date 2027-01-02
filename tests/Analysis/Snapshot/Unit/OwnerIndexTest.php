<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Format\Owners\MarkRecords;
use Qualimetrix\Analysis\Snapshot\Format\Owners\OwnerBlock;
use Qualimetrix\Analysis\Snapshot\Format\Owners\OwnerIndex;
use Qualimetrix\Analysis\Snapshot\Format\Owners\OwnerReader;
use Qualimetrix\Analysis\Snapshot\Format\Owners\ViewDirectory;
use Qualimetrix\Analysis\Snapshot\Format\RecordCursor;
use Qualimetrix\Analysis\Snapshot\Format\RecordLine;
use Qualimetrix\Analysis\Snapshot\Query\Views\CycleMarks;
use UnexpectedValueException;

/** @phpstan-import-type AssignmentRow from AssignmentRead */
#[CoversClass(OwnerIndex::class)]
#[CoversClass(OwnerReader::class)]
#[CoversClass(MarkRecords::class)]
#[CoversClass(ViewDirectory::class)]
#[CoversClass(OwnerBlock::class)]
#[CoversClass(CycleMarks::class)]
final class OwnerIndexTest extends TestCase
{
    #[Test]
    public function itRequiresAViewNameBeforeIndexingItByString(): void
    {
        self::assertSame('v1', ViewDirectory::summaryName(['view', 'v1'], [], null));
        $this->expectException(UnexpectedValueException::class);
        ViewDirectory::summaryName(['view', '123'], [], null);
    }

    #[Test]
    #[TestWith([0])]
    #[TestWith([8192])]
    #[TestWith([8193])]
    public function itIndexesEachViewInEncounterOrderIncludingEmptyAndPartialChunks(int $count): void
    {
        $index = new OwnerIndex(self::checkpoint(...));
        $names = $expected = [];
        for ($i = 0; $i < $count; ++$i) {
            $names[] = $name = 'C' . $i;
            $owner = match ($i % 4) {
                0 => 'second',
                1 => 'first',
                2 => false,
                default => true,
            };
            $expected[$name] = $owner;
            $index->observe(self::row('split', $name, $owner));
            $index->observe(self::row('reverse', $name, $owner === 'second' ? 'first' : 'second'));
        }
        $facts = self::facts($names);
        $rows = iterator_to_array($index->rows($facts->viewNames(), $names, $facts->metadata(...), $facts->policy(...)), false);
        OwnerIndex::verify($index->rows($facts->viewNames(), $names, $facts->metadata(...), $facts->policy(...)), $rows);
        $split = self::reader($rows)->read('split', $facts->viewNames(), $names);
        $reverse = self::reader($rows)->read('reverse', $facts->viewNames(), $names);
        self::assertSame($expected, $split['owners']);
        self::assertSame($names, $reverse['observedNames']);
        self::assertSame($count === 0 ? null : 'first', $reverse['owners']['C0'] ?? null);
        self::assertTrue($split['provisional']);
        self::assertFalse($reverse['provisional']);
        $marks = $split['marks'];
        self::assertTrue($marks('first', 'second', 'extends'));
        self::assertTrue($marks('first', 'second', 'new'));
        self::assertFalse($marks('first', 'second', 'implements'));
        self::assertTrue($marks('first', 'absent-instance', 'new'));
        self::assertFalse($marks('first', 'absent-instance', 'extends'));
        self::assertTrue($marks('first', 'unused', 'implements'));
        self::assertFalse($marks('unused', 'first', 'implements'));
        self::assertFalse($reverse['marks']('first', 'second', 'new'));
    }

    /** @param list<mixed> $replacement */
    #[Test]
    #[TestWith(['directory', ['directory', 'split', 1, 3]])]
    #[TestWith(['owners', ['owners', 2, 0]])]
    #[TestWith(['name', ['name', 'B']])]
    #[TestWith(['view', ['view', 'split', 1, 3]])]
    #[TestWith(['view', ['view', '123', false, 3]])]
    #[TestWith(['directory', ['directory', '123', 5, 17]])]
    #[TestWith(['layer', ['layer', 2, '123']])]
    #[TestWith(['layer', ['layer', 2, 123]])]
    #[TestWith(['to', ['to', '123']])]
    #[TestWith(['from', ['from', '*']])]
    #[TestWith(['relations', ['relations', ['unknown']]])]
    #[TestWith(['relations', ['relations', ['new', 'new']]])]
    #[TestWith(['relations', ['relations', []]])]
    #[TestWith(['codes', ['codes', 1, 'AAAAAg==']])]
    #[TestWith(['codes', ['codes', 0, 'AAAA']])]
    #[TestWith(['codes', ['codes', 0, '%%%%']])]
    public function itRejectsDamagedSupportingRecords(string $tag, array $replacement): void
    {
        $index = new OwnerIndex(self::checkpoint(...));
        $index->observe(self::row('split', 'A', 'second'));
        $index->observe(self::row('reverse', 'A', 'first'));
        $facts = self::facts(['A']);
        $rows = iterator_to_array($index->rows($facts->viewNames(), ['A'], $facts->metadata(...), $facts->policy(...)), false);
        $position = array_search($tag, array_column($rows, 0), true);
        self::assertIsInt($position);
        $rows[$position] = $replacement;
        $this->expectException(UnexpectedValueException::class);
        self::reader($rows)->read('split', $facts->viewNames(), ['A']);
    }

    #[Test]
    #[TestWith(['duplicate'])]
    #[TestWith(['unknown'])]
    #[TestWith(['short'])]
    public function itRejectsContradictionsAfterObservingTheMatrix(string $fault): void
    {
        $index = new OwnerIndex(self::checkpoint(...));
        $index->observe(self::row('split', 'A', $fault === 'unknown' ? 'absent-instance' : 'second'));
        $index->observe(self::row('reverse', 'A', 'first'));
        if ($fault === 'duplicate') {
            $index->observe(self::row('split', 'A', 'second'));
        }
        $this->expectException(UnexpectedValueException::class);
        $facts = self::facts($fault === 'short' ? ['A', 'B'] : ['A']);
        iterator_count($index->rows($facts->viewNames(), $facts->observedNames(), $facts->metadata(...), $facts->policy(...)));
    }

    /** @param list<list<mixed>> $rows */
    private static function reader(array $rows): OwnerReader
    {
        $range = static function (string $section, int $first, int $count) use ($rows): iterable {
            self::assertSame('owners', $section);
            self::assertGreaterThan(0, $count);
            foreach (\array_slice($rows, $first - 1, $count) as $row) {
                yield RecordLine::encode($row);
            }
        };

        $session = self::createStub(ImageSessionInterface::class);
        $session->method('recordRange')->willReturnCallback($range);

        return new OwnerReader($session, RecordCursor::lines(...), 100_000, 10_000_000);
    }

    /** @param list<string> $names */
    private static function facts(array $names): AssignmentRead
    {
        $facts = self::createStub(AssignmentRead::class);
        $facts->method('observedNames')->willReturn($names);
        $facts->method('viewNames')->willReturn(['split', 'reverse']);
        $facts->method('metadata')->willReturnCallback(static fn(string $view): array => [
            'layers' => $view === 'split' ? ['unused', 'first', 'second'] : ['second', 'first'],
            'provisional' => $view === 'split',
        ]);
        $facts->method('policy')->willReturnCallback(static fn(string $view): array => [
            'allow' => $view === 'reverse' ? [] : [['source' => 'first', 'targets' => [
                ['allowCycle' => true, 'target' => 'second', 'relations' => ['new']],
                ['allowCycle' => true, 'target' => 'second', 'relations' => ['extends']],
                ['allowCycle' => false, 'target' => 'second', 'relations' => null],
                ['allowCycle' => true, 'target' => 'absent-instance', 'relations' => ['new']],
                ['allowCycle' => true, 'target' => 'unused', 'relations' => null],
            ]]],
        ]);

        return $facts;
    }

    /** @return AssignmentRow */
    private static function row(string $view, string $name, string|bool $owner): array
    {
        return [
            'viewName' => $view, 'observedName' => $name, 'edgeEndOnly' => false,
            'matches' => $owner === false ? [] : [[
                'layerName' => $owner === true ? 'first' : $owner, 'matchedCriteria' => [], 'ownsItsPatterns' => false,
            ]],
            'undecided' => $owner === true ? ['second'] : [],
            'shadowVerdicts' => [], 'established' => [], 'excluded' => [],
            'unansweredExcludes' => [], 'contenders' => [], 'chainStopsAt' => [],
        ];
    }

    private static function checkpoint(int $bytes): void {}
}
