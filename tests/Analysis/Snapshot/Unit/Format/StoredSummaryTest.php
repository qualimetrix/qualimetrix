<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Format;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Format\RecordLine;
use Qualimetrix\Analysis\Snapshot\Format\SnapshotSummary;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use UnexpectedValueException;

#[CoversClass(SnapshotSummary::class)]
final class StoredSummaryTest extends TestCase
{
    #[Test]
    public function itAnswersFromTheSummaryAlone(): void
    {
        $summary = $this->read();
        self::assertFalse($summary['complete']);
        self::assertSame(['api'], $summary['views']);
        self::assertSame([['parse', "src/\xff.php"]], $summary['failures']);
    }

    #[Test]
    #[TestWith([0, 1, 'other'])]
    #[TestWith([0, 8, -1])]
    #[TestWith([0, 9, 21])]
    #[TestWith([0, 10, '1'])]
    #[TestWith([0, 11, 0])]
    #[TestWith([1, 1, ''])]
    #[TestWith([1, 1, 'Bad name'])]
    #[TestWith([1, 1, 'api.main'])]
    #[TestWith([2, 1, 'unknown'])]
    #[TestWith([2, 2, '/tmp/outside'])]
    #[TestWith([2, 2, '../outside'])]
    #[TestWith([2, 2, 'src/../file'])]
    #[TestWith([2, 2, "path\0name"])]
    public function itRefusesDamagedFields(int $row, int $column, int|string $value): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->read($row, $column, $value);
    }

    /** @return array<string,mixed> */
    private function read(?int $row = null, int $column = 0, int|string $value = ''): array
    {
        $scope = hash('sha256', 'scope');
        $publication = new Publication(hash('sha256', 'project'), $scope, hash('sha256', 'build'), Publication::newId(0, $scope, 'inputs'), 0, HistoryCategory::Explicit, null);
        $rows = [
            ['summary', $publication->id, $publication->project, $scope, $publication->build, 0, 'Explicit', null, 2, 2, 1, 1],
            ['view', 'api'],
            ['failure', 'parse', "src/\xff.php"],
        ];
        if ($row !== null) {
            $rows[$row][$column] = $value;
        }
        $session = $this->createMock(ImageSessionInterface::class);
        $session->expects(self::once())->method('records')->with('summary')->willReturn(array_map(static fn(array $fields): string => RecordLine::encode(array_values($fields)), $rows));
        $session->expects(self::never())->method('measurements');
        $session->expects(self::never())->method('verify');

        return SnapshotSummary::read($session, $publication, new InstallLimits(20, 1000, 100));
    }
}
