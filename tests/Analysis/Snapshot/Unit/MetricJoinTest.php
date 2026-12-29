<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\ConsumerTargets;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\JoinPopulation;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\MarkedSources;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\SiteCounts;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\MetricJoin;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use RuntimeException;
use UnexpectedValueException;

#[CoversClass(MetricJoin::class)]
#[CoversClass(JoinPopulation::class)]
#[CoversClass(ConsumerTargets::class)]
#[CoversClass(MarkedSources::class)]
#[CoversClass(SiteCounts::class)]
final class MetricJoinTest extends TestCase
{
    private const string TARGET = "T\xFF";
    private const string OBSERVED = "t\xFF";
    private const array OWNERS = [
        'Source' => 'z', self::TARGET => 'b', 'Dup' => 'b', 'Peer' => 'b',
        'Other' => 'a', 'Maybe' => 'z', 'Free' => null, 'Unknown' => 'b', 'Zero' => 'b',
        'Iterator' => 'lib', 'Absent' => 'lib',
    ];
    private const array EDGES = [
        ['source', self::OBSERVED, 9], ['source', self::OBSERVED, 9],
        ['Maybe', self::TARGET, 8], ['source', 'DUP', 4, DependencyType::Docblock],
        ['Other', self::TARGET, 6], ['Peer', self::TARGET, 10],
        ['Maybe', 'Unknown', 2], ['Free', 'Maybe', 3],
        ['source', 'Closure', 4], ['source', 'Iterator', 5],
        ['source', 'Absent', 6], ['Free', 'Missing', 7],
        ['Source', self::TARGET, 1, DependencyType::Instanceof_],
        ['source', 'Peer', 2], ['Peer', 'Source', 3],
        ['source', 'Free', 8],
    ];

    #[Test]
    public function itCountsOtherOwnersOnceAndSeparatesZeroFromExcludedIncomingSites(): void
    {
        $join = new MetricJoin(self::loaded(), 'consumers', 'view', 1, self::checkpoint());
        $target = self::key(self::TARGET);
        $eligible = array_fill_keys([$target, self::key('Dup'), self::key('Unknown'), self::key('Zero'), self::key('Peer')], true);
        $answer = $join->summary($eligible, [self::key('dup') => true]);
        self::assertTrue($answer['provisional']);
        self::assertSame(16, $answer['total']);
        self::assertSame([
            'outside' => 0, 'unassigned' => 2, 'uncertain' => 2, 'external' => 2, 'unresolved' => 2,
            'duplicate' => 2, 'same' => 1, 'other' => 5,
        ], $answer['sites']);
        self::assertSame(['outside' => 0, 'unassigned' => 2, 'uncertain' => 2], $answer['endpoints']['source']);
        self::assertSame([
            'outside' => 2, 'unassigned' => 1, 'uncertain' => 1, 'external' => 2, 'unresolved' => 2, 'duplicate' => 2,
        ], $answer['endpoints']['target']);
        self::assertSame(2, $answer['positive']);
        self::assertSame(1, $answer['positiveWithExclusions']);
        self::assertSame(1, $answer['zero']);
        self::assertSame(2, $answer['unknown']);
        self::assertSame(1, $answer['missing']);
        self::assertSame(0, $join->countFor(self::key('Dup')));
        self::assertSame(0, $join->countFor(self::key('dup')));
        self::assertSame([
            'count' => 2, 'excludedSites' => 1, 'consumers' => ['items' => ['a'], 'total' => 2, 'omitted' => 1],
        ], $join->preview($target));
    }

    #[Test]
    public function itKeepsAllDirectionsBeforeFilteringAndIndexesExactSourcesInOccurrenceOrder(): void
    {
        $join = new MetricJoin(self::loaded(), 'marked', 'view', 3, self::checkpoint());
        $subject = self::key('source');
        $summary = $join->summary([$subject => true], [self::key('Peer') => true]);
        self::assertSame(['outside' => 2, 'unassigned' => 2, 'uncertain' => 2, 'marked' => 8, 'unmarked' => 2], $summary['sites']);
        self::assertSame(16, $summary['total']);
        self::assertSame(3, $summary['sources']);
        self::assertSame(1, $summary['eligibleSources']);
        self::assertSame(6, $summary['eligibleSites']);
        self::assertSame(1, $summary['missingSources']);
        self::assertSame(1, $summary['missingSites']);
        self::assertSame([
            'items' => [
                ['from' => 'a', 'to' => 'b', 'count' => 1],
                ['from' => 'b', 'to' => 'b', 'count' => 1],
                ['from' => 'z', 'to' => 'b', 'count' => 4],
            ],
            'total' => 4, 'omitted' => 1, 'singletons' => 2,
        ], $summary['directions']);
        self::assertSame(0, $join->countFor(self::key('Source')));
        self::assertSame(6, $join->countFor($subject));
        $preview = $join->preview($subject);
        self::assertSame(3, $preview['sites']['omitted']);
        $sites = $preview['sites']['items'];
        self::assertSame([0, 1, 3], array_column($sites, 'ordinal'));
        self::assertSame([9, 9, 4], array_column($sites, 'line'));
        self::assertSame([
            'ordinal' => 0, 'sourceDeclaration' => $subject, 'source' => 'Source',
            'target' => self::TARGET, 'observedTarget' => self::OBSERVED, 'status' => 'declared',
            'duplicate' => false, 'from' => 'z', 'to' => 'b', 'kind' => 'new', 'file' => 'source.php', 'line' => 9,
        ], $sites[0]);
        self::assertTrue($sites[2]['duplicate']);
        self::assertSame('docblock', $sites[2]['kind']);
        self::assertSame('DUP', $sites[2]['observedTarget']);
        self::assertSame($summary['directions'], $join->summary([], [])['directions']);
    }

    #[Test]
    public function itFollowsUnrestrictedMarksToExternalAndUnresolvedTargetsOnlyInsideTheView(): void
    {
        $join = new MetricJoin(self::loaded(), 'marked', 'view', 20, self::checkpoint());
        $items = $join->preview(self::key('source'))['sites']['items'];
        self::assertSame([0, 1, 3, 9, 10, 13], array_column($items, 'ordinal'));
        self::assertSame(['external', 'unresolved'], [$items[3]['status'], $items[4]['status']]);
        self::assertSame(['from' => 'z', 'to' => 'lib', 'count' => 2], $join->summary([], [])['directions']['items'][3]);
    }

    #[Test]
    public function itRefusesAMissingAssignmentEvenForAnIsolate(): void
    {
        $this->expectException(UnexpectedValueException::class);
        new MetricJoin(self::loaded('Zero'), 'marked', 'view', 1, self::checkpoint());
    }

    #[Test]
    public function itRejectsAnUnknownViewBeforeJoining(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MetricJoin(self::loaded(), 'consumers', 'VIEW', 1, self::checkpoint());
    }

    #[Test]
    public function itChargesPreviewExpansionToTheOriginalCheckpoint(): void
    {
        $budget = (object) ['available' => \PHP_INT_MAX];
        $checkpoint = static function (int $bytes) use ($budget): void {
            if ($bytes > $budget->available) {
                throw new RuntimeException('budget');
            }
        };
        $join = new MetricJoin(self::loaded(), 'marked', 'view', 2, $checkpoint);
        $budget->available = 0;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('budget');
        $join->preview(self::key('source'));
    }

    /** @return Closure(int):void */
    private static function checkpoint(): Closure
    {
        return static function (int $bytes): void {
            self::assertGreaterThanOrEqual(0, $bytes);
        };
    }

    private static function key(string $name): string
    {
        return self::path($name)->toCanonical();
    }

    private static function path(string $name): DeclarationPath
    {
        return DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString($name . '.php'), DeclarationOrdinal::fromRank(0));
    }

    private static function graph(): GraphObservation
    {
        $declarations = $edges = [];
        foreach (['Source', 'source', self::TARGET, 'Dup', 'dup', 'Peer', 'Other', 'Maybe', 'Free', 'Unknown', 'Zero'] as $name) {
            $declarations[] = ClassLikeDeclaration::of(self::path($name), ClassType::Class_, false, false);
        }
        foreach (self::EDGES as $row) {
            [$from, $to, $line] = $row;
            $path = self::path($from);
            $edges[] = Dependency::ofKind(
                $path,
                new LogicalClassPath(SymbolPath::fromClassFqn($to)),
                $row[3] ?? DependencyType::New_,
                new DependencyLocation($path->file, $line),
            );
        }
        $resolver = new UnplacedExternalClassSpelling();
        $input = (new DependencyGraphBuilder($resolver))->buildObserved($edges, $declarations)->input;
        self::assertNotNull($input);
        $graph = GraphObservation::capture($input, $resolver, 100000, 1000000);
        self::assertNotNull($graph);

        return $graph;
    }

    private static function loaded(?string $skip = null): LoadedSnapshot
    {
        $facts = self::createStub(AssignmentRead::class);
        $facts->method('viewNames')->willReturn(['view']);
        $facts->method('metadata')->willReturn(['provisional' => true]);
        $facts->method('observedNames')->willReturn(array_keys(self::OWNERS));
        $rows = [];
        foreach (self::OWNERS as $name => $owner) {
            if ($name !== $skip) {
                $rows[] = [
                    'viewName' => 'view', 'observedName' => $name, 'matches' => $owner === null ? [] : [['layerName' => $owner]],
                    'undecided' => $name === 'Maybe' ? ['z'] : [], 'contenders' => ['z'],
                ];
            }
        }
        $facts->method('assignments')->willReturn($rows);
        $mark = ['target' => 'b', 'allowCycle' => true];
        $facts->method('policy')->willReturn(['allow' => [
            ['source' => 'z', 'targets' => [
                $mark + ['relations' => ['new']], $mark + ['relations' => ['new', 'docblock']],
                ['target' => 'lib', 'allowCycle' => true, 'relations' => null],
            ]],
            ['source' => 'a', 'targets' => [$mark]],
            ['source' => 'b', 'targets' => [$mark, ['target' => 'z', 'allowCycle' => false]]],
        ]]);
        $digest = str_repeat('a', 64);
        $publication = new Publication($digest, $digest, $digest, Publication::newId(0, $digest, $digest), 0, HistoryCategory::Explicit, null);

        return new LoadedSnapshot($publication, [], [
            'outcomes' => [], 'measuredFiles' => [], 'roots' => [], 'analyzedFiles' => [], 'generatedExcludedFiles' => [],
            'excluded' => [], 'failures' => [], 'declarationLines' => [], 'reusable' => false, 'retries' => 0,
            'removedPaths' => [], 'inspectionFailures' => [], 'selection' => [], 'scope' => [],
        ], [false, false, null], new InstallEvidence(false, [], [], [], false), self::graph(), $facts);
    }
}
