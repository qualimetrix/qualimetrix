<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit;

use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup\FormulaGroup;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup\MetricNumber;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup\RankPopulation;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup\RecordedMeasurements;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup\SubjectDetails;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementCatalog;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementSubjects;
use Qualimetrix\Analysis\Snapshot\Format\RecordCursor;
use UnexpectedValueException;

#[CoversClass(FormulaGroup::class)]
#[CoversClass(MetricNumber::class)]
#[CoversClass(SubjectDetails::class)]
#[CoversClass(RankPopulation::class)]
#[CoversClass(RecordedMeasurements::class)]
#[CoversClass(MeasurementSubjects::class)]
#[CoversClass(RecordCursor::class)]
final class MetricLookupTest extends TestCase
{
    #[Test]
    public function itPreservesRecordedNumberCategoriesAndQuality(): void
    {
        self::assertSame('missing', MetricNumber::describe(null)['status']);
        foreach ([[\NAN, 'nan'], [\INF, 'positive-infinity'], [-\INF, 'negative-infinity']] as [$value, $status]) {
            self::assertSame(['value' => null, 'status' => $status, 'quality' => 'unknown'], MetricNumber::describe([$value, 0]));
        }
        self::assertSame(pack('E', -0.0), pack('E', MetricNumber::describe([-0.0, 0])['value']));
        self::assertSame(\PHP_INT_MAX, MetricNumber::describe([\PHP_INT_MAX, 0])['value']);
        self::assertSame('exact', MetricNumber::describe([0, 1])['quality']);
        self::assertSame('lower-bound', MetricNumber::describe([1, 2])['quality']);
        self::assertSame('saturated', MetricNumber::describe([1_000_000_000, 3])['quality']);
    }

    #[Test]
    #[TestWith([0, 0, 'D', false])]
    #[TestWith([1, 2, 'D', false])]
    #[TestWith([1, 2, 'C', true])]
    #[TestWith([2, 2, 'D', true])]
    #[TestWith([\PHP_INT_MAX, \PHP_INT_MAX, 'D', false])]
    public function itChecksBothGroupCountsAndSamplesOutsideThePreview(int $missing, int $empty, string $subject, bool $isPresent): void
    {
        $group = new FormulaGroup($missing, $empty, 1, static function (): void {});
        if ($missing > 0) {
            foreach (['A', 'B', 'C'] as $name) {
                $group->detail('sample', $name);
            }
        }
        $this->expectException(UnexpectedValueException::class);
        $group->check($subject, 4, $isPresent);
    }

    #[Test]
    public function itKeepsOneLogicalRowAndAllDeclarationCountsAcrossCaseVariants(): void
    {
        $checkpoint = static function (): void {};
        $subjects = new MeasurementSubjects($checkpoint, [
            'measuredFiles' => ['a.php' => true],
            'declarationLines' => ['declaration:class:A@a.php' => 1, 'declaration:class:a@a.php' => 2],
        ], null);
        $subjects->accept(1, 'class:A', 'logical', null, ['', 'A', null, null, null, null, null, null, false]);
        $catalog = new MeasurementCatalog($checkpoint, ['measuredFiles' => [], 'declarationLines' => []], null);
        $rank = new RankPopulation(1, 'logical', 1, $checkpoint, $catalog->value(...));
        $rank->subject(1, null, ['subject' => 'class:A', 'kind' => 'logical', 'file' => null, 'line' => null]);
        foreach ([1 => 'A', 2 => 'a'] as $line => $name) {
            $subject = 'declaration:class:' . $name . '@a.php';
            $subjects->accept($line + 1, $subject, 'class', 1, ['', $name, null, 'a.php', $line, 0, null, null, false]);
            $rank->subject($line + 1, 1, ['subject' => $subject, 'kind' => 'class', 'file' => 'a.php', 'line' => $line]);
        }
        $subjects->accept(4, 'file:a.php', 'file', null, [null, null, null, 'a.php', null, null, null, null, false]);
        $subjects->finish();
        $rows = $rank->rows();
        self::assertCount(1, $rows);
        self::assertSame('missing', $rows[0]['status']);
        self::assertSame(2, $rows[0]['declarations']['total']);
        self::assertSame(1, $rows[0]['declarations']['omitted']);
    }

    #[Test]
    public function itRejectsALogicalSpellingThatDisagreesWithTheJoinedGraph(): void
    {
        $subjects = new MeasurementSubjects(static function (): void {}, [
            'measuredFiles' => [], 'declarationLines' => [],
        ], null, ['a' => 'A']);
        $this->expectException(UnexpectedValueException::class);
        $subjects->accept(1, 'class:a', 'logical', null, ['', 'a', null, null, null, null, null, null, false]);
    }

    #[Test]
    public function itNeverSuggestsTruncatedOrUnsafeArguments(): void
    {
        $checkpoint = static function (): void {};
        $details = new SubjectDetails('Widget', 1, $checkpoint, static function (): void {
            self::fail('A short name must not select a bag.');
        });
        foreach ([str_repeat('a', 200), "control\n", "a'b", "a\xff", 'a%23'] as $index => $file) {
            $details->subject($index + 2, 1, [
                'subject' => 'declaration:class:App\Widget@' . $file . '.php', 'kind' => 'class', 'file' => $file, 'line' => 2,
            ]);
        }
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'declaration:class:App\Widget@a%23.php' (line 2)");
        $details->result(new RecordedMeasurements(1, $checkpoint));
    }

    #[Test]
    public function itClosesBothRetainedCursorsWhenAnIndexedDecoderFails(): void
    {
        $rows = static function (): Generator {
            yield 1;
            yield 2;
        };
        $subjects = $rows();
        $values = $rows();
        $unrelated = $rows();
        $failure = new UnexpectedValueException('Invalid indexed value.');
        try {
            RecordCursor::consume($subjects, static function () use ($values, $failure): void {
                RecordCursor::consume($values, static function () use ($failure): void {
                    throw $failure;
                });
            });
            self::fail('Expected decoder failure.');
        } catch (UnexpectedValueException $error) {
            self::assertSame($failure, $error);
        }
        self::assertFalse($subjects->valid());
        self::assertFalse($values->valid());
        self::assertTrue($unrelated->valid());
    }
}
