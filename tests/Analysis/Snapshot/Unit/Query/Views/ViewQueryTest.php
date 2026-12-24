<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Query\Views;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Snapshot\Query\Views\AssignmentSummary;
use Qualimetrix\Analysis\Snapshot\Query\Views\EvidenceLimit;
use Qualimetrix\Analysis\Snapshot\Query\Views\LayerDetails;
use Qualimetrix\Analysis\Snapshot\Query\Views\ViewQuery;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;
use UnexpectedValueException;

#[CoversClass(ViewQuery::class)]
#[CoversClass(AssignmentSummary::class)]
#[CoversClass(EvidenceLimit::class)]
#[CoversClass(LayerDetails::class)]
final class ViewQueryTest extends TestCase
{
    private const string ITEM = 'App\Sales\Item';
    private const string RAW = "Raw\\\xFF";
    private const array VIEWS = [
        'roles' => ['layers' => [
            ['name' => 'unknown', 'extends' => ['Lib\Absent']],
            [
                'name' => 'doubted', 'patterns' => ['App', 'Other'], 'suffix' => ['Item', 'Item'],
                'exclude' => ['extends' => ['Lib\Absent']], 'exposes' => ['Other', 'App'],
            ],
            ['name' => 'specific', 'patterns' => ['App\Sales']],
            ['name' => 'fallback', 'patterns' => ['**']],
            ['name' => 'late', 'patterns' => ['App'], 'exclude' => ['extends' => ['Lib\Absent']]],
            ['name' => 'also', 'suffix' => ['Item']],
            ['name' => 'excluded', 'patterns' => ['App'], 'exclude' => ['suffix' => ['Item']]],
        ]],
        'modules' => ['layers' => [
            ['name' => 'module-{m}', 'patterns' => ['App\{m}\**'], 'exposes' => [], 'exclude' => ['extends' => ['Lib\Absent']]],
            ['name' => 'one-{m}', 'patterns' => ['One\{m}\**']],
            ['name' => 'two-{m}', 'patterns' => ['Two\{m}\**']],
        ]],
        'empty' => ['layers' => [['name' => 'none-{m}', 'patterns' => ['Other\{m}\**']]]],
        'ancestry' => ['layers' => [['name' => 'maybe', 'extends' => ['Lib\Absent']]]],
    ];

    #[Test]
    public function itFiltersTheClassViewMatrixBeforeLimitingInOwnerOrder(): void
    {
        $facts = self::facts();
        $query = new ViewQuery();
        $page = $query->assignment($facts, null, null, 5)['assignments'];
        self::assertSame(['roles', 'modules', 'empty', 'ancestry', 'roles'], array_column($page['items'], 'view'));
        self::assertSame([self::ITEM, self::ITEM, self::ITEM, self::ITEM, self::RAW], array_column($page['items'], 'fqn'));
        self::assertSame(7, $page['omitted']);
        $filtered = $query->assignment($facts, self::RAW, null, 1)['assignments'];
        self::assertSame(self::RAW, $filtered['items'][0]['fqn']);
        self::assertSame(3, $filtered['omitted']);
        $view = $query->assignment($facts, null, 'ancestry', 3)['assignments'];
        self::assertSame([false, false, true], array_column($view['items'], 'edgeEndOnly'));
        self::assertSame(0, $view['omitted']);
        self::assertSame($page, $query->assignment($facts, null, null, 5)['assignments']);
    }

    #[Test]
    public function itKeepsTheAssignedAndFirstEstablishedMatchesDistinct(): void
    {
        $answer = (new ViewQuery())->assignment(self::facts(), self::ITEM, 'roles', 10);
        $row = $answer['assignments']['items'][0];
        self::assertNotNull($row['assigned']);
        self::assertSame('doubted', $row['assigned']['layer']);
        self::assertSame([
            ['kind' => 'pattern', 'value' => 'App'],
            ['kind' => 'suffix', 'value' => 'Item'],
        ], $row['assigned']['criteria']['items']);
        self::assertSame('specific', $row['firstEstablished']);
        self::assertSame('specific', $row['shadowedBy']);
        self::assertSame(['specific', 'late'], array_column($row['contendingMatches']['items'], 'layer'));
        self::assertSame(['fallback', 'also'], array_column($row['shadowed']['items'], 'layer'));
        self::assertSame([2, 4], array_column($row['shadowed']['items'], 'position'));
        self::assertSame(['narrower-declared-first', 'non-pattern-precedence'], array_column($row['shadowed']['items'], 'exemption'));
        self::assertSame(['unknown', 'doubted'], $row['undecided']['items']);
        self::assertSame(['unknown', 'doubted', 'specific'], $row['contenders']['items']);
        self::assertSame(['doubted', 'late'], $row['unansweredExcludes']['items']);
        self::assertSame(['excluded'], $row['excluded']['items']);
        self::assertSame(['Lib\Base'], $row['chainStopsAt']['items']);
    }

    #[Test]
    public function itKeepsEveryAlternativeAndExposureInOrderIncludingDuplicatesAndFailures(): void
    {
        $answer = (new ViewQuery())->explain(self::facts(), self::ITEM, 'roles', 10);
        $layers = $answer['layers']['items'];
        self::assertSame('Undecidable', $layers[0]['positive']);
        self::assertSame(['extends'], $layers[0]['positiveCriteria']['undecidable']['items']);
        $why = $layers[1];
        self::assertTrue($why['matched']);
        self::assertTrue($why['undecided']);
        self::assertTrue($why['exclusionApplied']);
        self::assertSame('Undecidable', $why['exclusion']);
        self::assertNotNull($why['exclusionCriteria']);
        self::assertSame(['extends'], $why['exclusionCriteria']['undecidable']['items']);
        $alternatives = $why['alternatives']['items'];
        self::assertSame(['App', 'Other', 'Item', 'Item', 'Lib\Absent'], array_column($alternatives, 'value'));
        self::assertSame([0, 1, 0, 1, 0], array_column($alternatives, 'position'));
        self::assertSame('exclude', $alternatives[4]['side']);
        self::assertSame(['Matches', 'DoesNotMatch', 'Matches', 'Matches', 'Undecidable'], array_column($alternatives, 'outcome'));
        self::assertSame([false, true], array_column($why['exposures']['items'], 'matches'));
        self::assertTrue($why['exposed']);
        self::assertFalse($layers[2]['exposureDeclared']);
        self::assertTrue($layers[6]['excluded']);
        self::assertFalse($layers[6]['matched']);
        self::assertArrayNotHasKey('context', $answer);
    }

    #[Test]
    public function itReportsTheOmissionsOfEachNestedListIndependently(): void
    {
        $query = new ViewQuery();
        $facts = self::facts();
        $answer = $query->explain($facts, self::ITEM, 'roles', 1);
        self::assertSame(6, $answer['layers']['omitted']);
        $assignment = $answer['assignment'];
        self::assertNotNull($assignment['assigned']);
        self::assertSame(1, $assignment['assigned']['criteria']['omitted']);
        self::assertSame(1, $assignment['contendingMatches']['omitted']);
        self::assertSame(1, $assignment['shadowed']['omitted']);
        self::assertSame(1, $assignment['unansweredExcludes']['omitted']);
        self::assertSame(['items' => ['unknown'], 'omitted' => 2], $assignment['contenders']);
        $why = $query->explain($facts, self::ITEM, 'roles', 2)['layers']['items'][1];
        self::assertSame(3, $why['alternatives']['omitted']);
        self::assertCount(2, $why['alternatives']['items']);
        $module = $query->explain($facts, self::ITEM, 'modules', 1);
        self::assertSame(['items' => ['one-{m}'], 'omitted' => 1], $module['emptyTemplates']);
        self::assertTrue($module['assignment']['provisional']);
        self::assertSame('module-{m}', $module['layers']['items'][0]['declaration']);
        self::assertTrue($module['layers']['items'][0]['exposureDeclared']);
        self::assertFalse($module['layers']['items'][0]['exposed']);
    }

    #[Test]
    public function itGroupsByPossibleOwnersOnlyAndRetainsUncertaintyForASingleCandidate(): void
    {
        $query = new ViewQuery();
        $facts = self::facts();
        $roles = iterator_to_array($query->groupings($facts, 'roles'));
        self::assertSame(['unknown', 'doubted', 'specific'], $roles[self::ITEM]['groups']);
        self::assertSame(['fallback'], $roles[self::RAW]['groups']);
        $ancestry = iterator_to_array($query->groupings($facts, 'ancestry'));
        self::assertSame(['groups' => ['maybe'], 'uncertain' => true, 'provisional' => false], $ancestry[self::ITEM]);
        self::assertSame(['groups' => [], 'uncertain' => false, 'provisional' => false], $ancestry[self::RAW]);
        self::assertSame(['maybe'], $ancestry['Lib\Base']['groups']);
        self::assertTrue(iterator_to_array($query->groupings($facts, 'modules'))[self::ITEM]['provisional']);
    }

    #[Test]
    public function itSeparatesNoViewsFromAnEmptyExpansionAndAnUnansweredLayer(): void
    {
        $query = new ViewQuery();
        self::assertSame(
            ['hasViews' => false, 'assignments' => ['items' => [], 'omitted' => 0]],
            $query->assignment(self::facts([]), self::ITEM, null, 1),
        );
        $facts = self::facts();
        $empty = $query->explain($facts, self::ITEM, 'empty', 1);
        self::assertTrue($empty['assignment']['hasLayers']);
        self::assertNull($empty['assignment']['assigned']);
        self::assertSame([], $empty['layers']['items']);
        self::assertSame(['none-{m}'], $empty['emptyTemplates']['items']);
        $unknown = $query->explain($facts, self::ITEM, 'ancestry', 1)['assignment'];
        self::assertNull($unknown['assigned']);
        self::assertSame(['maybe'], $unknown['undecided']['items']);
        $this->expectException(UnexpectedValueException::class);
        $query->assignment($facts, 'Missing', 'empty', 1);
    }

    #[Test]
    public function itNamesTheBindingsEarlierLayersAbsorbed(): void
    {
        $facts = self::facts(['roles' => ['layers' => [
            ['name' => 'sales', 'patterns' => ['App\Sales']],
            ['name' => '{m}-rest', 'patterns' => ['App\{m}\**']],
        ]]]);
        $sales = [['name' => 'Sales-rest', 'template' => '{m}-rest', 'takenBy' => ['items' => ['sales'], 'omitted' => 0]]];
        self::assertSame(['items' => $sales, 'omitted' => 0], (new ViewQuery())->explain($facts, self::ITEM, 'roles', 1)['absorbedBindings']);
    }

    #[Test]
    public function itRejectsANonPositiveLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ViewQuery())->assignment(self::facts(), null, null, 0);
    }

    /** @param array<string,mixed> $views */
    private static function facts(array $views = self::VIEWS): AssignmentEvidence
    {
        $source = self::createStub(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $source->method('supertypesOf')->willReturn(ExternalSupertypes::notPlaced());
        $policy = new ArchitecturePolicy(install: $source);
        $document = ArchitectureDocument::file($views === [] ? [] : ['views' => $views]);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved($document));
        $graph = AdjacencyGraphBuilder::typed([self::ITEM => [['Lib\Base', DependencyType::Extends]], self::RAW => []]);
        $declarations = [];
        foreach ([self::ITEM, self::RAW] as $rank => $name) {
            $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString('a.php'), DeclarationOrdinal::fromRank($rank));
            $declarations[] = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
        }
        $facts = $policy->captureAssignments(
            $policy->reset(),
            AdjacencyGraphBuilder::fromState(array_values($graph->getAllDependencies()), [], [], array_values($graph->getAllClasses()), $declarations),
            $source,
            new ProjectScopeJudgement(),
            ['prepared' => false, 'queried' => false, 'paths' => null],
            100000,
            1000000,
        );
        self::assertNotNull($facts);

        return $facts;
    }
}
