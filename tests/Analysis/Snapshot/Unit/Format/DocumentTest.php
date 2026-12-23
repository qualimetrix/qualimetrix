<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Format;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Format\Document;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Format\ScopeRecord;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use UnexpectedValueException;

#[CoversClass(Document::class)]
#[CoversClass(Publication::class)]
#[CoversClass(ScopeRecord::class)]
final class DocumentTest extends TestCase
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
        $writer = new Document();
        $first = $writer->line(['source', "\xff"]);
        $second = $writer->line(['graph', 1]);
        $last = $writer->finish($pin);
        self::assertEquals($pin, Publication::read($last, hash('sha256', $first . $second)));
        self::assertEquals($pin, Publication::read($last, null));
        $read = Document::records([Document::HEADER, substr($first, \strlen(Document::HEADER)), $second, $last]);
        self::assertSame([['source', "\xff"], ['graph', 1]], iterator_to_array($read));
        self::assertEquals($pin, $read->getReturn());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function damaged(): iterable
    {
        $writer = new Document();
        $header = Document::HEADER;
        $first = substr($writer->line(['source']), \strlen($header));
        $second = $writer->line(['graph']);
        $last = $writer->finish(self::pin());
        yield 'foreign schema' => [[str_replace('1', '2', $header), $first, $second, $last]];
        yield 'missing terminal' => [[$header, $first, $second]];
        yield 'reordered' => [[$header, $second, $first, $last]];
        yield 'missing record' => [[$header, $first, $last]];
        yield 'altered pin' => [[$header, $first, $second, str_replace('before', 'after', $last)]];
        yield 'truncated' => [[$header, $first, $second, substr($last, 0, -2)]];
        yield 'duplicate terminal' => [[$header, $first, $second, $last, $last]];
        yield 'trailing blank' => [[$header, $first, $second, $last, "\n"]];
    }

    /** @param list<string> $lines */
    #[Test]
    #[DataProvider('damaged')]
    public function itRefusesDamagedDocuments(array $lines): void
    {
        $this->expectException(UnexpectedValueException::class);
        iterator_to_array(Document::records($lines));
    }
}
