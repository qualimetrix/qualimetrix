<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use ArrayIterator;
use ArrayObject;
use Closure;
use Exception;
use LogicException;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleExecutionIdentity;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\ExternalAnswerUnavailable;
use Qualimetrix\Analysis\Policy\Architecture\EntryPoint\EntryCriteria;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ImplicitStringability;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names\AnalysedDeclarations;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\ExpansionWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\KnownTypes;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\NamedType;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Pattern\PatternEvaluationFailed;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentBinding;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentDigest;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentDirections;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentView;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\DetachedAssignments;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\EntryAssignments;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\AssignmentInput;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\AssignmentStream;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\ContextRecords;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\DirectionRecords;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\InstanceRecords;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\LayerRecords;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\RequiredRootRecords;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\StoredAssignments;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;
use ReflectionMethod;
use RuntimeException;
use Throwable;
use UnexpectedValueException;
use WeakReference;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(AssignmentBinding::class)]
#[CoversClass(AssignmentDigest::class)]
#[CoversClass(AssignmentDirections::class)]
#[CoversClass(DirectionRecords::class)]
#[CoversClass(AssignmentStream::class)]
#[CoversClass(AssignmentView::class)]
#[CoversClass(AssignmentWork::class)]
#[CoversClass(ClassContextFactory::class)]
#[CoversClass(KnownTypes::class)]
#[CoversClass(MembershipWork::class)]
#[CoversClass(CapturePattern::class)]
#[CoversClass(DetachedAssignments::class)]
#[CoversClass(EntryAssignments::class)]
final class AssignmentCaptureTest extends TestCase
{
    private const array DISABLED = ['prepared' => false, 'queried' => false, 'paths' => null];

    #[Test]
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function itKeepsDeclaredEntryAnswersIndependentOfThePhysicalWalk(bool $prepared, bool $views): void
    {
        $source = self::source();
        $policy = new ArchitecturePolicy(install: $source);
        $section = $views ? ['layers' => [['name' => 'app', 'patterns' => ['App\**']]]] : [];
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section + [
            'entry_points' => [
                ['suffix' => ['Page', 'Page'], 'match' => 'all', 'exclude' => ['suffix' => 'AdminPage']],
                ['extends' => 'Lib\Unknown'],
            ],
            'max_reach_work' => 1,
        ])));
        $graph = self::graph(['App\Page' => [['Lib\Base', DependencyType::Extends]], 'App\AdminPage' => []]);
        $scope = new ProjectScopeJudgement();
        $paths = array_map(SymbolPath::fromClassFqn(...), ['App\Page', 'App\AdminPage']);
        [$binding, $schedule] = $prepared ? self::prepared($policy, $graph, $paths, $scope) : [$policy->reset(), self::DISABLED];
        $expected = ['App\AdminPage' => '00', 'App\Page' => '1?'];
        if ($prepared) {
            $active = $policy->getPreparedConfiguration();
            self::assertNotNull($active);
            self::assertNotNull($active->classes);
            self::assertSame($expected, EntryCriteria::live($active->classes, $active->entryPoints, new ReachWork(1000)));
        }
        $facts = $policy->captureAssignments($binding, $graph, $source, $scope, $schedule, 10000, 1000000);
        self::assertNotNull($facts);
        $restored = self::roundTrip($facts);
        self::assertSame(1, $restored->maxReachWork());
        self::assertSame($expected, $restored->entryOutcomes());
        self::assertSame(['Page', 'Page'], $restored->entryCriteria()[0]['membership']['suffix']);
        self::assertSame(['AdminPage'], $restored->entryCriteria()[0]['exclude']['suffix'] ?? null);
        self::assertSame(['Lib\Unknown'], $restored->entryCriteria()[1]['membership']['extends']);
        self::assertNotNull($restored->context('App\Page'));
        self::assertSame($views, $restored->context('Lib\Base') !== null);
        self::assertSame($views ? ['default'] : [], $restored->viewNames());
        $questions = $prepared && $views ? array_map(static fn(SymbolPath $path): string => $path->toCanonical(), $paths) : null;
        $walk = [$prepared, $prepared, $questions];
        $restored->verifyGraph($graph, $source, $walk, 10000, 1000000);
        $stream = new AssignmentStream();
        $observed = [];
        $observe = static function (array $row) use (&$observed): void {
            $observed[] = $row;
        };
        $rows = iterator_to_array($stream->encode($facts, $observe), false);
        self::assertSame(iterator_to_array($facts->assignments()), $observed);
        $observed = [];
        $stream->decode($rows, 10000, 1000000, self::checkpoint(...), $observe);
        self::assertSame(iterator_to_array($facts->assignments()), $observed);
        $observed = [];
        $stored = $stream->hydrate(static fn(): array => $rows, $graph, $walk, 10000, 1000000, self::checkpoint(...), $observe);
        self::assertSame($expected, $stored->entryOutcomes());
        self::assertSame($restored->entryCriteria(), $stored->entryCriteria());
        self::assertSame($restored->maxReachWork(), $stored->maxReachWork());
        self::assertSame(iterator_to_array($facts->assignments()), iterator_to_array($stored->assignments()));
        self::assertSame(iterator_to_array($facts->assignments()), $observed);
        $candidate = $stream->verifyCandidate($stream->encode($facts), $facts, $walk, 10000, 1000000);
        $candidate->verifyGraph($graph, $source, $walk, 10000, 1000000);
        self::assertTrue($restored->equivalentTo($candidate));
    }

    #[Test]
    public function itChecksOrderedEntryEvidenceAndViewBansBeforeExposure(): void
    {
        $source = self::source();
        $policy = new ArchitecturePolicy(install: $source);
        $bans = [
            ['name' => 'first', 'from' => 'app', 'to' => 'other', 'via' => 'any'],
            ['name' => 'second', 'from' => 'app-{m}', 'to' => 'other-{m}', 'via' => 'unassigned'],
        ];
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'app', 'patterns' => ['App\**']], ['name' => 'other', 'patterns' => ['Other\**']]],
            'forbid_reach' => $bans,
            'entry_points' => [['suffix' => 'Page'], ['patterns' => 'Other\**']],
        ])));
        $graph = self::graph(['App\Page' => [], 'Other\Item' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        self::assertSame($bans, self::roundTrip($facts)->policy('default')['forbidReach']);
        $codec = new AssignmentStream();
        $rows = iterator_to_array($codec->encode($facts), false);
        $positions = array_flip(array_column($rows, 0));
        foreach ([
            ['assignments', 4, 0], ['assignments', 3, 1], ['entryPoint', 1, 0],
            ['entryClass', 1, 'App\Page'], ['entryOutcomes', 1, 1], ['entryOutcomes', 2, '10'],
            ['entryOutcomes', 2, '0?'], ['entryOutcomes', 2, '0x'], ['entryOutcomes', 2, '0'],
            ['forbidReach', 1, 0], ['forbidReach', 2, 'first'], ['forbidReach', 2, 'Invalid'],
            ['forbidReach', 3, 'absent'], ['forbidReach', 4, 'absent'], ['forbidReach', 4, 'other-{x}'],
            ['forbidReach', 5, 'all'],
        ] as [$tag, $field, $value]) {
            $damaged = $rows;
            $damaged[$positions[$tag]] = array_values(array_replace($rows[$positions[$tag]], [$field => $value]));
            self::refused($damaged);
            if ($tag === 'entryOutcomes' && \in_array($value, ['10', '0?'], true)) {
                self::assertSame($value, self::stored($damaged, $graph)->entryOutcomes()['Other\Item']);
            } else {
                self::invalidRead($damaged, $graph);
            }
        }
        $first = array_search(['value', 'Page'], $rows, true);
        self::assertIsInt($first);
        foreach (['Item', '{name}', 'App\Page'] as $suffix) {
            $damaged = $rows;
            $damaged[$first] = ['value', $suffix];
            self::refused($damaged);
        }
        foreach ([['assignments', 4, 1], ['forbidReach', 5, 'any'], ['value', 1, 'age']] as [$tag, $field, $value]) {
            $changed = $rows;
            $changed[$tag === 'value' ? $first : $positions[$tag]][$field] = $value;
            self::assertFalse($facts->equivalentTo($codec->decode($changed, 10000, 100000)));
        }
    }

    #[Test]
    public function itChecksRootPolicyBeforeHydrationReplayAndPublication(): void
    {
        $source = self::source();
        $policy = new ArchitecturePolicy(install: $source);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'app', 'suffix' => 'Page'],
                ['name' => 'lib', 'suffix' => 'Base'],
                ['name' => 'web-{m}', 'patterns' => ['Web\{m}\**']],
            ],
            'required_roots' => ['src/' => ['lib', 'app'], 'app' => ['app']],
            'required_root_exceptions' => ['src/B.php' => 'generated', 'src/A.php' => 'legacy'],
        ])));
        $graph = self::graph(['App\Page' => [], 'Web\Admin\Index' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertInstanceOf(DetachedAssignments::class, $facts);
        $codec = new AssignmentStream();
        $rows = iterator_to_array($codec->encode($facts), false);
        foreach ([self::roundTrip($facts), self::stored($rows, $graph), $codec->verifyCandidate($rows, $facts, [false, false, null], 10000, 100000)] as $read) {
            self::assertSame(['app' => ['app'], 'src' => ['app', 'lib']], $read->policy('default')['requiredRoots']);
            self::assertSame(['src/A.php' => 'legacy', 'src/B.php' => 'generated'], $read->policy('default')['requiredRootExceptions']);
        }
        $positions = array_flip(array_column($rows, 0));
        $header = $positions['view'];
        $root = $positions['requiredRoot'];
        $file = $positions['requiredRootException'];
        $legacy = $rows;
        $legacy[$header] = \array_slice($legacy[$header], 0, 10);
        array_splice($legacy, $root - 2, 7);
        self::refused($legacy);
        self::invalidRead($legacy, $graph);
        self::rejectCandidate($legacy, $facts);
        foreach ([
            [$header, 10, 1], [$header, 11, 3], [$header, 10, '2'], [$header, 11, -1],
            [$root, 1, 'app'], [$root, 1, 'a'], [$root, 1, 'src/'], [$root, 1, 'src/../other'],
            [$root, 1, 'vendor'], [$root, 2, 0], [$root, 2, 1], [$root, 2, \PHP_INT_MAX],
            [$root + 2, 1, 'app'], [$root + 2, 1, 'absent'], [$root + 2, 1, 'web-{m}'], [$root + 2, 1, 'web-Admin'],
            [$file, 1, 'src/A.php'], [$file, 1, 'src/0.php'], [$file, 1, 'src/B.txt'], [$file, 1, 'src/vendor/B.php'],
            [$file, 1, 'src2/B.php'], [$file, 1, 'src//B.php'], [$file, 2, false], [$file, 2, "\u{A0} "],
            [$file, 2, "generated\0legacy"],
        ] as [$index, $field, $value]) {
            $damaged = $rows;
            $damaged[$index] = array_values(array_replace($rows[$index], [$field => $value]));
            self::refused($damaged);
            self::invalidRead($damaged, $graph);
            self::rejectCandidate($damaged, $facts);
        }
        foreach ([[$root - 1, 1, 'lib'], [$file, 2, 'new reason']] as [$index, $field, $value]) {
            $changed = $rows;
            $changed[$index] = array_values(array_replace($rows[$index], [$field => $value]));
            $other = $codec->decode($changed, 10000, 100000);
            self::assertSame(iterator_to_array($facts->assignments()), iterator_to_array($other->assignments()));
            self::assertFalse($facts->equivalentTo($other));
            $digest = new AssignmentDigest();
            foreach ($changed as $row) {
                $digest->record($row);
            }
            self::assertFalse($facts->admits($digest->seal([false, false, null])));
            self::rejectCandidate($changed, $facts);
        }
    }

    #[Test]
    public function itChecksOrderedDirectionsAgainstTheExactGrantAndOriginalRootBoundary(): void
    {
        $source = self::source();
        $policy = new ArchitecturePolicy(install: $source);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'app-a', 'suffix' => 'Page'],
                ['name' => 'api-b', 'suffix' => 'Base'],
                ['name' => 'web-{m}', 'patterns' => ['Web\{m}\**']],
            ],
            'required_roots' => ['src/' => ['app-a'], 'app' => ['app-a'], 'lib' => ['api-b']],
            'allow' => [
                'app-a' => ['web-Admin', ['target' => 'api-b', 'relations' => ['docblock']], 'other-*'],
                'app-{m}' => ['api-{m}'],
            ],
            'require_use' => [
                'directions' => [
                    ['from' => 'app-a', 'to' => 'web-Admin', 'roots' => ['src']],
                    ['from' => 'app-a', 'to' => 'api-b', 'roots' => ['src/', 'app']],
                ],
                'reserves' => [['from' => 'app-a', 'to' => 'api-b', 'category' => 'directions', 'reason' => 'later']],
            ],
        ])));
        // The literal template grant survives even when no such instance was expanded.
        $graph = self::graph(['App\Page' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertInstanceOf(DetachedAssignments::class, $facts);
        $codec = new AssignmentStream();
        $rows = iterator_to_array($codec->encode($facts), false);
        foreach ([self::roundTrip($facts), self::stored($rows, $graph), $codec->verifyCandidate($rows, $facts, [false, false, null], 10000, 100000)] as $read) {
            self::assertSame([
                ['from' => 'app-a', 'to' => 'web-Admin', 'roots' => ['src']],
                ['from' => 'app-a', 'to' => 'api-b', 'roots' => ['app', 'src'], 'reserve' => 'later'],
            ], $read->policy('default')['directionUses']);
        }
        $positions = array_flip(array_column($rows, 0));
        $header = $positions['view'];
        $last = $positions['directionUse'];
        $capture = $positions['target'];
        self::assertSame(['directionUse', 1, 'app-a', 'api-b', 2, 'later'], $rows[$last]);
        self::assertSame('api-{m}', $rows[$capture][1]);
        self::assertSame('other-*', $rows[$capture - 2][1]);
        foreach ([
            [$header, 12, 0], [$header, 12, '2'], [$header, 12, -1], [$header, 12, \PHP_INT_MAX],
            [$last, 1, 0], [$last, 1, '1'], [$last, 2, 'web-Admin'], [$last, 2, 'app-*'],
            [$last, 3, 'app-a'], [$last, 3, 'web-Admin'], [$last, 3, 'web-Other'], [$last, 3, 'other-b'],
            [$last, 3, "api-b\n"], [$last, 3, 'api-{m}'], [$last, 4, 0], [$last, 4, 1], [$last, 4, \PHP_INT_MAX],
            [$last, 5, false], [$last, 5, ''], [$last, 5, "\u{00a0}"], [$last, 5, "a\0b"], [$last, 5, "\xff"],
            [$last + 1, 1, 'src'], [$last + 1, 1, 'lib'], [$last + 1, 1, 'app/'], [$last + 2, 1, 'missing'],
            [$capture, 2, true], [$capture - 2, 1, 'api-*'], [$capture - 2, 1, 'api-b'],
        ] as [$index, $field, $value]) {
            $damaged = $rows;
            $damaged[$index] = array_values(array_replace($rows[$index], [$field => $value]));
            self::refused($damaged);
            self::invalidRead($damaged, $graph);
            self::rejectCandidate($damaged, $facts);
        }
        $legacy = $rows;
        array_pop($legacy[$header]);
        array_splice($legacy, $last - 2, 5);
        $reversed = $rows;
        [$reversed[$last + 1], $reversed[$last + 2]] = [$rows[$last + 2], $rows[$last + 1]];
        foreach ([$legacy, $reversed] as $damaged) {
            self::refused($damaged);
            self::invalidRead($damaged, $graph);
            self::rejectCandidate($damaged, $facts);
        }
        foreach (['changed', null] as $reason) {
            $changed = $rows;
            $changed[$last] = array_values(array_replace($rows[$last], [5 => $reason]));
            $other = $codec->decode($changed, 10000, 100000);
            self::assertSame(iterator_to_array($facts->assignments()), iterator_to_array($other->assignments()));
            self::assertFalse($facts->equivalentTo($other));
            $digest = new AssignmentDigest();
            foreach ($changed as $row) {
                $digest->record($row);
            }
            self::assertFalse($facts->admits($digest->seal([false, false, null])));
            self::rejectCandidate($changed, $facts);
        }
    }

    #[Test]
    public function itChargesTheCrossProductOfPatternsAndDirectionsBeforeMatching(): void
    {
        $section = [
            'layers' => [['name' => 'app', 'suffix' => 'Page'], ['name' => 'web-{m}', 'patterns' => ['Web\{m}\**']]],
            'required_roots' => ['src' => ['app']],
        ];
        foreach (range(1, 24) as $index) {
            $section['allow']['app'][] = 'web-' . $index;
            $section['require_use']['directions'][] = ['from' => 'app', 'to' => 'web-' . $index, 'roots' => ['src']];
        }
        foreach (range(1, 16) as $index) {
            $section['allow']['app'][] = 'other-' . $index . '*';
        }
        $view = (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section))->views->get('default');
        $project = static function (int $entries, int $bytes) use ($view): int {
            $work = new AssignmentWork($entries, $bytes);
            $directions = new AssignmentDirections($work->reserve(...), $work->bytes(...), new MembershipWork($work));

            return \count($directions->project($view->declarations, $view->policy()));
        };
        // Even before charging the rest of the projection, every pattern must
        // pay one dispatch per pair and the minimum fixed compilation allowance.
        foreach ([[24 * 16, 1_000_000], [1_000_000, 24 * 16 * 32]] as [$entries, $bytes]) {
            try {
                $project($entries, $bytes);
                self::fail('The cross product was not charged.');
            } catch (AssignmentLimit $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        self::assertSame(24, $project(1_000_000, 1_000_000));
    }

    #[Test]
    public function itReservesThePeakForSortingRootLayersJustAfterPackedArrayGrowth(): void
    {
        $width = 65_537;
        $entries = [];
        for ($i = 0; $i < $width; ++$i) {
            $entries[\sprintf('layer-%05d', $i)] = true;
        }
        $rows = static function () use ($entries): iterable {
            yield ['requiredRoot', 'src', \count($entries)];
            foreach ($entries as $name => $_) {
                yield ['value', $name];
            }
        };
        $refusal = new RuntimeException('Insufficient memory for the sort.');
        $work = new AssignmentWork(100_000, 2_000_000, static function (int $upcoming) use ($refusal): void {
            // Enough for the packed copy alone, below the measured 7.36 MB sorting peak.
            if ($upcoming > 7_000_000) {
                throw $refusal;
            }
        });
        $input = new AssignmentInput($rows(), new AssignmentWork(100_000, 2_000_000));
        self::assertSame(array_keys($entries), RequiredRootRecords::decode($input, $entries, 1, 0)->roots['src']);
        $this->expectExceptionObject($refusal);
        RequiredRootRecords::decode(new AssignmentInput($rows(), $work), $entries, 1, 0);
    }

    #[Test]
    #[TestWith(['empty-roots'])]
    #[TestWith(['empty-directions'])]
    #[TestWith(['alternatives'])]
    #[TestWith(['clauses'])]
    #[TestWith(['patterns'])]
    #[TestWith(['views'])]
    #[TestWith(['template'])]
    #[TestWith(['empty-template'])]
    #[TestWith(['empty-static'])]
    #[TestWith(['empty-bans'])]
    #[TestWith(['empty-clauses'])]
    #[TestWith(['empty-project'])]
    #[TestWith(['overlap'])]
    #[TestWith(['permissions'])]
    #[TestWith(['instances'])]
    #[TestWith(['encapsulation'])]
    public function itRestoresEntryRecordsAtTheSmallestSuccessfulCaptureLimits(string $case): void
    {
        $page = new MembershipSpec(suffix: array_fill(0, 200, 'Page'));
        $patterns = array_fill(0, 80, 'App\**');
        $clauses = match ($case) {
            'alternatives', 'overlap', 'permissions' => [$page],
            'empty-project' => [],
            'clauses', 'empty-clauses' => array_fill(0, 100, new MembershipSpec(suffix: ['Page'], exclude: new ExcludeSpec(suffix: ['Test']))),
            default => [new MembershipSpec(patterns: $patterns, exclude: new ExcludeSpec(patterns: $patterns))],
        };
        $layers = match ($case) {
            'empty-directions' => [['name' => 'app', 'suffix' => 'Page'], ['name' => 'web-{m}', 'patterns' => ['Web\{m}\**']]],
            'encapsulation' => [[
                'name' => 'app-{m}', 'patterns' => ['App\{m}\**'], 'exposes' => ['App\{m}\Page'], 'encapsulation' => 'signature',
            ]],
            'overlap' => array_map(static fn(int $i): array => ['name' => 'layer-' . $i, 'suffix' => 'Page'], range(1, 12)),
            'instances' => [['name' => 'app-{m}', 'patterns' => array_map(static fn(int $i): string => 'App\{m}\C' . $i, range(1, 40))]],
            'permissions', 'empty-roots' => [['name' => 'app', 'suffix' => 'Page']],
            'views', 'empty-bans' => [['name' => 'app', 'patterns' => ['App\**']]],
            'template' => [['name' => 'app-{m}', 'patterns' => ['App\{m}\**']]],
            'empty-template' => [[
                'name' => 'app-{m}', 'patterns' => ['App\{m}\**'], 'exclude' => ['patterns' => ['App\{m}\Test']],
                'exposes' => array_fill(0, 50, 'App\{m}\Api'),
            ]],
            'empty-static' => [['name' => 'app', 'suffix' => $page->suffix]],
            default => [],
        };
        $section = $layers === [] ? [] : ['layers' => $layers];
        if ($case === 'empty-directions') {
            $section['required_roots'] = ['src' => ['app']];
            foreach (range(1, 30) as $index) {
                $section['allow']['app'][] = 'web-' . $index;
                $section['allow']['app'][] = 'other-' . $index . '*';
                $section['require_use']['directions'][] = ['from' => 'app', 'to' => 'web-' . $index, 'roots' => ['src']];
            }
        }
        if ($case === 'empty-roots') {
            foreach (range(1, 100) as $index) {
                $section['required_roots']['src/' . $index] = ['app'];
                $section['required_root_exceptions']["src/$index/nested/A.php"] = str_repeat('reason', 30);
            }
        }
        if ($case === 'permissions') {
            $section['allow'] = ['app' => array_map(static fn(int $i): string => 'domain-' . $i . '*', range(1, 200))];
        }
        if ($case === 'empty-bans') {
            foreach (range(1, 100) as $index) {
                $section['forbid_reach'][] = ['name' => 'ban-' . $index, 'from' => 'app', 'to' => 'app', 'via' => 'any'];
            }
        }
        $views = (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section))->views->all();
        $binding = AssignmentBinding::forReference(new ViewSet($views, entryPoints: $clauses));
        $graph = self::graph(str_starts_with($case, 'empty-') ? [] : [
            'App\Web\Page' => [['Lib\Base', DependencyType::Extends], ['Lib\Extra', DependencyType::Docblock]],
        ]);
        if ($case === 'overlap') {
            $graph = self::graph(array_fill_keys(array_map(static fn(int $i): string => 'C' . $i . 'Page', range(1, 12)), []));
        }
        if ($case === 'instances') {
            $graph = self::graph(array_fill_keys(array_map(static fn(int $i): string => 'App\M' . $i . '\C1', range(1, 5)), []));
        }
        $args = [$graph, self::source(), new ProjectScopeJudgement(), self::DISABLED];
        $stream = new AssignmentStream();
        foreach ([0, 1] as $dimension) {
            $limits = [1000000, 1000000];
            $low = 0;
            $high = $limits[$dimension];
            while ($low + 1 < $high) {
                $limits[$dimension] = intdiv($low + $high, 2);
                if ($binding->capture(...$args, ...$limits) === null) {
                    $low = $limits[$dimension];
                } else {
                    $high = $limits[$dimension];
                }
            }
            $limits[$dimension] = $high;
            $facts = $binding->capture(...$args, ...$limits);
            self::assertNotNull($facts);
            self::assertTrue($facts->equivalentTo($stream->decode($stream->encode($facts), ...$limits)));
            $candidate = $stream->verifyCandidate($stream->encode($facts), $facts, [false, false, null], ...$limits);
            $candidate->verifyGraph($graph, self::source(), [false, false, null], ...$limits);
            $rows = iterator_to_array($stream->encode($facts), false);
            $stored = $stream->hydrate(static fn(): array => $rows, $graph, [false, false, null], $limits[0], $limits[1], self::checkpoint(...));
            self::assertSame(iterator_to_array($facts->assignments()), iterator_to_array($stored->assignments()));
        }
    }

    #[Test]
    public function itChargesEveryEntryAlternativeBeforeShortCircuiting(): void
    {
        $graph = self::graph(['App\Page' => [], 'App\Other' => []]);
        $binding = AssignmentBinding::forReference(new ViewSet([], entryPoints: [
            new MembershipSpec(suffix: array_fill(0, 200, 'Page'), exclude: new ExcludeSpec(extends: array_fill(0, 200, 'Lib\Base'))),
        ]));
        $args = [$graph, self::source(), new ProjectScopeJudgement(), self::DISABLED];
        self::assertNull($binding->capture(...$args, maxEntries: 2000, maxBytes: 1000000));
        self::assertNull($binding->capture(...$args, maxEntries: 10000, maxBytes: 3000));
        $facts = $binding->capture(...$args, maxEntries: 10000, maxBytes: 1000000);
        self::assertNotNull($facts);
        self::roundTrip($facts);
        self::refused(iterator_to_array((new AssignmentStream())->encode($facts), false), 2000, 1000000);
    }

    #[Test]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function itVerifiesTheSameAssignmentsWithOnlyGraphFacts(bool $prepared, bool $views): void
    {
        $source = self::source();
        $policy = self::policy($source, $views ? [
            ['name' => 'module-{m}', 'patterns' => ['App\{m}\**'], 'exclude' => ['extends' => ['Lib\Absent']]],
        ] : []);
        $edges = AdjacencyGraphBuilder::typed(['App\Sales\Item' => [['Lib\Base', DependencyType::Extends]]])->getAllDependencies();
        $declaration = ClassLikeDeclaration::of($edges[0]->source, ClassType::Class_, false, false);
        $spelling = new UnplacedExternalClassSpelling();
        $build = (new DependencyGraphBuilder($spelling))->buildObserved(array_values($edges), [$declaration]);
        self::assertNotNull($build->input);
        $observation = GraphObservation::capture($build->input, $spelling, 10000, 100000);
        self::assertNotNull($observation);
        $scope = new ProjectScopeJudgement();
        $path = $declaration->logical->symbolPath;
        [$binding, $schedule] = $prepared
            ? self::prepared($policy, $build->graph, [$path], $scope)
            : [$policy->reset(), self::DISABLED];
        $captured = $policy->captureAssignments($binding, $build->graph, $source, $scope, $schedule, 10000, 100000);
        self::assertNotNull($captured);
        $restored = self::roundTrip($captured);
        $questions = [$prepared, $prepared, $prepared && $views ? [$path->toCanonical()] : null];
        $full = new class implements ExternalSupertypeSourceInterface {
            /** @var list<string> */
            public array $reads = [];

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                $this->reads[] = $fqcn;

                return ExternalSupertypes::notPlaced();
            }
        };
        $projected = clone $full;
        $candidate = clone $full;
        $restored->verifyGraph($observation->graph(), $full, $questions, 10000, 100000);
        $restored->verifyGraph($observation->facts(), $projected, $questions, 10000, 100000);
        self::assertSame($full->reads, $projected->reads);
        $stream = new AssignmentStream();
        $verified = $stream->verifyCandidate($stream->encode($captured), $captured, $questions, 10000, 100000);
        $verified->verifyGraph($observation->facts(), $candidate, $questions, 10000, 100000);
        self::assertSame($full->reads, $candidate->reads);
        self::assertSame($prepared && $views, \in_array('Lib\Absent', $projected->reads, true));

        try {
            $restored->verifyGraph($observation->facts(), $projected, $questions, 0, 100000);
            self::fail('Replay must decline an exhausted assignment budget.');
        } catch (UnexpectedValueException $error) {
            self::assertSame('Assignment replay failed.', $error->getMessage());
            self::assertInstanceOf(AssignmentLimit::class, $error->getPrevious());
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRestoresAllAnswersWithoutTheBindingOrReader(bool $hasViews): void
    {
        $source = self::source();
        $policy = new ArchitecturePolicy(install: $source);
        $section = $hasViews ? ['views' => [
            'modules' => [
                'coverage' => 'warn',
                'layers' => [
                    ['name' => 'module-{m}', 'patterns' => ['App\{m}\**'], 'exclude' => ['extends' => ['Lib\Absent']], 'exposes' => ['App\{m}\Api']],
                    ['name' => 'empty-{m}', 'patterns' => ['Other\{m}\**'], 'exposes' => []],
                    ['name' => 'fallback', 'patterns' => ['**']],
                ],
                'allow' => [
                    'module-{m}' => [['target' => 'fallback', 'relations' => ['extends']]],
                    'unused-*' => ['fallback'],
                    'missing-{m}' => ['module-{m}'],
                ],
            ],
            'detail' => [
                'refines' => 'modules', 'acyclic' => false,
                'layers' => [
                    ['name' => 'items', 'suffix' => ['Item', 'Item'], 'exposes' => []],
                    ['name' => 'later', 'pending' => true, 'patterns' => ['Other']],
                    ['name' => 'all', 'patterns' => ['**']],
                ],
                'allow' => ['items' => ['all']],
            ],
        ]] : [];
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section)));
        $graph = self::graph(['App\Zed\Item' => [['Lib\Base', DependencyType::Extends]], 'App\Alpha\Item' => [], "Raw\\\xFF" => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 100000, 1000000);
        self::assertNotNull($facts);
        $policy->reset();
        unset($source, $policy, $graph);
        $restored = self::roundTrip($facts);
        $this->expectException(OutOfBoundsException::class);
        $restored->metadata('missing');
    }

    private static function roundTrip(AssignmentEvidence $facts): AssignmentEvidence
    {
        $records = iterator_to_array((new AssignmentStream())->encode($facts));
        $restored = (new AssignmentStream())->decode((static function () use ($records): iterable {
            yield from $records;
        })(), 100000, 1000000);
        self::assertTrue($facts->equivalentTo($restored));
        self::assertSame($records, iterator_to_array((new AssignmentStream())->encode($restored)));
        self::assertSame(iterator_to_array($facts->assignments()), iterator_to_array($restored->assignments()));
        foreach ($facts->observedNames() as $name) {
            self::assertSame($facts->context($name), $restored->context($name));
            foreach ($facts->viewNames() as $view) {
                foreach ($facts->definitions($view) as $index => $layer) {
                    self::assertSame($facts->explain($name, $view, $index), $restored->explain($name, $view, $index));
                }
            }
        }

        return $restored;
    }

    private static function checkpoint(int $bytes): void {}

    #[Test]
    public function itAcceptsOnlyContiguousFullEntryChunksAndTheExactTail(): void
    {
        $width = EntryAssignments::CHUNK_BYTES;
        $prefix = [['entryClass', 'App\A'], ['entryOutcomes', 0, str_repeat('?', $width)]];
        foreach ([[$width, '10'], [0, '10'], [$width + 1, '10'], [$width, '1'], [$width, '100'], [$width, '1x']] as [$offset, $tail]) {
            $input = new AssignmentInput([...$prefix, ['entryOutcomes', $offset, $tail]], new AssignmentWork(10, 100000));
            try {
                $outcomes = StoredAssignments::outcomes($input, 'App\A', $width + 2);
                self::assertSame([$width, '10'], [$offset, $tail]);
                self::assertSame($prefix[1][2] . '10', $outcomes);
                $input->finish();
            } catch (UnexpectedValueException) {
                self::assertNotSame([$width, '10'], [$offset, $tail]);
            }
        }
    }

    /** @param list<list<mixed>> $rows */
    private static function stored(array $rows, DependencyGraphInterface $graph): AssignmentRead
    {
        return (new AssignmentStream())->hydrate(static fn(): array => $rows, $graph, [false, false, null], 1000000, 10000000, self::checkpoint(...));
    }

    /** @param list<list<mixed>> $rows */
    private static function invalidRead(array $rows, DependencyGraphInterface $graph): void
    {
        try {
            self::stored($rows, $graph);
            self::fail('Hydration accepted invalid local evidence.');
        } catch (UnexpectedValueException $error) {
            self::assertNotEmpty($error->getMessage());
        }
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['1'])]
    public function itUnwindsOnlyTheFailedCursorWhileItsTraceSurvives(string $ignore): void
    {
        $source = self::source();
        $policy = self::policy($source, [['name' => 'app', 'patterns' => ['App']]]);
        $graph = self::graph(['App\A' => [], 'App\B' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        $codec = new AssignmentStream();
        $rows = iterator_to_array($codec->encode($facts), false);
        $last = array_flip(array_column($rows, 0))['assignment'];
        $state = new class {
            public int $active = 0;
            public int $opened = 0;
            public ?Throwable $abort = null;
        };
        $factory = static function () use ($rows, $last, $state): iterable {
            $id = ++$state->opened;
            ++$state->active;
            try {
                foreach ($rows as $offset => $row) {
                    yield $id === 3 && $offset === $last ? ['assignment', 'missing', 'default', false] : $row;
                }
            } catch (UnexpectedValueException $failure) {
                $state->abort = $failure;
                throw new LogicException('Cleanup failed.');
            } finally {
                --$state->active;
            }
        };
        $old = ini_set('zend.exception_ignore_args', $ignore);
        self::assertNotFalse($old);
        try {
            $stored = $codec->hydrate($factory, $graph, [false, false, null], 10000, 100000, self::checkpoint(...));
            $weak = WeakReference::create($graph);
            unset($graph);
            self::assertNull($weak->get());
            self::assertSame(0, $state->active);
            foreach ($stored->assignments() as $row) {
                self::assertSame(1, $state->active);
                try {
                    iterator_count($stored->assignments());
                    self::fail('A corrupt second row must be rejected during iteration.');
                } catch (UnexpectedValueException $held) {
                    self::assertSame($held, $state->abort);
                    self::assertSame(1, $state->active);
                }
                break;
            }
            self::assertSame(0, $state->active);
            self::assertSame(iterator_to_array($facts->assignments()), iterator_to_array($stored->assignments()));
            self::assertSame(4, $state->opened);
        } finally {
            ini_set('zend.exception_ignore_args', $old);
        }
    }

    #[Test]
    public function itChecksAllExpandedExposureListsAgainstTheOriginalAllowanceBeforeProjection(): void
    {
        $source = self::source();
        $graph = self::graph(array_fill_keys(['App\A\Page', 'App\B\Page', 'App\C\Page', 'App\D\Page'], []));
        $codec = new AssignmentStream();
        $refusal = new RuntimeException('Definition projection denied.');
        foreach ([1, 257] as $width) {
            $policy = self::policy($source, [[
                'name' => 'app-{m}', 'patterns' => ['App\{m}\**'], 'exposes' => array_fill(0, $width, 'App\{m}\Api'),
            ]]);
            $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000000, 100000000);
            self::assertNotNull($facts);
            $rows = iterator_to_array($codec->encode($facts), false);
            $limit = \PHP_INT_MAX;
            $checkpoint = static function (int $upcoming) use (&$limit, $refusal): void {
                if ($upcoming > $limit) {
                    throw $refusal;
                }
            };
            $stored = $codec->hydrate(static fn(): array => $rows, $graph, [false, false, null], 10000000, 100000000, $checkpoint);
            $limit = 32000; // Enough for four headers or one wide list, but not four packed lists.
            if ($width === 1) {
                self::assertSame($facts->definitions('default'), $stored->definitions('default'));
                continue;
            }
            $caught = null;
            try {
                $stored->definitions('default');
            } catch (RuntimeException $error) {
                $caught = $error;
            }
            self::assertSame($refusal, $caught, 'The combined exposure lists must be admitted together.');
            $limit = \PHP_INT_MAX;
            self::assertSame($facts->definitions('default'), $stored->definitions('default'));
        }
    }

    #[Test]
    public function itStreamsStoredAnswersEvenWhenReplayingAWideFinalTemplateWouldDisagree(): void
    {
        $source = self::source();
        $layers = [];
        $edges = [];
        for ($i = 0; $i < 100; ++$i) {
            $layers[] = ['name' => 'other-' . $i, 'patterns' => ['Other\Module' . $i]];
            $edges['App\Module' . $i . '\Page'] = [];
        }
        $layers[] = ['name' => 'app-{m}', 'patterns' => ['App\{m}\**']];
        $policy = self::policy($source, $layers);
        $graph = self::graph($edges);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000000, 100000000);
        self::assertNotNull($facts);
        $codec = new AssignmentStream();
        $rows = iterator_to_array($codec->encode($facts), false);
        $template = array_search(['value', 'App\{m}\**'], $rows, true);
        self::assertIsInt($template);
        $rows[$template] = ['value', 'Changed\{m}\**'];
        $last = array_flip(array_column($rows, 0))['assignment'];
        $rows = \array_slice($rows, 0, $last + 1);
        $stored = $codec->hydrate(static fn(): array => $rows, $graph, [false, false, null], 10000000, 100000000, self::checkpoint(...));
        self::assertCount(200, $stored->definitions('default'));
        foreach ([1, 2] as $pass) {
            $answers = iterator_to_array($stored->assignments());
            self::assertCount(100, $answers);
            self::assertSame([], $answers[99]['matches'] ?? null);
        }
        $this->expectException(UnexpectedValueException::class);
        $codec->decode($rows, 10000000, 100000000);
    }

    #[Test]
    public function itRequiresOnlyTheFilteredUniverseAndAllOfItsAssignments(): void
    {
        $source = self::source();
        $policy = self::policy($source, [['name' => 'builtin', 'patterns' => ['Exception'], 'exposes' => ['Exception']]]);
        $edges = AdjacencyGraphBuilder::typed(['App\A' => [['Closure', DependencyType::TypeHint], ['exception', DependencyType::Extends]]])->getAllDependencies();
        $declaration = ClassLikeDeclaration::of($edges[0]->source, ClassType::Class_, false, false);
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build(array_values($edges), [$declaration])->graph;
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        $rows = iterator_to_array((new AssignmentStream())->encode($facts), false);
        $stored = self::stored($rows, $graph);
        self::assertSame(['App\A', 'exception'], $stored->observedNames());
        self::assertSame('Exception', $stored->context('exception')['fqn'] ?? null);
        $answers = iterator_to_array($stored->assignments());
        self::assertSame([], $answers[0]['matches'] ?? null);
        self::assertTrue($answers[1]['edgeEndOnly']);
        self::assertTrue($stored->exposed($answers[1]['observedName'], 'default', 0));
        $last = array_flip(array_column($rows, 0))['assignment'];
        self::invalidRead(\array_slice($rows, 0, $last), $graph);
        self::invalidRead([...$rows, $rows[$last]], $graph);
        self::invalidRead($rows, self::graph(['App\A' => []]));
        $this->expectException(UnexpectedValueException::class);
        (new AssignmentStream())->hydrate(static fn(): array => $rows, $graph, [true, false, []], 10000, 100000, self::checkpoint(...));
    }

    #[Test]
    public function itReadsExpansionWithoutWitnessesAndIndependentlyChecksTheAddedFields(): void
    {
        $source = self::source();
        $policy = self::policy($source, [
            ['name' => 'zed', 'suffix' => ['Zed']],
            ['name' => 'alpha', 'suffix' => ['Alpha']],
            ['name' => 'module-{m}', 'patterns' => ['App\{m}\{n}\**'], 'match' => 'all',
                'exclude' => ['patterns' => ['App\{m}\{n}\Hidden'], 'extends' => ['Lib\Absent']],
                'exposes' => ['App\{m}\{n}\Order'], 'encapsulation' => 'signature'],
            ['name' => 'empty-{m}', 'patterns' => ['Other\{m}\**']],
            ['name' => 'orders', 'suffix' => 'Order', 'exposes' => []],
            ['name' => 'fallback', 'patterns' => ['**']],
        ]);
        $graph = self::graph([
            'App\Shared\A\Alpha' => [], 'App\Shared\Z\Zed' => [],
            'App\Sales\Domain\Order' => [['Lib\Base', DependencyType::Extends]],
            'App\Sales\Domain\Hidden' => [],
        ]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 100000, 1000000);
        self::assertNotNull($facts);
        $codec = new AssignmentStream();
        $rows = iterator_to_array($codec->encode($facts), false);
        $stored = self::stored($rows, $graph);
        self::assertNotInstanceOf(AssignmentEvidence::class, $stored);
        $candidate = $codec->verifyCandidate($rows, $facts, [false, false, null], 10000, 100000);
        self::assertTrue($candidate->equivalentTo($codec->decode($rows, 10000, 100000)));
        self::assertSame($facts->viewNames(), $stored->viewNames());
        self::assertSame($facts->policy('default'), $stored->policy('default'));
        self::assertSame($facts->metadata('default'), $stored->metadata('default'));
        self::assertSame(['alpha', 'zed'], $stored->metadata('default')['absorbedBindings'][0]['takenBy']);
        self::assertTrue($stored->metadata('default')['provisional']);
        self::assertSame($facts->definitions('default'), $stored->definitions('default'));
        self::assertSame(iterator_to_array($facts->assignments()), iterator_to_array($stored->assignments()));
        foreach ($stored->observedNames() as $name) {
            self::assertSame($facts->context($name), $stored->context($name));
            foreach ($stored->definitions('default') as $index => $layer) {
                $why = $facts->explain($name, 'default', $index);
                self::assertSame($why, $stored->explain($name, 'default', $index));
                self::assertSame($why['exposed'], $stored->exposed($name, 'default', $index));
                self::assertSame($why['exposed'], $facts->exposed($name, 'default', $index));
            }
        }
        $positions = array_flip(array_column($rows, 0));
        $binding = $positions['binding'];
        $instance = $positions['instance'];
        foreach ([$instance + 2, $instance + 3, $binding, $binding + 1] as $at) {
            $missing = $extra = $changed = $rows;
            array_splice($missing, $at, 1);
            array_splice($extra, $at, 0, [$rows[$at]]);
            $changed[$at] = array_values(array_replace($rows[$at], [1 => 'Other']));
            foreach ([$missing, $extra, $changed] as $bad) {
                self::refused($bad);
                self::rejectCandidate($bad, $facts);
            }
        }
        $reversed = $rows;
        [$reversed[$binding + 1], $reversed[$binding + 2]] = [$rows[$binding + 2], $rows[$binding + 1]];
        self::refused($reversed);
        self::rejectCandidate($reversed, $facts);
        self::assertSame(['zed', 'alpha'], self::stored($reversed, $graph)->metadata('default')['absorbedBindings'][0]['takenBy']);
        foreach ([
            ['binding', 1, 'absent'], ['binding', 3, 0], ['shadow', 1, 'absent'], ['shadow', 3, 'bad'],
            ['established', 1, 'absent'], ['matches', 2, 1], ['criterion', 1, 'bad'], ['criterion', 2, 'missing'],
            ['unansweredExcludes', 1, 'fallback'], ['contenders', 1, 'zed'], ['undecided', 1, 'fallback'],
            ['excluded', 1, 'fallback'], ['chainStopsAt', 1, 'absent'], ['assignment', 3, false],
        ] as [$tag, $field, $value]) {
            $bad = $rows;
            $bad[$positions[$tag]] = array_values(array_replace($rows[$positions[$tag]], [$field => $value]));
            self::invalidRead($bad, $graph);
        }
        foreach (['alpha', 'fallback', 'missing'] as $owner) {
            $bad = $rows;
            $bad[$binding + 2] = ['value', $owner];
            self::invalidRead($bad, $graph);
        }
    }

    #[Test]
    public function itChecksTheCurrentMemoryAllowanceOnEachTraversal(): void
    {
        $source = self::source();
        $policy = self::policy($source, [['name' => 'app', 'patterns' => ['App']]]);
        $graph = self::graph(['App\A' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        $codec = new AssignmentStream();
        $rows = iterator_to_array($codec->encode($facts), false);
        $allowance = new class {
            public bool $denied = false;
        };
        $failure = new RuntimeException('No allowance.');
        $checkpoint = static function (int $bytes) use ($allowance, $failure): void {
            if ($allowance->denied && $bytes > 0) {
                throw $failure;
            }
        };
        $stored = $codec->hydrate(static fn(): array => $rows, $graph, [false, false, null], 10000, 100000, $checkpoint);
        self::assertSame(1, iterator_count($stored->assignments()));
        $allowance->denied = true;
        $this->expectExceptionObject($failure);
        iterator_count($stored->assignments());
    }

    #[Test]
    #[TestWith([ExpansionWork::class, 'binding'])]
    #[TestWith([InstanceRecords::class, 'instances'])]
    #[TestWith([ImplicitStringability::class, 'checkStatusGrowth'])]
    public function itChecksGrowthInsideTemplateAndDeclarationWalks(string $owner, string $method): void
    {
        $source = self::source();
        $pattern = 'App\\{v0}\\{v1}\\{v2}\\{v3}\\{v4}\\{v5}\\{v6}\\{v7}\\{v8}';
        $policy = self::policy($source, [['name' => 'module-{v0}', 'patterns' => [$pattern], 'match' => 'all']]);
        $edges = [];
        $count = $owner === ImplicitStringability::class ? 9 : 1;
        for ($i = 0; $i < $count; ++$i) {
            $edges['App\\Item' . $i . '\\A\\B\\C\\D\\E\\F\\G\\H'] = [];
        }
        $graph = self::graph($edges);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 100000, 10000000);
        self::assertNotNull($facts);
        $codec = new AssignmentStream();
        $rows = iterator_to_array($codec->encode($facts), false);
        $failure = new RuntimeException('Pending allocation denied.');
        $checkpoint = static function (int $bytes) use ($failure, $owner, $method): void {
            if ($bytes > 0) {
                foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                    if (($frame['class'] ?? null) === $owner && $frame['function'] === $method) {
                        throw $failure;
                    }
                }
            }
        };
        $this->expectExceptionObject($failure);
        $restored = $codec->decode($rows, 100000, 10000000, $checkpoint);
        $restored->verifyGraph($graph, $source, [false, false, null], 100000, 10000000, $checkpoint);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itChecksTheActualSubsetAtItsOwnDoublingBoundary(bool $edge): void
    {
        $rows = [];
        for ($i = 0; $i < 34; ++$i) {
            $name = 'Item' . $i;
            $end = $i === 0 ? !$edge : $edge;
            $rows[] = ['observed', $name, $end];
            if (!$end) {
                $rows[] = ['context', $name, true, true, 0, 0, 0, 0, 0, 0];
            }
        }
        $records = new ArrayIterator($rows);
        $refusal = new RuntimeException('Subset growth denied.');
        $work = new AssignmentWork(10000, 100000, static function (int $bytes) use ($records, $edge, $refusal): void {
            if (!$records->valid() && $bytes >= 32 * ($edge ? 80 : 32)) {
                throw $refusal;
            }
        });
        try {
            ContextRecords::observed(new AssignmentInput($records, $work), 34, 0, 1);
            self::fail('The last subset insertion was not checked.');
        } catch (RuntimeException $error) {
            self::assertSame($refusal, $error);
        }
        [$contexts, $ends, $declarations] = ContextRecords::observed(new AssignmentInput($rows, new AssignmentWork(10000, 100000)), 34, 0, 1);
        self::assertCount(34, $contexts);
        self::assertCount(33, $edge ? $ends : $declarations);
    }

    #[Test]
    public function itAdmitsAllTemplateVariablesBeforeConstructingAnUninstantiatedDefinition(): void
    {
        $rows = [
            ['entry', 'module-{v0}', true, null, false, null, 'default'],
            ['criteria', 'all', 256, 0, 0, 0, 0, 0],
        ];
        for ($i = 0; $i < 256; ++$i) {
            $rows[] = ['value', 'App\{v' . $i . '}\**'];
        }
        $refusal = new RuntimeException('Template index denied.');
        $work = new AssignmentWork(10000, 1000000, static function (int $bytes) use ($refusal): void {
            if ($bytes >= 256 * 160) {
                throw $refusal;
            }
        });
        try {
            LayerRecords::decode(new AssignmentInput($rows, $work));
            self::fail('The constructor ran without checking its combined variable index.');
        } catch (RuntimeException $error) {
            self::assertSame($refusal, $error);
        }
        [, $template] = LayerRecords::decode(new AssignmentInput($rows, new AssignmentWork(10000, 1000000)));
        self::assertInstanceOf(TemplateLayerDefinition::class, $template);
        self::assertCount(256, $template->variables);

        $source = self::source();
        $policy = self::policy($source, [[
            'name' => $template->nameTemplate, 'patterns' => $template->membership->patterns, 'match' => 'all',
        ]]);
        $facts = $policy->captureAssignments($policy->reset(), self::graph([]), $source, new ProjectScopeJudgement(), self::DISABLED, 100000, 10000000);
        self::assertNotNull($facts);
        $codec = new AssignmentStream();
        $records = iterator_to_array($codec->encode($facts), false);
        foreach ([false, true] as $candidate) {
            $failure = null;
            try {
                if ($candidate) {
                    $codec->verifyCandidate($records, $facts, [false, false, null], 100000, 10000000, $work->checkpoint);
                } else {
                    $codec->decode($records, 100000, 10000000, $work->checkpoint);
                }
            } catch (RuntimeException $error) {
                $failure = $error;
            }
            self::assertSame($refusal, $failure);
        }
        self::assertTrue($facts->equivalentTo($codec->decode($records, 100000, 10000000)));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itChecksTheImageBudgetDuringExpansionAndThroughTheLastContext(bool $candidate): void
    {
        $source = self::source();
        $policy = self::policy($source, [['name' => 'module-{m}', 'patterns' => ['App\{m}\**']]]);
        $graph = self::graph(['App\A\Base' => [], 'App\B\Item' => [['App\A\Base', DependencyType::Extends]]]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        $codec = new AssignmentStream();
        $schedule = [false, false, null];
        $rows = iterator_to_array($codec->encode($facts), false);
        $input = new ArrayIterator($rows);
        $restore = static function (Closure $checkpoint) use ($candidate, $codec, $input, $facts, $schedule): AssignmentEvidence {
            $input->rewind();
            return $candidate
                ? $codec->verifyCandidate($input, $facts, $schedule, 10000, 100000, $checkpoint)
                : $codec->decode($input, 10000, 100000, $checkpoint);
        };
        $refusal = new RuntimeException('Image memory exhausted.');
        try {
            $restore(static function (int $bytes) use ($input, $refusal): void {
                // The input has advanced past the expansion count, but the
                // instance record has not been charged or consumed yet.
                if (($input->current()[0] ?? null) === 'instance' && $bytes > 0) {
                    throw $refusal;
                }
            });
            self::fail('Expansion did not check its allocation.');
        } catch (RuntimeException $error) {
            self::assertSame($refusal, $error);
        }

        $log = new ArrayObject();
        $checkpoint = $log->append(...);
        $weak = WeakReference::create($checkpoint);
        $restored = $restore($checkpoint);
        self::assertTrue($facts->equivalentTo($restored));
        $log->exchangeArray([]);
        $restored->verifyGraph($graph, $source, $schedule, 10000, 100000, $checkpoint);
        unset($checkpoint);
        self::assertNull($weak->get());
        $checks = $log->getArrayCopy();
        self::assertNotEmpty($checks);
        self::assertGreaterThan(0, max($checks));
        self::assertSame(0, end($checks));

        $remaining = new ArrayIterator($checks);
        try {
            $restored->verifyGraph($graph, $source, $schedule, 10000, 100000, static function (int $bytes) use ($remaining, $refusal): void {
                self::assertSame($remaining->current(), $bytes);
                $remaining->next();
                if (!$remaining->valid()) {
                    throw $refusal;
                }
            });
            self::fail('The last context escaped the image budget.');
        } catch (RuntimeException $error) {
            self::assertSame($refusal, $error);
        }
    }

    #[Test]
    public function itRequiresTheAdmittedScheduleAndEveryOrderedAssignmentRecord(): void
    {
        $source = self::source();
        $policy = self::policy($source, [
            ['name' => 'app', 'suffix' => ['Item', 'Item'], 'exposes' => ['App\*']],
            ['name' => 'fallback', 'patterns' => ['**']],
        ]);
        $graph = self::graph(['App\Item' => [], "Raw\\\xFF" => []]);
        $scope = new ProjectScopeJudgement();
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, $scope, self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        $codec = new AssignmentStream();
        $rows = iterator_to_array($codec->encode($facts), false);
        $decoded = $codec->decode($rows, 10000, 100000);
        $schedule = [false, false, null];
        $verified = $codec->verifyCandidate($rows, $facts, $schedule, 10000, 100000);
        self::assertNotSame($facts, $verified);
        $verified->verifyGraph($graph, $source, $schedule, 10000, 100000);
        $decoded->verifyGraph($graph, $source, $schedule, 10000, 100000);
        $index = array_flip(array_column($rows, 0));
        $swapped = $rows;
        $a = $index['assignment'];
        $b = $index['criterion'];
        [$swapped[$a], $swapped[$b]] = [$rows[$b], $rows[$a]];
        $typed = $rows;
        $typed[$a] = array_values(array_replace($typed[$a], [3 => 0]));
        $missing = $rows;
        array_splice($missing, $b, 1);
        foreach ([$swapped, $typed, $missing, [...$rows, $rows[$b]]] as $changed) {
            self::refused($changed);
            self::rejectCandidate($changed, $facts);
        }

        // Removing a duplicate alternative preserves every match. Deep replay
        // accepts the changed policy on its own, but it belongs to another run.
        $other = self::policy($source, [
            ['name' => 'app', 'suffix' => ['Item'], 'exposes' => ['App\*']],
            ['name' => 'fallback', 'patterns' => ['**']],
        ]);
        $second = $other->captureAssignments($other->reset(), $graph, $source, $scope, self::DISABLED, 10000, 100000);
        self::assertNotNull($second);
        $alternative = iterator_to_array($codec->encode($second), false);
        self::assertFalse($facts->equivalentTo($codec->decode($alternative, 10000, 100000)));
        self::assertSame(iterator_to_array($facts->assignments()), iterator_to_array($second->assignments()));
        self::rejectCandidate($alternative, $facts);
        self::rejectCandidate($rows, $second);
        self::rejectCandidate($rows, $decoded);
        self::rejectCandidate($rows, $verified);
        try {
            $verified->verifyGraph(self::graph(['App\Item' => []]), $source, $schedule, 10000, 100000);
            self::fail('Candidate evidence must still agree with the restored graph.');
        } catch (UnexpectedValueException $error) {
            self::assertSame('Inconsistent graph spellings.', $error->getMessage());
        }
        self::rejectCandidate($rows, $facts, [true, false, array_map(
            static fn(string $name): string => SymbolPath::fromClassFqn($name)->toCanonical(),
            $facts->observedNames(),
        )]);
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Serialization of \'Closure\'');
        serialize($facts);
    }

    /**
     * @param list<list<mixed>> $rows
     * @param array{bool,bool,list<string>|null} $schedule
     */
    private static function rejectCandidate(array $rows, AssignmentEvidence $facts, array $schedule = [false, false, null]): void
    {
        try {
            (new AssignmentStream())->verifyCandidate($rows, $facts, $schedule, 10000, 100000);
            self::fail('Candidate verification must refuse inconsistent or unavailable evidence.');
        } catch (UnexpectedValueException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }

    #[Test]
    public function itRefusesDamagedAssignmentFactsAndInsufficientBudgets(): void
    {
        $source = self::source();
        $policy = self::policy($source, [['name' => 'module-{m}', 'patterns' => ['App\{m}\**']]]);
        $graph = self::graph(['App\Sales\Item' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        $rows = iterator_to_array((new AssignmentStream())->encode($facts), false);
        self::assertTrue($facts->equivalentTo((new AssignmentStream())->decode($rows, 10000, 100000)));
        foreach ($rows as $index => $row) {
            self::refused(\array_slice($rows, 0, $index));
            $damaged = $rows;
            $damaged[$index] = [...$row, null];
            self::refused($damaged);
            $row[1] = 'private-invalid-value';
            $damaged[$index] = array_values($row);
            self::refused($damaged);
        }
        self::refused([...$rows, ['tail']]);
        self::refused($rows, 2);
        self::refused($rows, 10000, 10);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRejectsMissingInstancesEvenWhenTheRemainingRowsAgree(bool $partial): void
    {
        $source = self::source();
        $policy = self::policy($source, [[
            'name' => 'module-{m}', 'patterns' => ['App\{m}\**'], 'match' => 'all', 'suffix' => ['Item', 'Absent'],
        ]]);
        $graph = self::graph($partial ? ['App\A\Item' => [], 'App\B\Worker' => []] : ['App\B\Worker' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        self::assertCount($partial ? 1 : 0, $facts->definitions('default'));
        $rows = iterator_to_array((new AssignmentStream())->encode($facts), false);
        $index = array_search(['value', 'Absent'], $rows, true);
        self::assertIsInt($index);
        $rows[$index] = ['value', 'Worker'];
        self::refused($rows);
    }

    #[Test]
    #[TestWith(['uncertain', true])]
    #[TestWith(['uncertain-first', false])]
    #[TestWith(['certain-first', false])]
    public function itChecksProvisionalAgainstEveryWitness(string $order, bool $expected): void
    {
        $source = self::source();
        $policy = self::policy($source, [[
            'name' => 'module-{m}', 'patterns' => ['App\{m}\**'], 'exclude' => ['extends' => ['Lib\Absent']],
        ]]);
        $uncertain = ['App\Sales\Unknown' => [['Lib\Base', DependencyType::Extends]]];
        $certain = ['App\Sales\Item' => []];
        $graph = self::graph(match ($order) {
            'uncertain' => $uncertain,
            'uncertain-first' => $uncertain + $certain,
            default => $certain + $uncertain,
        });
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        self::assertSame($expected, self::roundTrip($facts)->metadata('default')['provisional']);
        $rows = iterator_to_array((new AssignmentStream())->encode($facts), false);
        $index = array_flip(array_column($rows, 0))['view'];
        $rows[$index] = array_values(array_replace($rows[$index], [6 => !$expected]));
        self::refused($rows);
    }

    #[Test]
    public function itChargesInstantiationOnlyAfterTheTemplateFiltersPass(): void
    {
        $source = self::source();
        $policy = self::policy($source, [[
            'name' => 'module-{m}', 'patterns' => ['App\{m}\**'], 'match' => 'all', 'suffix' => ['Item'],
            'exposes' => array_fill(0, 80, str_repeat('A', 500)),
        ]]);
        $classes = [];
        for ($i = 0; $i < 24; ++$i) {
            $classes['App\M' . $i . '\Worker'] = [];
        }
        $classes['App\Sales\Item'] = [];
        $graph = self::graph($classes);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 100000, 4000000);
        self::assertNotNull($facts);
        self::assertSame(['module-Sales'], $facts->metadata('default')['layers']);
        $codec = new AssignmentStream();
        self::assertTrue($facts->equivalentTo($codec->decode($codec->encode($facts), 100000, 4000000)));
    }

    #[Test]
    public function itNeverUsesBuiltinEdgeEndsAsTemplateWitnesses(): void
    {
        $source = self::source();
        $policy = self::policy($source, [['name' => 'type-{t}', 'patterns' => ['{t}']]]);
        $graph = self::graph(['App\Item' => [['countable', DependencyType::Implements]]]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        self::assertTrue($facts->context('countable')['declarationAnalysed'] ?? false);
        self::assertSame([], self::roundTrip($facts)->definitions('default'));
    }

    #[Test]
    public function itChecksResolvedLinksAndCompleteAnswersBeforeReturning(): void
    {
        $source = self::source();
        $policy = new ArchitecturePolicy(install: $source);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'module-{m}', 'patterns' => ['App\{m}\**']],
                ['name' => 'other', 'patterns' => ['Other']],
                ['name' => 'all', 'patterns' => ['**']],
            ],
            'allow' => ['other' => ['all']],
        ])));
        $graph = self::graph(['App\Zed\Item' => [], 'App\Alpha\Item' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        $rows = iterator_to_array((new AssignmentStream())->encode($facts), false);
        self::assertTrue($facts->equivalentTo((new AssignmentStream())->decode($rows, 10000, 100000)));
        $positions = array_flip(array_column($rows, 0));
        foreach ([
            ['target', 1, 'absent'],
            ['target', 3, 0],
            ['allow', 1, 'missing'],
            ['allow', 1, 'all'],
            ['view', 5, 'default'],
            ['view', 4, false],
            ['view', 4, 1],
            ['view', 7, 0],
            ['entry', 2, 0],
            ['entry', 3, 'Unknown'],
            ['assignment', 3, true],
            ['context', 1, 'App\Unknown'],
            ['instance', 1, 'module-Wrong'],
            ['criteria', 1, 'invalid'],
            ['criteria', 2, \PHP_INT_MAX],
            ['matches', 2, 1],
            ['shadow', 1, 'other'],
            ['criterion', 2, 'Other'],
        ] as [$tag, $field, $value]) {
            $damaged = $rows;
            $damaged[$positions[$tag]] = array_values(array_replace($rows[$positions[$tag]], [$field => $value]));
            self::refused($damaged);
        }
        $instance = $positions['instance'];
        $reordered = $rows;
        [$reordered[$instance - 2], $reordered[$instance]] = [$rows[$instance], $rows[$instance - 2]];
        [$reordered[$instance - 1], $reordered[$instance + 1]] = [$rows[$instance + 1], $rows[$instance - 1]];
        self::refused($reordered);
        self::refused(\array_slice($rows, 0, $positions['assignment']));
    }

    #[Test]
    public function itStreamsLargeAlternativeListsAndChecksLateExplanations(): void
    {
        $source = self::source();
        $patterns = array_fill(0, 1000, str_repeat('A', 80));
        $policy = self::policy($source, [['name' => 'app', 'patterns' => ['App'], 'exposes' => ['App', ...$patterns]]]);
        $graph = self::graph(['App\Item' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 100000, 10000000);
        self::assertNotNull($facts);
        $rows = iterator_to_array((new AssignmentStream())->encode($facts), false);
        self::assertTrue($facts->equivalentTo((new AssignmentStream())->decode($rows, 100000, 10000000)));
        $last = array_flip(array_column($rows, 0))['value'];
        $rows[$last] = ['value', 'private-invalid-value' . str_repeat('?', 50000)];
        self::refused($rows, 100000, 10000000);
    }

    /** @param list<list<mixed>> $records */
    private static function refused(array $records, int $entries = 10000, int $bytes = 100000): void
    {
        try {
            (new AssignmentStream())->decode($records, $entries, $bytes);
            self::fail('Expected refusal of invalid assignment records.');
        } catch (UnexpectedValueException $error) {
            self::assertStringNotContainsString('private-invalid-value', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }

    /** @param array<string,mixed> $changed */
    #[Test]
    #[TestWith([['patterns' => ['other\{m}\**']]])]
    #[TestWith([['exclude' => ['extends' => ['Lib\Base']]]])]
    #[TestWith([['exposes' => []]])]
    #[TestWith([['exposes' => ['Other\{m}\Api']]])]
    public function itComparesTheRulesOfEmptySameNameTemplates(array $changed): void
    {
        $source = self::source();
        $graph = self::graph(['App\A' => []]);
        $entry = ['name' => 'module-{m}', 'patterns' => ['Other\{m}\**']];
        $original = self::policy($source, [$entry]);
        $modified = self::policy($source, [$changed + $entry]);
        $args = [$graph, $source, new ProjectScopeJudgement(), self::DISABLED, 1000, 100000];
        $first = $original->captureAssignments($original->reset(), ...$args);
        $second = $modified->captureAssignments($modified->reset(), ...$args);
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertSame($first->metadata('default'), $second->metadata('default'));
        self::assertSame([], $first->definitions('default'));
        self::assertSame([], $second->definitions('default'));
        self::assertNotSame($first->policy('default')['entries'], $second->policy('default')['entries']);
        self::assertFalse($first->equivalentTo($second));
    }

    #[Test]
    public function itChargesTheRetainedNameOfAnExactExposure(): void
    {
        $name = str_repeat('A', 394);
        $expression = 'class(' . $name . ')';
        $layer = new LayerDefinition('one', new MembershipSpec(suffix: ['X']), exposedPatterns: [$expression]);
        $bytes = 1 + \strlen($expression) + \strlen(CapturePattern::compile($expression)->regex) + \strlen($name);
        (new MembershipWork(new AssignmentWork(100, $bytes)))->evaluation($layer, 1);
        $this->expectException(AssignmentLimit::class);
        (new MembershipWork(new AssignmentWork(100, $bytes - 1)))->evaluation($layer, 1);
    }

    #[Test]
    public function itRestoresExactClassPatternsAndRejectsMalformedStoredAlternatives(): void
    {
        $source = self::source();
        $policy = new ArchitecturePolicy(install: $source);
        $exact = 'class(App\Invoice)';
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [[
                'name' => 'billing',
                'patterns' => ['App\**', 'class(App\Unused)'],
                'exclude' => ['patterns' => [$exact]],
                'exposes' => ['class(App\Invoice\Internal)'],
            ]],
            'entry_points' => [['patterns' => [$exact]], ['patterns' => ['App\**'], 'exclude' => ['patterns' => [$exact]]]],
        ])));
        $graph = self::graph(['App\Invoice' => [], 'App\Invoice\Internal' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        $restored = self::roundTrip($facts);
        self::assertSame(['App\Invoice' => '10', 'App\Invoice\Internal' => '01'], $restored->entryOutcomes());
        self::assertSame([$exact], $restored->entryCriteria()[0]['membership']['patterns']);
        self::assertSame([$exact], $restored->entryCriteria()[1]['exclude']['patterns'] ?? null);
        $layer = $restored->policy('default')['entries'][0];
        self::assertSame(['App\**', 'class(App\Unused)'], $layer['membership']['patterns']);
        self::assertSame([$exact], $layer['exclude']['patterns']);
        self::assertTrue($restored->explain('App\Invoice', 'default', 0)['excluded']);
        $child = $restored->explain('App\Invoice\Internal', 'default', 0);
        self::assertTrue($child['matched']);
        self::assertSame([['position' => 0, 'pattern' => 'class(App\Invoice\Internal)', 'matches' => true]], $child['exposures']);

        $codec = new AssignmentStream();
        $rows = iterator_to_array($codec->encode($facts), false);
        self::assertTrue($facts->equivalentTo($codec->decode($rows, 10000, 100000)));
        self::refused(self::replaced($rows, ['value', 'class(App\Unused)'], ['value', 'class(App\*)']));
        self::refused(self::replaced($rows, ['value', 'class(App\Invoice\Internal)'], ['value', 'class(App\Invoice\Internal']));
    }

    #[Test]
    #[TestWith([true, 'narrower-declared-first'])]
    #[TestWith([false, null])]
    public function itRestoresShadowVerdictsForAnExactClassAndAMatchingGlob(bool $exactFirst, ?string $exemption): void
    {
        $source = self::source();
        $exact = ['name' => 'invoice', 'patterns' => ['class(App\Invoice)']];
        $glob = ['name' => 'app', 'patterns' => ['App\*']];
        $layers = $exactFirst ? [$exact, $glob] : [$glob, $exact];
        $policy = self::policy($source, $layers);
        $graph = self::graph(['App\Invoice' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        $restored = self::roundTrip($facts);
        $row = iterator_to_array($restored->assignments(), false)[0];
        self::assertSame($layers[0]['name'], $row['matches'][0]['layerName'] ?? null);
        self::assertSame([['earlier' => $layers[0]['name'], 'later' => $layers[1]['name'], 'exemption' => $exemption]], $row['shadowVerdicts'] ?? null);
        $why = $restored->explain('App\Invoice', 'default', $exactFirst ? 0 : 1);
        self::assertSame([['kind' => 'pattern', 'value' => 'class(App\Invoice)']], $why['matchedCriteria']);
    }

    #[Test]
    public function itRestoresEncapsulationAndRequiresEveryPrivateModeField(): void
    {
        $source = self::source();
        $policy = self::policy($source, [
            ['name' => 'app-{m}', 'patterns' => ['App\{m}\**'], 'exposes' => ['App\{m}\Api'], 'encapsulation' => 'signature'],
            ['name' => 'lib', 'patterns' => ['Lib'], 'exposes' => ['Lib\Port'], 'encapsulation' => 'strict'],
            ['name' => 'other', 'patterns' => ['Other']],
        ]);
        $graph = self::graph(['App\Web\Api' => [], 'Lib\Port' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        $restored = self::roundTrip($facts);
        foreach ([$restored->policy('default')['entries'], $restored->definitions('default')] as $layers) {
            self::assertSame('signature', $layers[0]['encapsulation']);
            self::assertSame('strict', $layers[1]['encapsulation']);
            self::assertArrayNotHasKey('encapsulation', $layers[2]);
        }

        $codec = new AssignmentStream();
        $rows = iterator_to_array($codec->encode($facts), false);
        $positions = array_keys(array_column($rows, 0), 'entry', true);
        self::assertSame(['signature', 'strict', 'default'], array_column(array_intersect_key($rows, array_flip($positions)), 6));
        foreach ($positions as $position) {
            $damaged = $rows;
            array_pop($damaged[$position]);
            self::refused($damaged);
            foreach ([null, false, 'private-invalid-value'] as $value) {
                $damaged[$position][] = $value;
                self::refused($damaged);
                array_pop($damaged[$position]);
            }
        }
        array_pop($rows[$positions[0]]);
        $rows[$positions[0]][] = 'strict';
        self::assertFalse($facts->equivalentTo($codec->decode($rows, 10000, 100000)));
        array_pop($rows[$positions[2]]);
        $rows[$positions[2]][] = 'signature';
        self::refused($rows);
    }

    #[Test]
    public function itKeepsTheSameOrderedDeclarationsAcrossDifferentExpansions(): void
    {
        $source = self::source();
        $policy = self::policy($source, [
            ['name' => 'later', 'pending' => true, 'suffix' => ['Future'], 'exposes' => []],
            [
                'name' => 'module-{m}', 'patterns' => ['App\{m}\**'], 'match' => 'all', 'suffix' => ['Item', 'Item'],
                'exclude' => ['patterns' => ['App\{m}\Hidden'], 'extends' => ['Lib\Base']],
                'exposes' => ['App\{m}\Api', 'App\{m}\Public'],
            ],
        ]);
        $binding = $policy->reset();
        $args = [$source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000];
        $empty = $policy->captureAssignments($binding, self::graph(['Other\Item' => []]), ...$args);
        $expanded = $policy->captureAssignments($binding, self::graph(['App\Sales\Item' => []]), ...$args);
        self::assertNotNull($empty);
        self::assertNotNull($expanded);
        self::roundTrip($empty);
        self::roundTrip($expanded);
        self::assertSame($empty->policy('default'), $expanded->policy('default'));
        $entries = $expanded->policy('default')['entries'];
        self::assertSame(['later', 'module-{m}'], array_column($entries, 'name'));
        self::assertSame([false, true], array_column($entries, 'template'));
        self::assertSame(['Pending', null], array_column($entries, 'lifecycle'));
        self::assertSame([], $entries[0]['exposes']);
        self::assertSame('all', $entries[1]['membership']['mode']);
        self::assertSame(['Item', 'Item'], $entries[1]['membership']['suffix']);
        self::assertSame(['App\{m}\**'], $entries[1]['membership']['patterns']);
        self::assertSame([
            'mode' => 'any', 'patterns' => ['App\{m}\Hidden'], 'suffix' => [], 'attributes' => [],
            'memberAttributes' => [], 'implements' => [], 'extends' => ['Lib\Base'],
        ], $entries[1]['exclude']);
        self::assertSame(['App\{m}\Api', 'App\{m}\Public'], $entries[1]['exposes']);
        self::assertCount(1, $empty->definitions('default'));
        self::assertSame('module-Sales', $expanded->definitions('default')[1]['name']);
        self::assertFalse($empty->equivalentTo($expanded));
    }

    #[Test]
    public function itReplaysAnExpansionThatLeftABindingToAnEarlierLayer(): void
    {
        $source = self::source();
        $policy = self::policy($source, [
            ['name' => 'shared', 'patterns' => ['App\Shared\**']],
            ['name' => '{m}-import', 'patterns' => ['App\{m}\Import\**']],
            ['name' => '{m}-rest', 'patterns' => ['App\{m}\**']],
        ]);
        $graph = self::graph(['App\Shared\Money' => [], 'App\Billing\Import\Row' => [], 'App\Sales\Order' => []]);
        $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        self::assertSame(['shared', 'Billing-import', 'Sales-rest'], $facts->metadata('default')['layers']);
        $absorbed = [
            ['name' => 'Billing-rest', 'template' => '{m}-rest', 'takenBy' => ['Billing-import']],
            ['name' => 'Shared-rest', 'template' => '{m}-rest', 'takenBy' => ['shared']],
        ];
        self::assertSame($absorbed, $facts->metadata('default')['absorbedBindings']);
        self::assertSame($absorbed, self::roundTrip($facts)->metadata('default')['absorbedBindings']);
    }

    #[Test]
    public function itRestoresPermissionsThatNameATemplateInstance(): void
    {
        $source = self::source();
        $policy = new ArchitecturePolicy(install: $source);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'fields', 'patterns' => ['App\Fields']], ['name' => '{m}-rest', 'patterns' => ['App\{m}\**']]],
            // The second instance does not exist: that is the declaration's verdict, not the file's.
            'allow' => ['Sales-rest' => ['fields', 'Absent-rest']],
            'forbid_reach' => [['name' => 'ban', 'from' => 'fields', 'to' => 'Sales-rest', 'via' => 'any']],
        ])));
        $facts = $policy->captureAssignments($policy->reset(), self::graph(['App\Sales\Order' => []]), $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        self::assertSame($facts->policy('default'), self::roundTrip($facts)->policy('default'));

        $rows = array_map(
            static fn(array $row): array => $row === ['target', 'Absent-rest', false, false, null] ? ['target', 'Absent-rst', false, false, null] : $row,
            iterator_to_array((new AssignmentStream())->encode($facts), false),
        );
        self::refused($rows);
    }

    #[Test]
    public function itRestoresAMarkedReturnAndRefusesAMarkThatCannotStand(): void
    {
        $source = self::source();
        $policy = new ArchitecturePolicy(install: $source);
        $layers = [['name' => 'catalog', 'patterns' => ['App\Catalog']], ['name' => 'billing', 'patterns' => ['App\Billing']]];
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file(['views' => [
            'marked' => ['layers' => $layers, 'allow' => ['catalog' => [['target' => 'billing', 'allow_cycle' => true]], 'billing' => ['catalog']]],
            'open' => ['acyclic' => false, 'layers' => $layers, 'allow' => ['catalog' => ['billing'], 'billing' => ['cat*']]],
        ]])));
        $facts = $policy->captureAssignments($policy->reset(), self::graph(['App\Catalog\Item' => []]), $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
        self::assertNotNull($facts);
        $marked = $facts->policy('marked');
        self::assertTrue($marked['provenAcyclic']);
        self::assertTrue($marked['allow'][0]['targets'][0]['allowCycle']);
        self::assertFalse($marked['allow'][1]['targets'][0]['allowCycle']);
        self::assertSame($marked, self::roundTrip($facts)->policy('marked'));

        $rows = iterator_to_array((new AssignmentStream())->encode($facts), false);
        self::refused(self::replaced($rows, ['target', 'billing', false, true, null], ['target', 'billing', false, false, null]));
        self::refused(self::replaced($rows, ['target', 'billing', false, true, null], ['target', 'bil*', false, true, null]));
        self::refused(self::replaced($rows, ['target', 'billing', false, false, null], ['target', 'billing', false, true, null]));
        self::refused(self::replaced($rows, ['target', 'billing', false, true, null], ['target', 'billing', false, null]));
        $open = array_find_key($rows, static fn(array $row): bool => $row[0] === 'view' && $row[1] === 'open');
        self::assertIsInt($open);
        $closed = \array_slice($rows, $open);
        self::refused([...\array_slice($rows, 0, $open), ...self::replaced($closed, ['target', 'billing', false, false, null], ['target', 'billing', false, true, null])]);
    }

    /**
     * @param list<list<mixed>> $rows
     * @param list<mixed> $from
     * @param list<mixed> $to
     *
     * @return list<list<mixed>>
     */
    private static function replaced(array $rows, array $from, array $to): array
    {
        $index = array_search($from, $rows, true);
        self::assertIsInt($index);
        $rows[$index] = $to;

        return $rows;
    }

    #[Test]
    #[TestWith([500, 100000])]
    #[TestWith([10000, 1000])]
    public function itChargesDuplicateExposuresEvenWithoutExpansion(int $entries, int $bytes): void
    {
        $patterns = array_fill(0, 200, 'App\{m}\Api');
        $template = new TemplateLayerDefinition('module-{m}', new MembershipSpec(['App\{m}\**']), $patterns);
        $view = new ViewDefinition(new LayerRegistry([]), new LayerPolicy([]), CoverageMode::Ignore, [$template]);
        $control = new AssignmentView($view, [], new AssignmentWork(10000, 100000), 0);
        self::assertSame($patterns, $control->policy['entries'][0]['exposes']);
        $this->expectException(AssignmentLimit::class);
        new AssignmentView($view, [], new AssignmentWork($entries, $bytes), 0);
    }

    #[Test]
    public function itDeclinesExcessExpansionBeforeRenderingTheViewStatistics(): void
    {
        $name = str_repeat('A', 10000);
        $template = new TemplateLayerDefinition('module-{m}', new MembershipSpec(['App\{m}\**']));
        $view = new ViewDefinition(new LayerRegistry([]), new LayerPolicy([]), CoverageMode::Ignore, [$template], named: new NamedView($name));
        $binding = AssignmentBinding::forReference(new ViewSet([$view], 1));
        $graph = self::graph(['App\A\X' => [], 'App\B\Y' => []]);
        $paths = array_map(SymbolPath::fromClassFqn(...), ['App\A\X', 'App\B\Y']);
        $args = [$graph, $paths, null, null, []];
        try {
            $binding->reference(...$args);
            self::fail('The ordinary reference must report the expansion ceiling.');
        } catch (ConfigurationRefusal $error) {
            self::assertStringContainsString('Observed through view "' . $name . '": ' . $name . '=2.', $error->getMessage());
        }
        $control = AssignmentBinding::forReference(new ViewSet([$view], 2));
        self::assertSame(['App\A\X', 'App\B\Y'], $control->reference(...$args, work: new AssignmentWork(10000, 30000))->observedNames());
        self::assertNull($binding->capture($graph, self::source(), new ProjectScopeJudgement(), self::DISABLED, 10000, 30000));
        $this->expectException(AssignmentLimit::class);
        $binding->reference(...$args, work: new AssignmentWork(10000, 30000));
    }

    #[Test]
    public function itAdmitsBothEscapePassesAndEveryClassKeyCopyEvenOnCacheHits(): void
    {
        $namespace = str_repeat("\xFF", 10000);
        $path = SymbolPath::forClass($namespace, 'X');
        $length = \strlen($namespace) + 2;
        $canonical = 2 * (3 * $length) + 3 * (3 * $length + 1) + 6;
        $cost = 3 * $length + $canonical;
        $funded = new ClassContextFactory(new AssignmentWork(4, 2 * $cost));
        self::assertSame($funded->build($path), $funded->build($path));
        $short = new ClassContextFactory(new AssignmentWork(4, 2 * $cost - 1));
        self::assertSame($namespace . '\X', $short->build($path)->fqn);
        $this->expectException(AssignmentLimit::class);
        $short->build($path);
    }

    #[Test]
    public function itAdmitsTrimSplitAndEscapingForEachObservedKey(): void
    {
        $name = 'App\\' . str_repeat("%\xFF", 5000);
        $length = \strlen($name);
        $cost = 2 * $length + 2 * (3 * $length) + 3 * (3 * $length + 1) + 6;
        $work = new AssignmentWork(1, 2 * $cost);
        $work->observedKey($name);
        $work->observedKey($name);
        $short = new AssignmentWork(1, 2 * $cost - 1);
        $short->observedKey($name);
        $this->expectException(AssignmentLimit::class);
        $short->observedKey($name);
    }

    #[Test]
    public function itSharesTheBindingAllowanceAcrossKnownTypeQueries(): void
    {
        $target = 'Lib\\' . str_repeat('T', 10000);
        $factory = new ClassContextFactory(new AssignmentWork(10000, 500000));
        $factory->bindGraph(self::graph(['App\A' => [[$target, DependencyType::Extends]]]), []);
        self::assertTrue(KnownTypes::fromContext($factory)->met($target));
        $this->expectException(AssignmentLimit::class);
        for ($i = 0; $i < 13; ++$i) {
            KnownTypes::fromContext($factory)->met($target);
        }
    }

    #[Test]
    #[TestWith([1, 0])]
    #[TestWith([0, 1])]
    public function itChargesBothEndpointsOnEveryPendingQueryInBothStreams(int $missingEntries, int $missingBytes): void
    {
        $source = 'App\\' . str_repeat('S', 10000);
        $target = 'Lib\\' . str_repeat('T', 5000);
        $ordinaryOnly = 'Lib\Created';
        $graph = self::graph([$source => [[$target, DependencyType::Extends], [$ordinaryOnly, DependencyType::New_]]]);
        $analysed = AnalysedDeclarations::of([]);
        // Two queries, two endpoints per occurrence. Only the extends edge occurs twice.
        $entries = 2 * 2 * 3;
        $bytes = 2 * 2 * (3 * \strlen($source) + 2 * \strlen($target) + \strlen($ordinaryOnly));
        $known = new KnownTypes($graph, $analysed, work: new AssignmentWork($entries, $bytes));
        $expected = [$source => true, $target => true, $ordinaryOnly => true];
        self::assertSame($expected, $known->among([$source, $target, $ordinaryOnly]));
        self::assertSame($expected, $known->among([$source, $target, $ordinaryOnly]));
        self::assertTrue($known->met('Exception'));
        self::assertSame([], $known->among([]));
        $ordinary = new ClassContextFactory();
        $ordinary->bindGraph($graph, []);
        self::assertSame($expected, KnownTypes::fromContext($ordinary)->among([$source, $target, $ordinaryOnly, 'Absent']));
        $short = new KnownTypes($graph, $analysed, work: new AssignmentWork($entries - $missingEntries, $bytes - $missingBytes));
        self::assertTrue($short->met($target));
        $this->expectException(AssignmentLimit::class);
        $short->met($target);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itChargesCachedBuildsEvenWhenTheTemplateProducesNoTuple(bool $filterMiss): void
    {
        $source = self::source();
        $layers = [];
        for ($i = 0; $i < 40; ++$i) {
            $layers[] = [
                'name' => 'module' . $i . '-{m}',
                'match' => 'all',
                'patterns' => $filterMiss ? ['App\{m}' . $i, 'Other' . $i] : ['Other' . $i . '\{m}'],
            ];
        }
        $policy = self::policy($source, $layers);
        $graph = self::graph(['App\\' . str_repeat('X', 10000) => []]);
        $args = [$policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 100000];
        self::assertNull($policy->captureAssignments(...$args, maxBytes: $filterMiss ? 8300000 : 9100000));
        $result = $policy->captureAssignments(...$args, maxBytes: 9200000);
        self::assertNotNull($result);
        self::assertCount(40, $result->metadata('default')['emptyTemplates']);
    }

    #[Test]
    public function itChargesTheSameInheritedInterfaceForEveryDescendant(): void
    {
        $interface = 'Lib\\' . str_repeat('I', 10000);
        $edges = ['App\Base' => [[$interface, DependencyType::Implements]]];
        for ($i = 0; $i < 100; ++$i) {
            $edges['App\Child' . $i] = [['App\Base', DependencyType::Extends]];
        }
        $source = self::source();
        $policy = self::policy($source, [['name' => 'app', 'patterns' => ['App']]]);
        $args = [$policy->reset(), self::graph($edges), $source, new ProjectScopeJudgement(), self::DISABLED, 100000];
        // Each descendant also carries the inherited name in its serialized context.
        self::assertNull($policy->captureAssignments(...$args, maxBytes: 4600000));
        $result = $policy->captureAssignments(...$args, maxBytes: 4700000);
        self::assertNotNull($result);
        self::assertSame([$interface], $result->context('App\Child99')['interfaces'] ?? null);
    }

    #[Test]
    public function itSharesOneObservedLookupAcrossStaticDecisionsInEveryView(): void
    {
        $source = self::source();
        $name = 'App\\' . str_repeat('X', 10000);
        $graph = self::graph([$name => []]);
        $scope = new ProjectScopeJudgement();
        $views = [];
        for ($i = 0; $i < 32; ++$i) {
            $views['view' . $i] = ['layers' => [
                ['name' => 'miss', 'patterns' => ['Other']],
                ['name' => 'app', 'patterns' => ['App'], 'exclude' => ['patterns' => ['App\**']], 'exposes' => ['Other', 'App']],
            ]];
        }
        $policy = new ArchitecturePolicy(install: $source);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file(['views' => $views])));
        $args = [$policy->reset(), $graph, $source, $scope, self::DISABLED, 100000];
        // One missing escaped key would save at least 150,000 bytes.
        self::assertNull($policy->captureAssignments(...$args, maxBytes: 1500000));
        $first = $policy->captureAssignments(...$args, maxBytes: 1550000);
        self::assertNotNull($first);
        $second = $policy->captureAssignments(...$args, maxBytes: 1550000);
        self::assertNotNull($second);
        self::assertTrue($first->equivalentTo($second));
        self::assertCount(32, iterator_to_array($second->assignments()));
        self::assertSame('DoesNotMatch', $second->explain($name, 'view31', 0)['positive']);
        $why = $second->explain($name, 'view31', 1);
        self::assertSame('Matches', $why['exclusion']);
        self::assertSame([false, true], array_column($why['exposures'], 'matches'));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itReservesFourFullMissScansBeforeReadingAnyRow(bool $negative): void
    {
        $misses = array_fill(0, 200, 'Absent');
        $layer = $negative
            ? ['name' => 'app', 'suffix' => ['Item'], 'exclude' => ['suffix' => $misses]]
            : ['name' => 'app', 'suffix' => $misses];
        $source = self::source();
        $policy = self::policy($source, [$layer]);
        $classes = [];
        for ($i = 0; $i < 20; ++$i) {
            $classes['App\C' . $i . 'Item'] = [];
        }
        $graph = self::graph($classes);
        $scope = new ProjectScopeJudgement();
        $binding = $policy->reset();
        self::assertNull($policy->captureAssignments($binding, $graph, $source, $scope, self::DISABLED, 15000, 1000000));
        $result = $policy->captureAssignments($binding, $graph, $source, $scope, self::DISABLED, 20000, 1000000);
        self::assertNotNull($result);
        $why = $result->explain('App\C0Item', 'default', 0);
        self::assertSame('DoesNotMatch', $why[$negative ? 'exclusion' : 'positive']);
        self::assertCount($negative ? 201 : 200, $why['alternatives']);
    }

    #[Test]
    #[TestWith(['origin', false])]
    #[TestWith(['expression', true])]
    #[TestWith(['path', true])]
    #[TestWith(['name', false])]
    #[TestWith(['short', true])]
    #[TestWith(['short', false])]
    public function itAdmitsDiagnosticProvenanceBeforeQueryEvenForEmptyTemplates(string $part, bool $template): void
    {
        $origin = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'base.yaml');
        $parent = $origin->locatedAtAuthoredWrite('root.yaml', $part === 'expression' ? str_repeat('x', 5000) : '--config');
        for ($i = 0; $i < 6; ++$i) {
            $parent = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, $part === 'origin' ? str_repeat('a', 1600) : 'a')->importedThrough($parent);
        }
        $path = ['layers', '0', $part === 'path' ? str_repeat("\x01", 800) : 'extends'];
        $type = new NamedType($part === 'name' ? str_repeat('A', 5000) : 'Lib\Base', new Provenance($origin->importedThrough($parent), $path, 0));
        $spec = $template
            ? new MembershipSpec(['Missing\{m}\**'], exclude: new ExcludeSpec(extends: ['Lib\Base'], namedTypes: [$type]))
            : new MembershipSpec(extends: ['Lib\Base'], namedTypes: [$type]);
        $entry = $template ? new TemplateLayerDefinition('module-{m}', $spec) : new LayerDefinition('app', $spec);
        $views = new ViewSet([new ViewDefinition(new LayerRegistry([]), new LayerPolicy([]), CoverageMode::Ignore, [$entry])]);
        $binding = AssignmentBinding::forReference($views);
        $graph = AdjacencyGraphBuilder::empty();
        $scope = new ProjectScopeJudgement();
        $control = $binding->reference($graph, [], self::source(), $scope, [], new AssignmentWork(10000, 1000000));
        self::assertSame($template ? ['module-{m}'] : [], $control->metadata('default')['emptyTemplates']);
        if ($part === 'short') {
            $bounded = $binding->reference($graph, [], self::source(), $scope, [], new AssignmentWork(10000, 14000));
            self::assertSame($control->metadata('default'), $bounded->metadata('default'));

            return;
        }
        $reader = self::createMock(ExternalSupertypeSourceInterface::class);
        $reader->expects(self::never())->method('isConfigured');
        $this->expectException(AssignmentLimit::class);
        $binding->reference($graph, [], $reader, $scope, [], new AssignmentWork(10000, 14000));
    }

    #[Test]
    public function itRefusesAnOversizedPathBeforeEncodingAnUnmatchedTypeKey(): void
    {
        // JSON_THROW_ON_ERROR would raise on the tail if the key were built first.
        $origin = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'base.yaml');
        $path = ['layers', str_repeat('p', 5000) . "\xFF"];
        $type = new NamedType('Lib\Base', new Provenance($origin, $path, 0));
        $layer = new LayerDefinition('app', new MembershipSpec(extends: ['Lib\Base'], namedTypes: [$type]));
        $views = new ViewSet([new ViewDefinition(new LayerRegistry([$layer]), new LayerPolicy([]), CoverageMode::Ignore)]);
        $this->expectException(AssignmentLimit::class);
        AssignmentBinding::forReference($views)->reference(
            AdjacencyGraphBuilder::empty(),
            [],
            self::source(),
            new ProjectScopeJudgement(),
            [],
            new AssignmentWork(10000, 4096),
        );
    }

    #[Test]
    public function itBoundsLateCompiledAlternativesAcrossReleasedCaptures(): void
    {
        $source = self::source();
        $graph = self::graph(['App\A' => []]);
        $scope = new ProjectScopeJudgement();
        $method = new ReflectionMethod(CapturePattern::class, 'matches');
        for ($run = 0; $run < 24; ++$run) {
            $patterns = ['**'];
            for ($i = 0; $i < 64; ++$i) {
                $patterns[] = 'Other\Late' . $run . 'Name' . $i . '?';
            }
            $policy = self::policy($source, [['name' => 'all', 'patterns' => $patterns]]);
            $result = $policy->captureAssignments($policy->reset(), $graph, $source, $scope, self::DISABLED, 10000, 1000000);
            self::assertNotNull($result);
            self::assertCount(65, $result->explain('App\A', 'default', 0)['alternatives']);
            $weak = WeakReference::create($result);
            $policy->reset();
            unset($policy, $result);
            self::assertNull($weak->get());
        }
        $cache = $method->getStaticVariables()['compiled'];
        self::assertNotEmpty($cache);
        self::assertLessThanOrEqual(1024, \count($cache));
        self::assertTrue(array_all($cache, static function (CapturePattern $pattern): bool {
            $bytes = \strlen($pattern->rawPattern) + \strlen($pattern->regex) + \strlen($pattern->literalSubtreePrefix() ?? '');
            foreach ([$pattern->variableNames, $pattern->multiSegmentVariableNames] as $names) {
                $bytes += array_sum(array_map(\strlen(...), $names));
            }

            return $bytes <= 4096;
        }));
        self::assertTrue(CapturePattern::matches(str_repeat('X', 400) . '?', str_repeat('X', 401)));
        self::assertTrue(CapturePattern::matches(str_repeat('?', 800), str_repeat('X', 800)));
        self::assertSame($cache, $method->getStaticVariables()['compiled']);
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['\**'])]
    public function itChargesALargeRosterForComparisonsRatherThanCompilations(string $suffix): void
    {
        // 100 patterns over 100 classes cost over 14 MB if every comparison pays for a regex.
        $edges = $layers = [];
        for ($i = 0; $i < 100; ++$i) {
            $edges[\sprintf('App\Orders\Module%03d\Service', $i)] = [];
            $layers[intdiv($i, 10)][] = \sprintf('App\Orders\Module%03d', $i) . $suffix;
        }
        $source = self::source();
        $graph = self::graph($edges);
        $policy = self::policy($source, array_map(
            static fn(int $index, array $patterns): array => ['name' => 'layer-' . $index, 'patterns' => $patterns],
            array_keys($layers),
            $layers,
        ));
        $scope = new ProjectScopeJudgement();
        $paths = array_map(SymbolPath::fromClassFqn(...), array_keys($edges));
        [$binding, $schedule] = self::prepared($policy, $graph, $paths, $scope);

        $result = $policy->captureAssignments($binding, $graph, $source, $scope, $schedule, 1_000_000, 6_000_000);

        self::assertNull($policy->captureAssignments($binding, $graph, $source, $scope, $schedule, 1_000_000, 1_200_000));
        self::assertNotNull($result);
        self::assertSame('layer-9', iterator_to_array($result->assignments(), false)[99]['matches'][0]['layerName'] ?? null);
    }

    #[Test]
    public function itChecksAllFactorsBeforeMultiplication(): void
    {
        $work = new AssignmentWork(\PHP_INT_MAX, \PHP_INT_MAX);
        $work->bytes(intdiv(\PHP_INT_MAX, 12), 4, 3);
        $this->expectException(AssignmentLimit::class);
        $work->bytes(\PHP_INT_MAX, \PHP_INT_MAX, 12);
    }

    #[Test]
    public function itChargesCompiledExposureAndReleasesADeclinedAttempt(): void
    {
        $source = self::source();
        $graph = self::graph(['App\A' => []]);
        $scope = new ProjectScopeJudgement();
        $policy = self::policy($source, [['name' => 'app', 'patterns' => ['**'], 'exposes' => [str_repeat('?', 800)]]]);
        $binding = $policy->reset();
        self::assertNull($policy->captureAssignments($binding, $graph, $source, $scope, self::DISABLED, 10000, 4096));
        $again = $policy->captureAssignments($binding, $graph, $source, $scope, self::DISABLED, 10000, 50000);
        self::assertNotNull($again);
        self::assertFalse($again->explain('App\A', 'default', 0)['exposed']);
        $weak = array_map(WeakReference::create(...), [$policy, $graph, $source]);
        $policy->reset();
        unset($policy, $graph, $source);
        foreach ($weak as $ref) {
            self::assertNull($ref->get());
        }
    }

    #[Test]
    public function itKeepsOnlyRestartableAnswersAcrossResetAndClosedReplay(): void
    {
        $install = self::source();
        $reference = clone $install;
        $policy = self::policy($install, [
            ['name' => 'module-{m}', 'patterns' => ['App\{m}\**'], 'exclude' => ['extends' => ['Lib\Absent']]],
            ['name' => 'unused-{m}', 'patterns' => ['Other\{m}\**']],
            ['name' => 'sales', 'suffix' => ['Order', 'Order'], 'exposes' => []],
            ['name' => 'fallback', 'patterns' => ['**'], 'exposes' => ['App', 'Lib']],
        ]);
        self::assertTrue($policy->usesInstall($install));
        self::assertFalse($policy->usesInstall($reference));
        $name = 'App\Sales\Order';
        $path = SymbolPath::fromClassFqn($name);
        $graph = self::graph([$name => [['Lib\Base', DependencyType::Extends]]]);
        $scope = new ProjectScopeJudgement();
        [$binding, $schedule] = self::prepared($policy, $graph, [$path], $scope);
        $args = [$binding, $graph, $reference, $scope, $schedule, 10000, 100000];
        $result = $policy->captureAssignments(...$args);
        self::assertNotNull($result);
        $again = $policy->captureAssignments(...$args);
        self::assertNotNull($again);
        self::assertTrue($result->equivalentTo($again));
        $prepared = $policy->getPreparedConfiguration();
        self::assertNotNull($prepared);
        $weak = array_map(WeakReference::create(...), [$policy, $graph, $install, $reference, $prepared]);
        $policy->reset();
        self::assertNull($policy->captureAssignments(...$args));
        unset($args, $policy, $graph, $install, $reference, $prepared);
        foreach ($weak as $ref) {
            self::assertNull($ref->get());
        }
        self::assertSame([$name, 'Lib\Base'], $result->observedNames());
        self::assertTrue($result->metadata('default')['provisional']);
        self::assertSame(['unused-{m}'], $result->metadata('default')['emptyTemplates']);
        self::assertSame(['Lib\Base'], $result->context($name)['parentClasses'] ?? null);
        self::assertTrue($result->context('Lib\Base')['edgeEndOnly'] ?? false);
        self::assertSame('ignore', $result->policy('default')['coverage']);
        $layers = $result->definitions('default');
        self::assertNull($layers[0]['exposes']);
        self::assertSame([], $layers[1]['exposes']);
        self::assertSame(['App', 'Lib'], $layers[2]['exposes']);
        $rows = iterator_to_array($result->assignments());
        self::assertSame('module-Sales', $rows[0]['matches'][0]['layerName'] ?? null);
        self::assertSame('sales', $rows[0]['established'][0]['layerName'] ?? null);
        self::assertSame(['module-Sales'], $rows[0]['unansweredExcludes'] ?? null);
        self::assertSame($rows, iterator_to_array($result->assignments()));
        self::assertSame([0, 1], array_column($result->explain($name, 'default', 1)['alternatives'], 'position'));
        self::assertSame([true, false], array_column($result->explain($name, 'default', 2)['exposures'], 'matches'));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itDistinguishesZeroViewsFromEmptyExpansion(bool $zeroViews): void
    {
        $source = self::source();
        $policy = self::policy($source, $zeroViews ? [] : [['name' => 'other-{m}', 'patterns' => ['Other\{m}\**']]]);
        $graph = self::graph(['App\A' => []]);
        $scope = new ProjectScopeJudgement();
        [$binding, $schedule] = self::prepared($policy, $graph, [SymbolPath::fromClassFqn('App\A')], $scope);
        $result = $policy->captureAssignments($binding, $graph, $source, $scope, $schedule, 1000, 10000);
        self::assertNotNull($result);
        self::assertSame($zeroViews, $result->context('App\A') === null);
        self::assertCount($zeroViews ? 0 : 1, iterator_to_array($result->assignments()));
        self::assertNull($policy->captureAssignments($binding, self::graph(['App\A' => []]), $source, $scope, $schedule, 1000, 10000));
        self::assertNull($policy->captureAssignments($binding, $graph, $source, new ProjectScopeJudgement(), $schedule, 1000, 10000));
        $schedule['paths'] = $zeroViews ? [] : null;
        self::assertNull($policy->captureAssignments($binding, $graph, $source, $scope, $schedule, 1000, 10000));
    }

    #[Test]
    #[TestWith(['prefix'])]
    #[TestWith(['inheritance'])]
    public function itDeclinesExpandingContextsBeforeExhaustingTheProcess(string $shape): void
    {
        $result = ChildProcess::run([
            \PHP_BINARY, '-d', 'memory_limit=64M', '-r',
            'require $argv[1]; $argv[2]::exerciseContextLimit($argv[3]);',
            \dirname(__DIR__, 5) . '/vendor/autoload.php', self::class, $shape,
        ]);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame('refused', $result['stdout']);
    }

    public static function exerciseContextLimit(string $shape): void
    {
        $edges = [str_repeat('A\\', 5_000) . 'B' => []];
        if ($shape === 'inheritance') {
            $edges = ['Base0' => []];
            for ($n = 1; $n <= 200; ++$n) {
                $edges['Base' . $n] = [['Base' . ($n - 1), DependencyType::Extends], ['I' . $n, DependencyType::Implements]];
            }
            for ($n = 0; $n < 800; ++$n) {
                $edges['Leaf' . $n] = [['Base200', DependencyType::Extends]];
            }
        }
        $graph = self::graph($edges);
        $paths = array_map(SymbolPath::fromClassFqn(...), array_keys($edges));
        $limit = memory_get_usage(true) + 16_777_216;
        if (ini_set('memory_limit', (string) $limit) === false) {
            throw new LogicException('Cannot constrain the context replay.');
        }
        $factory = new ClassContextFactory(AssignmentWork::forGraphVerification(100_000_000, 8_589_934_592));
        try {
            $factory->bindGraph($graph, $paths);
            $factory->completeObserved($paths);
        } catch (RuntimeException $error) {
            if ($error::class !== RuntimeException::class || !str_contains($error->getMessage(), 'memory_limit')) {
                throw $error;
            }
            echo 'refused';
        }
    }

    #[Test]
    public function itAdmitsPrefixesBeforeExpansionAndCountsEachDuplicateAlternative(): void
    {
        $source = self::source();
        $scope = new ProjectScopeJudgement();
        $policy = self::policy($source, [['name' => 'all', 'patterns' => ['**']]]);
        $binding = $policy->reset();
        $shallow = self::graph([str_repeat('A', 81) => []]);
        $deep = self::graph([str_repeat('A\\', 40) . 'B' => []]);
        $first = $policy->captureAssignments($binding, $shallow, $source, $scope, self::DISABLED, 1000, 10000);
        self::assertNotNull($first);
        self::assertNull($policy->captureAssignments($binding, $deep, $source, $scope, self::DISABLED, 1000, 10000));
        self::assertNotNull($policy->captureAssignments($binding, $deep, $source, $scope, self::DISABLED, 1000, 20000));
        $policy = self::policy($source, [['name' => 'all', 'suffix' => array_fill(0, 200, 'A')]]);
        $binding = $policy->reset();
        self::assertNull($policy->captureAssignments($binding, $shallow, $source, $scope, self::DISABLED, 500, 20000));
        $changed = $policy->captureAssignments($binding, $shallow, $source, $scope, self::DISABLED, 2100, 20000);
        self::assertNotNull($changed);
        self::assertFalse($first->equivalentTo($changed));
    }

    #[Test]
    #[TestWith([DependencyType::Extends])]
    #[TestWith([DependencyType::Implements])]
    public function itBoundsRepeatedInheritedSeedsAndInterfaceQueuesBeforeAnyRow(DependencyType $type): void
    {
        $edges = [];
        for ($i = 0; $i < 25; ++$i) {
            $edges['App\Child' . $i] = [['App\Base', $type]];
        }
        for ($i = 0; $i < 32; ++$i) {
            $edges['App\Base'][] = ['Lib\I' . $i, $type === DependencyType::Extends ? DependencyType::Implements : DependencyType::Extends];
        }
        $graph = self::graph($edges);
        $source = self::source();
        $policy = self::policy($source, [['name' => 'app', 'patterns' => ['App']]]);
        $binding = $policy->reset();
        $scope = new ProjectScopeJudgement();
        self::assertNull($policy->captureAssignments($binding, $graph, $source, $scope, self::DISABLED, 5000, 1000000));
        self::assertNull($policy->getPreparedConfiguration());
        $result = $policy->captureAssignments($binding, $graph, $source, $scope, self::DISABLED, 50000, 1000000);
        self::assertNotNull($result);
        self::assertContains('Lib\I31', $result->context('App\Child24')['interfaces'] ?? []);
        $paths = array_map(SymbolPath::fromClassFqn(...), array_keys($edges));
        $policy->prepare($graph, $paths);
        $prepared = $policy->getPreparedConfiguration();
        self::assertNotNull($prepared);
        $registry = $prepared->get('default')->registry();
        self::assertSame('app', $registry->resolveLayer($paths[0]));
        self::assertSame($registry->resolveAll($paths[0])[0], $registry->resolveAll($paths[0])[0]);
    }

    #[Test]
    public function itRejectsDifferentResolvedFactsAndAReplacedGeneration(): void
    {
        $install = self::source();
        $policy = self::policy($install, [['name' => 'app', 'patterns' => ['App']]]);
        $graph = self::graph(['App\A' => [['Lib\Base', DependencyType::Extends]]]);
        $scope = new ProjectScopeJudgement();
        [$binding, $schedule] = self::prepared($policy, $graph, [SymbolPath::fromClassFqn('App\A')], $scope);
        $changed = new class implements ExternalSupertypeSourceInterface {
            public ?ArchitecturePolicy $reset = null;

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                $this->reset?->reset();

                return new ExternalSupertypes(true, $fqcn, ClassType::Class_, null, [], [], false, false, null);
            }
        };
        self::assertNull($policy->captureAssignments($binding, $graph, $changed, $scope, $schedule, 1000, 10000));
        self::assertNotNull($policy->captureAssignments($binding, $graph, $install, $scope, $schedule, 1000, 10000));
        $binding = $policy->reset();
        $changed->reset = $policy;
        self::assertNull($policy->captureAssignments($binding, $graph, $changed, $scope, self::DISABLED, 1000, 10000));
        self::assertFalse($policy->isCurrentBinding($binding));
    }

    #[Test]
    public function itRechecksLateAlternativesWhenDecodingAnAdmittedStream(): void
    {
        $name = 'App\\' . str_repeat('A', 16) . 'BC';
        $late = 'App\\' . str_repeat('*A', 5) . '*B';
        $source = self::source();
        $policy = self::policy($source, [[
            'name' => 'app',
            'patterns' => ['App', $late],
            'exclude' => ['patterns' => ['Other', 'App\Internal\**']],
            'exposes' => ['App', 'Other'],
        ]]);
        $graph = self::graph([$name => []]);
        $codec = new AssignmentStream();
        $original = ini_set('pcre.backtrack_limit', '1000000');
        self::assertNotFalse($original);
        try {
            self::assertFalse(CapturePattern::matches($late, $name));
            $facts = $policy->captureAssignments($policy->reset(), $graph, $source, new ProjectScopeJudgement(), self::DISABLED, 10000, 100000);
            self::assertNotNull($facts);
            $records = iterator_to_array($codec->encode($facts), false);
            $decoded = $codec->decode($records, 10000, 100000);
            $rows = iterator_to_array($decoded->assignments(), false);
            self::assertSame('app', $rows[0]['matches'][0]['layerName'] ?? null);
            $why = $decoded->explain($name, $rows[0]['viewName'], 0);
            self::assertSame(['App', $late, 'Other', 'App\Internal\**'], array_column($why['alternatives'], 'value'));
            self::assertSame([true, false], array_column($why['exposures'], 'matches'));

            self::assertSame('1000000', ini_set('pcre.backtrack_limit', '500'));
            try {
                CapturePattern::matches($late, $name);
                self::fail('The late alternative must exceed the reduced PCRE limit.');
            } catch (PatternEvaluationFailed) {
                self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
            }
            self::assertSame($rows, iterator_to_array($decoded->assignments(), false));
            self::refused($records);
            $observed = [];
            try {
                $codec->decode($records, 10000, 100000, observe: static function (array $row) use (&$observed): void {
                    $observed[] = $row;
                });
                self::fail('Accepted a late pattern failure with the observer installed.');
            } catch (UnexpectedValueException) {
                self::assertSame($rows, $observed);
            }
            self::assertSame('500', ini_set('pcre.backtrack_limit', '1000000'));
            self::assertFalse(CapturePattern::matches($late, $name));
            self::assertSame($records, iterator_to_array($codec->encode($codec->decode($records, 10000, 100000)), false));
        } finally {
            ini_set('pcre.backtrack_limit', $original);
        }
    }

    #[Test]
    #[TestWith(['patterns'])]
    #[TestWith(['exposes'])]
    #[TestWith(['exclude'])]
    #[TestWith(['exclude', false])]
    #[TestWith(['exposes', false])]
    #[TestWith(['exposes', true, true])]
    public function itDiscardsTheEntireAttemptOnALatePatternFailure(string $key, bool $hit = true, bool $literal = false): void
    {
        $source = self::source();
        $layer = ['name' => 'all', 'patterns' => [$hit ? 'App' : 'Other']];
        $patterns = ['App', str_repeat('A', 100000) . ($literal ? '' : '?')];
        if (@preg_match(CapturePattern::compile($patterns[1])->regex, 'App\A') !== false) {
            self::markTestSkipped('This PCRE build accepts the oversized pattern used to force a late compilation failure.');
        }
        $layer[$key] = $key === 'exclude' ? ['patterns' => $patterns] : $patterns;
        $policy = self::policy($source, [$layer]);
        $graph = self::graph(['App\A' => []]);
        $scope = new ProjectScopeJudgement();
        $binding = $policy->reset();
        self::assertNull($policy->captureAssignments($binding, $graph, $source, $scope, self::DISABLED, 10000, 10000000));
        self::assertNull($policy->captureAssignments($binding, $graph, $source, $scope, self::DISABLED, 10000, 10000000));
        self::assertNull($policy->getPreparedConfiguration());
    }

    #[Test]
    public function itPropagatesAConfigurationRefusalFromTheExternalReader(): void
    {
        $policy = self::policy(self::source(), [['name' => 'all', 'patterns' => ['**']]]);
        $graph = self::graph(['App\A' => [['Lib\Base', DependencyType::Extends]]]);
        $failure = ConfigurationRefusal::aboutCommandLineInput('--example', 'Reader rejected its input.');
        $reader = $this->createMock(ExternalSupertypeSourceInterface::class);
        $reader->method('isConfigured')->willReturn(true);
        $reader->expects(self::once())->method('supertypesOf')->willThrowException($failure);
        try {
            $policy->captureAssignments($policy->reset(), $graph, $reader, new ProjectScopeJudgement(), self::DISABLED, 1000, 10000);
            self::fail('An external refusal cannot be mistaken for an expansion limit.');
        } catch (ConfigurationRefusal $actual) {
            self::assertSame($failure, $actual);
        }
    }

    /** @param class-string<Throwable> $failure */
    #[Test]
    #[TestWith([ExternalAnswerUnavailable::class])]
    #[TestWith([LogicException::class])]
    public function itPropagatesReferenceFailures(string $failure): void
    {
        $source = self::source();
        $policy = self::policy($source, [['name' => 'all', 'patterns' => ['**']]]);
        $graph = self::graph(['App\A' => [['Lib\Base', DependencyType::Extends]]]);
        $reader = new class ($failure) implements ExternalSupertypeSourceInterface {
            /** @param class-string<Throwable> $failure */
            public function __construct(private string $failure) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                throw new $this->failure();
            }
        };
        $this->expectException($failure);
        $policy->captureAssignments($policy->reset(), $graph, $reader, new ProjectScopeJudgement(), self::DISABLED, 1000, 10000);
    }

    /**
     * @param list<SymbolPath> $paths
     *
     * @return array{object,array{prepared:bool,queried:bool,paths:list<SymbolPath>|null}}
     */
    private static function prepared(ArchitecturePolicy $policy, DependencyGraphInterface $graph, array $paths, ProjectScopeJudgement $scope): array
    {
        $binding = $policy->prepare($graph, $paths);
        $identity = new RuleExecutionIdentity();
        self::assertTrue($policy->startAssignmentSchedule($binding, $scope, 100));
        $policy->notJudgedWarning($scope);
        if ($policy->hasDeclaredLayers()) {
            $views = $policy->getPreparedConfiguration();
            self::assertNotNull($views);
            $walk = $views->beginEvidence($scope, $identity);
            self::assertNotNull($walk);
            $walk->beginClasses();
            foreach ($paths as $path) {
                self::assertTrue($walk->reservePath());
                $views->get('default')->registry()->resolveAll($path);
            }
            $walk->endClasses($paths);
            $walk->endEvidence();
        }
        $schedule = $policy->finishAssignmentSchedule($binding, $scope, $identity);
        self::assertNotNull($schedule);

        return [$binding, ['prepared' => true] + $schedule];
    }

    /** @param list<array<string,mixed>> $layers */
    private static function policy(ExternalSupertypeSourceInterface $source, array $layers): ArchitecturePolicy
    {
        $policy = new ArchitecturePolicy(install: $source);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($layers === [] ? [] : ['layers' => $layers])));

        return $policy;
    }

    /** @param array<string,list<array{string,DependencyType}>> $edges */
    private static function graph(array $edges): DependencyGraphInterface
    {
        $graph = AdjacencyGraphBuilder::typed($edges);
        $declarations = [];
        foreach (array_keys($edges) as $name) {
            $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString('a.php'), DeclarationOrdinal::fromRank(\count($declarations)));
            $declarations[] = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
        }

        return AdjacencyGraphBuilder::fromState(array_values($graph->getAllDependencies()), [], [], array_values($graph->getAllClasses()), $declarations);
    }

    private static function source(): ExternalSupertypeSourceInterface
    {
        return new class implements ExternalSupertypeSourceInterface {
            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                return ExternalSupertypes::notPlaced();
            }
        };
    }
}
