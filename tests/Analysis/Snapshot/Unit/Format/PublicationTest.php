<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Format;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Format\ScopeRecord;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use UnexpectedValueException;

#[CoversClass(Publication::class)]
#[CoversClass(ScopeRecord::class)]
final class PublicationTest extends TestCase
{
    private static function pin(): Publication
    {
        $scope = hash('sha256', 'scope');

        return new Publication(
            hash('sha256', 'project'),
            $scope,
            hash('sha256', 'build'),
            Publication::newId(0, $scope, hash('sha256', 'roster')),
            0,
            HistoryCategory::Pin,
            'before',
        );
    }

    #[Test]
    public function itChecksEachSelectorAndIncludesItsPositionInTheScope(): void
    {
        $scope = ['config', ['/src', '/lib'], ['tmp'], [], [], 'Exclude', 'Include', false];
        $key = ScopeRecord::key($scope);
        $scope[1] = array_reverse($scope[1]);
        self::assertNotSame($key, ScopeRecord::key($scope));
        $scope[2][] = 42;
        $this->expectException(UnexpectedValueException::class);
        ScopeRecord::key($scope);
    }

    #[Test]
    public function itKeepsIdenticalRunsDistinctWithinOneMinute(): void
    {
        $first = self::pin();
        $next = self::pin();
        self::assertStringStartsWith('1970-01-01T00-00Z-', $first->id);
        self::assertSame(substr($first->id, 0, -32), substr($next->id, 0, -32));
        self::assertNotSame($first->suffix(), $next->suffix());
        self::assertLessThanOrEqual(255, \strlen(\PHP_INT_MAX . '-' . $first->suffix()));
    }

    #[Test]
    public function itBindsTheExactRecordSequenceAndThePinToTheTerminal(): void
    {
        $pin = self::pin();
        $digest = hash('sha256', 'image');
        $terminal = $pin->terminal($digest);
        self::assertEquals($pin, Publication::read($terminal, $digest));
        self::assertEquals($pin, Publication::read($terminal, null));
        $this->expectException(UnexpectedValueException::class);
        Publication::read(str_replace('before', 'after', $terminal), $digest);
    }
}
