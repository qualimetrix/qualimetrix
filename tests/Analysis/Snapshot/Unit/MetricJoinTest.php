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
use Qualimetrix\Analysis\Snapshot\Query\Graph\QuestionNames;
use Qualimetrix\Analysis\Snapshot\Query\MetricOwners;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\ConsumerTargets;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\JoinPopulation;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\MarkedSources;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\SiteCounts;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\MetricJoin;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\MetricRanking;
use Qualimetrix\Analysis\Snapshot\Query\Metrics\RankCriteria;
use Qualimetrix\Analysis\Snapshot\Query\Views\ViewQuery;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use RuntimeException;
use UnexpectedValueException;

/**
 * @phpstan-import-type AssignmentRow from AssignmentRead
 * @phpstan-import-type JoinInput from JoinPopulation
 */
#[CoversClass(MetricJoin::class)]
#[CoversClass(MetricOwners::class)]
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
    public function itSeparatesNonfiniteAndMissingValuesInBothJoins(): void
    {
        $rows = [];
        foreach (['source' => 'nan', 'Peer' => 'missing', 'Other' => 'positive-infinity'] as $name => $status) {
            $rows[] = ['subject' => self::key($name), 'value' => null, 'status' => $status, 'quality' => 'unknown'];
        }
        foreach (['consumers', 'marked'] as $mode) {
            $join = new MetricJoin(self::input(), $mode, 'view', 3, self::checkpoint());
            $criteria = RankCriteria::read(['key' => 'metric', 'level' => 'class', $mode => 'view']);
            $answer = (new MetricRanking($criteria, 3, self::checkpoint(), $join))->answer($rows);
            self::assertSame(1, $answer['totals']['missing']);
            self::assertSame(2, $answer['totals']['nonfinite']);
            self::assertSame(1, $answer['join'][$mode === 'marked' ? 'missingSources' : 'missing']);
            self::assertSame(2, $answer['join'][$mode === 'marked' ? 'nonfiniteSources' : 'nonfinite']);
            if ($mode === 'marked') {
                self::assertSame(1, $answer['join']['missingSites']);
                self::assertSame(7, $answer['join']['nonfiniteSites']);
            }
        }
    }

    #[Test]
    public function itDoesNotTreatAnUnassignedCallerAsAPossibleLayer(): void
    {
        $input = self::input();
        $input['dependencies'] = [$input['dependencies'][7]];
        $join = new MetricJoin($input, 'consumers', 'view', 1, self::checkpoint());
        $answer = $join->summary([self::key('Maybe') => true], []);
        self::assertSame(1, $answer['sites']['unassigned']);
        self::assertSame(1, $answer['zero']);
        self::assertSame(0, $answer['unknown']);
    }

    #[Test]
    public function itRanksConsumerBreadthBeforeMetricValueAndLimit(): void
    {
        $input = self::input();
        $input['marks'] = null;
        $join = new MetricJoin($input, 'consumers', 'view', 1, self::checkpoint());
        $criteria = RankCriteria::read(['key' => 'metric', 'level' => 'class', 'consumers' => 'view']);
        $finite = ['status' => 'finite', 'quality' => 'exact'];
        $answer = (new MetricRanking($criteria, 1, self::checkpoint(), $join))->answer([
            ['subject' => self::key('Peer'), 'value' => 100] + $finite,
            ['subject' => self::key(self::TARGET), 'value' => 1] + $finite,
        ]);
        self::assertSame(2, $answer['rows']['total']);
        self::assertSame([self::key(self::TARGET)], array_column($answer['rows']['items'], 'subject'));
    }

    #[Test]
    public function itCountsOtherOwnersOnceAndSeparatesZeroFromExcludedIncomingSites(): void
    {
        $input = self::input();
        $input['marks'] = null;
        $join = new MetricJoin($input, 'consumers', 'view', 1, self::checkpoint());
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
    public function itRanksMarkedSourcesByMetricRegardlessOfSiteCount(): void
    {
        $join = new MetricJoin(self::input(), 'marked', 'view', 1, self::checkpoint());
        $criteria = RankCriteria::read(['key' => 'metric', 'level' => 'class', 'marked' => 'view']);
        $finite = ['status' => 'finite', 'quality' => 'exact'];
        $answer = (new MetricRanking($criteria, 1, self::checkpoint(), $join))->answer([
            ['subject' => self::key('source'), 'value' => 1] + $finite,
            ['subject' => self::key('Peer'), 'value' => 100] + $finite,
        ]);
        self::assertSame(2, $answer['rows']['total']);
        self::assertSame([self::key('Peer')], array_column($answer['rows']['items'], 'subject'));
    }

    #[Test]
    public function itKeepsAllDirectionsBeforeFilteringAndIndexesExactSourcesInOccurrenceOrder(): void
    {
        $join = new MetricJoin(self::input(), 'marked', 'view', 3, self::checkpoint());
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
        $join = new MetricJoin(self::input(), 'marked', 'view', 20, self::checkpoint());
        $items = $join->preview(self::key('source'))['sites']['items'];
        self::assertSame([0, 1, 3, 9, 10, 13], array_column($items, 'ordinal'));
        self::assertSame(['external', 'unresolved'], [$items[3]['status'], $items[4]['status']]);
        self::assertSame(['from' => 'z', 'to' => 'lib', 'count' => 2], $join->summary([], [])['directions']['items'][3]);
    }

    #[Test]
    public function itRefusesAMissingAssignmentEvenForAnIsolate(): void
    {
        $this->expectException(UnexpectedValueException::class);
        new MetricJoin(self::input('Zero'), 'marked', 'view', 1, self::checkpoint());
    }

    #[Test]
    public function itUsesTheSameCertaintyAsGraphGroupingEvenForASingleContender(): void
    {
        $facts = self::createStub(AssignmentRead::class);
        $facts->method('assignments')->willReturnCallback(static fn() => self::assignments());
        $facts->method('metadata')->willReturn([
            'hasDeclaredEntries' => true, 'emptyTemplates' => [], 'absorbedBindings' => [],
            'layers' => ['a', 'b', 'z', 'lib'], 'provisional' => true,
        ]);
        $groups = iterator_to_array((new ViewQuery())->groupings($facts, 'view'));
        self::assertSame(['groups' => ['z'], 'uncertain' => true, 'provisional' => true], $groups['Maybe']);
        $owners = MetricOwners::collect($facts, 'view', self::checkpoint());
        self::assertSame(array_keys($groups), array_keys($owners));
        foreach ($groups as $name => $membership) {
            self::assertSame($membership['uncertain'] ? true : ($membership['groups'][0] ?? false), $owners[$name]);
        }
    }

    #[Test]
    public function itRejectsADuplicateAssignmentFromAStream(): void
    {
        $facts = self::createStub(AssignmentRead::class);
        $facts->method('assignments')->willReturn([...self::assignments(), ...self::assignments()]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Duplicate view assignment.');
        MetricOwners::collect($facts, 'view', self::checkpoint());
    }

    #[Test]
    public function itRejectsAnAssignmentOutsideTheObservedUniverse(): void
    {
        $input = self::input();
        array_pop($input['observedNames']);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Unexpected view assignment.');
        new MetricJoin($input, 'marked', 'view', 1, self::checkpoint());
    }

    #[Test]
    public function itRequiresAMarkPredicateForMarkedDirections(): void
    {
        $input = self::input();
        $input['marks'] = null;
        $this->expectException(InvalidArgumentException::class);
        new MetricJoin($input, 'marked', 'view', 1, self::checkpoint());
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
        $join = new MetricJoin(self::input(), 'marked', 'view', 2, $checkpoint);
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

    /** @return iterable<AssignmentRow> */
    private static function assignments(?string $skip = null): iterable
    {
        foreach (self::OWNERS as $name => $owner) {
            if ($name !== $skip) {
                $matches = $owner === null ? [] : [['layerName' => $owner, 'matchedCriteria' => [], 'ownsItsPatterns' => true]];
                $undecided = $name === 'Maybe' ? ['z'] : [];
                yield [
                    'viewName' => 'view',
                    'observedName' => $name,
                    'edgeEndOnly' => $name === 'Iterator',
                    'matches' => $matches,
                    'established' => $undecided === [] ? $matches : [],
                    'shadowVerdicts' => [],
                    'excluded' => [],
                    'undecided' => $undecided,
                    'unansweredExcludes' => $undecided,
                    'contenders' => $undecided,
                    'chainStopsAt' => [],
                ];
            }
        }
    }

    /** @return JoinInput */
    private static function input(?string $skip = null): array
    {
        $graph = self::graph();
        $facts = self::createStub(AssignmentRead::class);
        $facts->method('assignments')->willReturn(self::assignments($skip));

        return [
            'dependencies' => $graph->input->dependencies,
            'declarations' => $graph->input->declarations,
            'names' => new QuestionNames($graph->input->canonicalByFold, $graph->statusByFold, 50),
            'observedNames' => array_keys(self::OWNERS),
            'owners' => MetricOwners::collect($facts, 'view', self::checkpoint()),
            'provisional' => true,
            'marks' => static fn(string $from, string $to, string $kind): bool => match ([$from, $to]) {
                ['z', 'b'] => \in_array($kind, ['new', 'docblock'], true),
                ['z', 'lib'], ['a', 'b'], ['b', 'b'] => true,
                default => false,
            },
        ];
    }
}
