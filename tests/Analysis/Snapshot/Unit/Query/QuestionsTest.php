<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Query;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Snapshot\Query\Graph\Grouping;
use Qualimetrix\Analysis\Snapshot\Query\Graph\NameHints;
use Qualimetrix\Analysis\Snapshot\Query\Graph\QuestionNames;
use Qualimetrix\Analysis\Snapshot\Query\Questions;
use Qualimetrix\Analysis\Snapshot\Query\Views\ViewQuery;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

#[CoversClass(Questions::class)]
#[CoversClass(QuestionNames::class)]
#[CoversClass(Grouping::class)]
#[CoversClass(NameHints::class)]
final class QuestionsTest extends TestCase
{
    private const string FIRST = 'Web\Api\FirstController';
    private const string SECOND = 'Web\Admin\SecondController';
    private const string READER = 'Core\Query\FilterExpressionReader';
    private const string TOKEN = 'Core\Tokens\FilterToken';
    private const array LAYERS = [
        ['name' => 'web', 'patterns' => ['Web']],
        ['name' => 'module-{area}', 'patterns' => ['Core\{area}\**'], 'exclude' => ['extends' => ['Lib\Absent']]],
        ['name' => 'fallback', 'patterns' => ['Core']],
        ['name' => 'box-{id}', 'patterns' => ['Box\{id}\**']],
        ['name' => 'pending', 'pending' => true, 'patterns' => ['Future']],
    ];

    private GraphObservation $graph;
    private AssignmentEvidence $facts;

    protected function setUp(): void
    {
        $this->graph = self::graph();
        $this->facts = $this->assignments(['views' => ['design' => ['layers' => self::LAYERS]]]);
    }

    #[Test]
    public function itExcludesOnlyTheKindsAdmittedByEachMarkedTarget(): void
    {
        $this->graph = self::graph(true);
        $layers = [self::LAYERS[0], ['name' => 'core', 'patterns' => ['Core']], self::LAYERS[3]];
        $mark = ['target' => 'core', 'allow_cycle' => true];
        $section = ['views' => ['design' => [
            'layers' => $layers,
            'allow' => ['web' => [$mark + ['relations' => ['new']], $mark + ['relations' => ['static_access']]]],
        ]]];
        $this->facts = $this->assignments($section);
        $policy = (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section))->views->get('design')->policy();
        $names = new QuestionNames($this->graph->input->canonicalByFold, $this->graph->statusByFold, 1);
        $marked = Grouping::resolve($this->facts, $names, 'view:design')->returnMarks();
        foreach (DependencyType::cases() as $type) {
            self::assertSame($policy->allowsReturn('web', 'core', $type), $marked('web', 'core', $type->value));
            self::assertFalse($marked('core', 'web', $type->value));
        }
        $args = ['level' => 'view:design', 'proposeCut' => 'WEB'];
        $proposal = $this->ask('cycles', $args);
        self::assertSame('proposed', $proposal['outcome']);
        self::assertSame(3, $proposal['excludedReferences']);
        $excluded = $proposal['excluded']['items'][0];
        self::assertSame([2, ['new'], 5], [$excluded['classPairs'], $excluded['kinds'], $excluded['example']['line']]);
        self::assertCount(4, $this->ask('edges', ['view' => 'design', 'from' => 'web', 'to' => 'core'])['items']);
        self::assertSame(['classPairs' => 1, 'references' => 1], $proposal['cost']);
        $cut = $proposal['cut']['items'][0];
        self::assertSame(['web', ['instanceof'], 9], [$cut['from'], $cut['kinds'], $cut['example']['line']]);
        $this->facts = $this->assignments(['views' => ['design' => ['layers' => $layers, 'allow' => ['web' => [$mark]]]]]);
        $empty = $this->ask('cycles', $args, 1);
        self::assertSame('nothing_to_propose', $empty['outcome']);
        self::assertSame(4, $empty['excludedReferences']);
        self::assertSame(1, $empty['excluded']['items'][0]['kindsOmitted']);
        self::assertArrayNotHasKey('cost', $empty);
        self::assertCount(1, $this->ask('cycles', ['level' => 'view:design'])['items']);
    }

    #[Test]
    public function itCarriesDoubtsIntoAnEmptyCutQuestion(): void
    {
        $answer = $this->ask('cycles', ['level' => 'view:design', 'proposeCut' => 'web']);
        self::assertSame('no_cycle', $answer['outcome']);
        self::assertTrue($answer['uncertain']);
        self::assertTrue($answer['provisional']);
    }

    #[Test]
    public function itResolvesCanonicalAndUniqueShortNamesForDirectedQueries(): void
    {
        $answer = $this->ask('dependents', ['class' => 'filterexpressionreader']);
        self::assertSame([self::SECOND, self::FIRST], array_column($answer['items'], 'name'));
        self::assertSame([4, 8], array_column($answer['items'][1]['members'][0]['sites'], 'line'));
        $token = $this->ask('dependents', ['class' => '\CORE\Tokens\filtertoken']);
        self::assertSame([self::READER], array_column($token['items'], 'name'));
        $dependencies = $this->ask('deps', ['class' => 'FirstController', 'depth' => 2, 'kind' => 'new']);
        self::assertSame([self::READER, self::TOKEN], array_column($dependencies['items'], 'name'));
        self::assertSame(2, $dependencies['items'][1]['members'][0]['depth']);
        $path = $this->ask('path', ['from' => 'firstcontroller', 'to' => 'FilterToken', 'maxPaths' => 1]);
        self::assertSame([self::READER, self::TOKEN], array_column($path['items'][0]['steps'], 'to'));
        self::assertSame([], $this->ask('path', ['from' => 'Isolate', 'to' => 'FilterToken'])['items']);
        self::assertSame([], $this->ask('path', ['from' => 'Isolate', 'to' => 'Empty\ISOLATE'])['items'][0]['steps']);
    }

    #[Test]
    public function itBindsNamespaceDepthWithoutIncludingAClassSegment(): void
    {
        $grouped = $this->ask('dependents', ['class' => self::READER, 'groupBy' => 'namespace:1']);
        self::assertSame(['Web'], array_column($grouped['items'], 'name'));
        self::assertSame([self::SECOND, self::FIRST], array_column($grouped['items'][0]['members'], 'class'));
        $deep = $this->ask('dependents', ['class' => self::READER, 'groupBy' => 'namespace:99']);
        self::assertSame(['Web\Admin', 'Web\Api'], array_column($deep['items'], 'name'));
        $global = $this->ask('deps', ['class' => self::TOKEN, 'groupBy' => 'namespace:1']);
        self::assertSame(['(global)'], array_column($global['items'], 'name'));
        $edges = $this->ask('edges', ['from' => 'web\API', 'to' => 'Core\Query', 'groupBy' => 'namespace:2']);
        self::assertSame([4, 8], array_column($edges['items'], 'line'));
        self::assertFalse($edges['uncertain']);
    }

    #[Test]
    public function itCarriesContendersAndExpansionUncertaintyThroughGraphGrouping(): void
    {
        $result = $this->ask('deps', ['class' => self::FIRST, 'groupBy' => 'view:design'], 1);
        self::assertSame('fallback', $result['items'][0]['name']);
        self::assertSame(1, $result['omitted']);
        self::assertTrue($result['uncertain']);
        self::assertTrue($result['provisional']);
        $edges = $this->ask('edges', ['view' => 'design', 'from' => 'web', 'to' => 'module-query']);
        self::assertSame([5, 4, 8], array_column($edges['items'], 'line'));
        self::assertSame([true, true, true], array_column($edges['items'], 'uncertain'));
        self::assertTrue($edges['provisional']);
        $empty = $this->ask('edges', ['view' => 'design', 'from' => 'web', 'to' => 'pending']);
        self::assertSame([], $empty['items']);
        self::assertTrue($empty['uncertain']);
        self::assertSame([], $this->ask('edges', ['view' => 'design', 'from' => 'box-ABC', 'to' => 'web'])['items']);
    }

    #[Test]
    public function itStatesWhatTheMatrixLeavesOutOfItsCounts(): void
    {
        $matrix = $this->ask('edges', ['view' => 'design']);
        self::assertSame([], $matrix['crossings']['items']);
        self::assertTrue($matrix['uncertain']);
        // Six declared classes match no layer; the reader's owner is undecided.
        self::assertSame(7, $matrix['unassignedClasses']);
        self::assertSame(1, $matrix['externalReferences']);
        $namespaces = $this->ask('edges', ['groupBy' => 'namespace:1']);
        self::assertSame([['Core', '(global)'], ['Core', 'Web'], ['Web', 'Core']], array_map(static fn(array $row): array => [$row['from'], $row['to']], $namespaces['crossings']['items']));
        self::assertSame(0, $namespaces['unassignedClasses']);
        self::assertSame(1, $namespaces['externalReferences']);
    }

    #[Test]
    public function itUsesTheSelectedCycleLevel(): void
    {
        $classes = $this->ask('cycles', ['level' => 'class']);
        self::assertSame([self::READER, self::FIRST], $classes['items'][0]['members']);
        self::assertFalse($classes['uncertain']);
        $namespaces = $this->ask('cycles', ['level' => 'namespace:1']);
        self::assertSame(['Core', 'Web'], $namespaces['items'][0]['members']);
        $layers = $this->ask('cycles', ['level' => 'view:design']);
        self::assertSame([], $layers['items']);
        self::assertTrue($layers['uncertain']);
        self::assertTrue($layers['provisional']);
    }

    #[Test]
    public function itKeepsReachedClassesWithNoAssignedGroupAndTheirSites(): void
    {
        $answer = $this->ask('deps', ['class' => self::TOKEN, 'groupBy' => 'view:design']);
        self::assertSame([null], array_column($answer['items'], 'name'));
        self::assertNotEmpty($answer['items'][0]['members'][0]['sites']);
    }

    #[Test]
    public function itReturnsTheViewAnswersDirectlyIncludingEmptyViewsAndEdgeEnds(): void
    {
        $views = new ViewQuery();
        self::assertSame($views->assignment($this->facts, null, null, 2), $this->ask('assignment', [], 2));
        self::assertSame(
            $views->explain($this->facts, self::READER, 'design', 3),
            $this->ask('explain', ['class' => 'FilterExpressionReader', 'view' => 'design'], 3),
        );
        $end = $this->ask('assignment', ['class' => 'lib\base', 'view' => 'design']);
        self::assertTrue($end['assignments']['items'][0]['edgeEndOnly']);
        $empty = Questions::ask($this->graph, $this->assignments([]), 'assignment', ['class' => self::FIRST], 1);
        self::assertSame(['hasViews' => false, 'assignments' => ['items' => [], 'omitted' => 0]], $empty);
    }

    #[Test]
    public function itKeepsByteSpellingsAndDoesNotInventANamespaceForAGlobalName(): void
    {
        $raw = $this->ask('assignment', ['class' => "RAW\\\xFF"]);
        self::assertSame("Raw\\\xFF", $raw['assignments']['items'][0]['fqn']);
        $global = $this->ask('path', ['from' => 'globalclass', 'to' => '\GlobalClass']);
        self::assertSame('GlobalClass', $global['items'][0]['from']);
        self::assertSame([], $global['items'][0]['steps']);
        $explicit = $this->ask('edges', ['from' => 'firstcontroller', 'to' => self::READER], 1);
        self::assertSame(1, $explicit['omitted']);
        self::assertSame('a.php', $explicit['items'][0]['file']);
    }

    #[Test]
    #[TestWith(['App\Fo', 'App\Foo'])]
    #[TestWith(['\App\Fo', 'App\Foo'])]
    #[TestWith(['\Fo', 'Foo'])]
    #[TestWith(['Fo', 'ZApp\Fo'])]
    public function itRanksQualifiedClassHintsWithoutTheLeadingSeparator(string $written, string $closest): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Closest names: ' . $closest . '.');
        (new NameHints(1))->unknown('class', $written, ['App\Foo', 'ZApp\Fo', 'Foo']);
    }

    #[Test]
    public function itOrdersTiedSuggestionsByNameAndNeverSuggestsAnUnresolvedEndpoint(): void
    {
        try {
            $this->ask('dependents', ['class' => 'Thng'], 2);
            self::fail('Expected an unknown short name.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('Alpha\Thing, Zed\Thing', $error->getMessage());
        }
        try {
            $this->ask('deps', ['class' => 'Lib\Bas']);
            self::fail('Expected an unknown fully qualified name.');
        } catch (InvalidArgumentException $error) {
            self::assertStringNotContainsString('Lib\Base', $error->getMessage());
        }
    }

    /** @param array<string,mixed> $arguments */
    #[Test]
    #[TestWith(['deps', ['class' => 'FilterTokn'], 'Unknown class', self::TOKEN])]
    #[TestWith(['path', ['from' => 'Isolate', 'to' => 'thing'], 'Ambiguous class', 'Alpha\Thing'])]
    #[TestWith(['assignment', ['class' => 'Thing'], 'Ambiguous class', 'Alpha\Thing'])]
    #[TestWith(['assignment', ['view' => 'desgn'], 'Unknown view', 'design'])]
    #[TestWith(['assignment', ['view' => 'DESIGN'], 'Unknown view', 'design'])]
    #[TestWith(['cycles', ['level' => 'view:desgn'], 'Unknown view', 'design'])]
    #[TestWith(['cycles', ['level' => 'view:design', 'proposeCut' => 'box-abc'], 'Ambiguous group', 'box-ABC'])]
    #[TestWith(['cycles', ['level' => 'namespace:1', 'proposeCut' => 'Wb'], 'Unknown group', 'Web'])]
    #[TestWith(['edges', ['from' => 'web', 'to' => 'pendin', 'view' => 'design'], 'Unknown group', 'pending'])]
    #[TestWith(['edges', ['from' => 'box-abc', 'to' => 'web', 'view' => 'design'], 'Ambiguous group', 'box-ABC'])]
    #[TestWith(['edges', ['from' => 'Wb', 'to' => 'Core', 'groupBy' => 'namespace:1'], 'Unknown group', 'Web'])]
    public function itBoundsClosestNamesWithoutResolvingAmbiguityByPreviewLimit(string $question, array $arguments, string $reason, string $first): void
    {
        try {
            $this->ask($question, $arguments, 1);
            self::fail('Expected unresolved name.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
            self::assertStringContainsString($first, $e->getMessage());
            self::assertStringNotContainsString(',', $e->getMessage());
            self::assertStringNotContainsString('Lib\Base', $e->getMessage());
        }
    }

    /**
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    private function ask(string $question, array $arguments, int $limit = 50): array
    {
        return Questions::ask($this->graph, $this->facts, $question, $arguments, $limit);
    }

    /** @param array<string,mixed> $section */
    private function assignments(array $section): AssignmentEvidence
    {
        $source = self::createStub(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $source->method('supertypesOf')->willReturn(ExternalSupertypes::notPlaced());
        $policy = new ArchitecturePolicy(install: $source);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section)));
        $facts = $policy->captureAssignments(
            $policy->reset(),
            $this->graph->graph(),
            $source,
            new ProjectScopeJudgement(),
            ['prepared' => false, 'queried' => false, 'paths' => null],
            100000,
            1000000,
        );
        self::assertNotNull($facts);

        return $facts;
    }

    private static function graph(bool $mixed = false): GraphObservation
    {
        $names = [
            self::FIRST, self::SECOND, self::READER, self::TOKEN, 'Empty\Isolate', 'Zed\Thing', 'Alpha\Thing',
            'Box\ABC\One', 'Box\Abc\Two', 'GlobalClass', 'Other\GlobalClass', "Raw\\\xFF",
        ];
        $declarations = $paths = [];
        foreach ($names as $rank => $name) {
            $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString('a.php'), DeclarationOrdinal::fromRank($rank));
            $paths[$name] = $path;
            $declarations[] = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
        }
        $edges = [];
        foreach ([
            [self::FIRST, self::READER, 8], [self::SECOND, self::READER, 5], [self::FIRST, self::READER, 4],
            [self::READER, self::TOKEN, 12], [self::READER, self::FIRST, 15], [self::TOKEN, 'GlobalClass', 18],
        ] as [$from, $to, $line]) {
            $source = $paths[$from];
            $edges[] = Dependency::ofKind($source, new LogicalClassPath(SymbolPath::fromClassFqn($to)), DependencyType::New_, new DependencyLocation($source->file, $line));
        }
        $reader = $paths[self::READER];
        if ($mixed) {
            $edges[] = Dependency::ofKind($paths[self::FIRST], new LogicalClassPath(SymbolPath::fromClassFqn(self::READER)), DependencyType::Instanceof_, new DependencyLocation($reader->file, 9));
            $edges[] = Dependency::ofKind($reader, new LogicalClassPath(SymbolPath::fromClassFqn(self::FIRST)), DependencyType::New_, new DependencyLocation($reader->file, 15));
        }
        $edges[] = Dependency::ofClassLike($reader, new LogicalClassPath(SymbolPath::fromClassFqn('Lib\Base')), DependencyType::Extends, new DependencyLocation($reader->file, 11), false, false);
        $resolver = new UnplacedExternalClassSpelling();
        $input = (new DependencyGraphBuilder($resolver))->buildObserved($edges, $declarations)->input;
        self::assertNotNull($input);
        $graph = GraphObservation::capture($input, $resolver, 100000, 1000000);
        self::assertNotNull($graph);

        return $graph;
    }
}
