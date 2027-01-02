<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface as Discovery;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallObservationInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\CurrentSnapshot;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Analysis\Snapshot\Query\MetricQuestions;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\MetricRanking;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\RankCriteria;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\RankPopulation;

#[CoversClass(MetricRanking::class)]
#[CoversClass(RankCriteria::class)]
#[CoversClass(RankPopulation::class)]
#[CoversClass(MetricQuestions::class)]
#[CoversClass(CurrentSnapshot::class)]
final class MetricRankingTest extends TestCase
{
    #[Test]
    #[TestWith(['level', 'callable'])]
    #[TestWith(['key', ''])]
    #[TestWith(['minimum', '1e1000'])]
    #[TestWith(['consumers', ''])]
    #[TestWith(['marked', 'default'])]
    #[TestWith(['level', 'method'])]
    public function itRefusesIncompatibleCriteriaBeforeOpeningTheImage(string $field, string $value): void
    {
        $files = $this->createMock(ProjectFilesInterface::class);
        $files->expects(self::never())->method('hold');
        $files->expects(self::never())->method('holdForQuery');
        $current = new CurrentSnapshot(
            self::createStub(Discovery::class),
            self::createStub(InstallObservationInterface::class),
            self::createStub(AssignmentRecordsInterface::class),
        );
        $options = [$field => $value];
        $criteria = [
            'key' => $options['key'] ?? 'complexity.wmc',
            'level' => $options['level'] ?? 'class',
            'minimum' => $options['minimum'] ?? null,
            'consumers' => $options['consumers'] ?? 'default',
            'marked' => $options['marked'] ?? null,
        ];
        $this->expectException(InvalidArgumentException::class);
        $current->metricRank($files, 'invalid', 'build', new InstallLimits(100, 1000, 100), $criteria, 1);
    }

    #[Test]
    public function itCountsQualityBeforeFilteringAndOrdersBeforeTruncation(): void
    {
        $criteria = RankCriteria::read(['key' => 'metric', 'level' => 'class', 'minimum' => '9007199254740992']);
        $rank = new MetricRanking($criteria, 2, static function (int $bytes): void {
            self::assertGreaterThanOrEqual(0, $bytes);
        }, null);
        $answer = $rank->answer([
            self::row('B', 9007199254740992.0),
            self::row('A', 9007199254740992),
            self::row('Z', 9007199254740993),
            self::row('C', 0),
            self::row('D', 1, 'lower-bound'),
            self::row('E', 1_000_000_000, 'saturated'),
            self::row('F', 1, 'exact'),
            self::row('G', null, 'unknown', 'missing'),
            self::row('H', null, 'unknown', 'nan'),
        ]);
        self::assertSame(['Z', 'A'], array_column($answer['rows']['items'], 'subject'));
        self::assertSame(1, $answer['rows']['omitted']);
        $totals = $answer['totals'];
        self::assertSame(9, $totals['population']);
        self::assertSame(1, $totals['missing']);
        self::assertSame(1, $totals['nonfinite']);
        self::assertSame(7, $totals['finite']);
        self::assertSame(3, $totals['eligible']);
        self::assertSame(4, $totals['quality']['unknown']);
        self::assertSame(3, $totals['eligibleQuality']['unknown']);
        self::assertSame(3, $totals['inconclusive']);
        self::assertSame(['unknown' => 1, 'lower-bound' => 1, 'saturated' => 1], $totals['inconclusiveQuality']);
    }

    /** @return array<string,mixed> */
    private static function row(string $subject, int|float|null $value, string $quality = 'unknown', string $status = 'finite'): array
    {
        return compact('subject', 'value', 'quality', 'status');
    }
}
