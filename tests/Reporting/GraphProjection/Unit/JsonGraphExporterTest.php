<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\GraphProjection\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\TypeShape;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraph;
use Qualimetrix\Analysis\Evidence\DependencyModel\NamespaceCouplings;
use Qualimetrix\Analysis\Evidence\DependencyModel\Projection\OrdinaryGraph;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Reporting\GraphProjection\JsonGraphExporter;
use Qualimetrix\Reporting\Publication\PublishedUtf8;
use Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub;

final class JsonGraphExporterTest extends TestCase
{
    #[Test]
    public function itExportsValidJson(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\ServiceA'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\ServiceB')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new JsonGraphExporter();
        $json = $exporter->export($graph);

        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

        self::assertIsArray($data);
        self::assertArrayHasKey('meta', $data);
        self::assertArrayHasKey('statistics', $data);
        self::assertArrayHasKey('nodes', $data);
        self::assertArrayHasKey('edges', $data);
    }

    #[Test]
    public function itHasMetaSection(): void
    {
        $graph = $this->createGraph([]);
        $exporter = new JsonGraphExporter();
        $data = $this->decode($exporter->export($graph));

        self::assertSame('1.0.0', $data['meta']['version']);
        self::assertSame('qmx', $data['meta']['package']);
        self::assertArrayHasKey('timestamp', $data['meta']);
    }

    #[Test]
    public function itCarriesTheDocumentationAddresses(): void
    {
        $graph = $this->createGraph([]);
        $exporter = new JsonGraphExporter();
        $data = $this->decode($exporter->export($graph));

        self::assertSame(
            ['version', 'package', 'timestamp', 'docs', 'llmsTxt'],
            array_keys($data['meta']),
        );
        self::assertSame(ProductIdentity::docsUrl(), $data['meta']['docs']);
        self::assertSame(ProductIdentity::llmsTxtUrl(), $data['meta']['llmsTxt']);
    }

    #[Test]
    public function itHasStatisticsSection(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\ServiceA'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\ServiceB')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\ServiceB'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\ServiceC')),
                DependencyType::New_,
                new Location(RelativePath::fromString('test/file.php'), 20),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new JsonGraphExporter();
        $json = $exporter->export($graph);
        $data = $this->decode($json);

        self::assertSame(3, $data['statistics']['nodeCount']);
        self::assertSame(2, $data['statistics']['edgeCount']);
    }

    #[Test]
    public function itIncludesFqnAndNamespaceInNodes(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Service\\UserService'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Repository\\UserRepository')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new JsonGraphExporter();
        $data = $this->decode($exporter->export($graph));

        self::assertCount(2, $data['nodes']);

        // Nodes are sorted by FQN
        self::assertSame('App\\Repository\\UserRepository', $data['nodes'][0]['fqn']);
        self::assertSame('App\\Repository', $data['nodes'][0]['namespace']);
        self::assertSame('App\\Service\\UserService', $data['nodes'][1]['fqn']);
        self::assertSame('App\\Service', $data['nodes'][1]['namespace']);
    }

    #[Test]
    public function itAggregatesEdges(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\ServiceA'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\ServiceB')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\ServiceA'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\ServiceB')),
                DependencyType::New_,
                new Location(RelativePath::fromString('test/file.php'), 20),
            ),
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\ServiceA'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\ServiceB')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file2.php'), 5),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new JsonGraphExporter();
        $json = $exporter->export($graph);
        $data = $this->decode($json);

        // Should be aggregated into one edge
        self::assertSame(1, $data['statistics']['edgeCount']);
        self::assertCount(1, $data['edges']);

        $edge = $data['edges'][0];
        self::assertSame('App\\ServiceA', $edge['from']);
        self::assertSame('App\\ServiceB', $edge['to']);
        self::assertSame(['new', 'type_hint'], $edge['types']); // sorted alphabetically
        self::assertMatchesRegularExpression('/"shape":\s*\{\}/', $json);
        self::assertSame(3, $edge['count']);
    }

    #[Test]
    public function itPreservesTypeAndShapeAssociationsOnAggregatedEdges(): void
    {
        $source = DeclarationPath::of(
            SymbolPath::fromClassFqn('App\\ServiceA'),
            RelativePath::fromString('test.php'),
            DeclarationOrdinal::fromRank(0),
        );
        $target = new LogicalClassPath(SymbolPath::fromClassFqn('App\\ServiceB'));
        $location = new Location(RelativePath::fromString('test.php'), 10);
        $graph = $this->createGraph([
            Dependency::ofType($source, $target, DependencyType::TypeHint, $location, TypeShape::Union),
            Dependency::ofType($source, $target, DependencyType::PropertyType, $location, TypeShape::Nullable),
            Dependency::ofKind($source, $target, DependencyType::New_, $location),
        ]);

        $edge = $this->decode((new JsonGraphExporter())->export($graph))['edges'][0];

        self::assertSame([
            'property_type' => ['nullable'],
            'type_hint' => ['union'],
        ], $edge['shape']);
    }

    #[Test]
    public function itSortsEdgesByFromThenTo(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Z'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\A')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\A'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Z')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 20),
            ),
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\A'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\B')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 30),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new JsonGraphExporter();
        $data = $this->decode($exporter->export($graph));

        self::assertSame('App\\A', $data['edges'][0]['from']);
        self::assertSame('App\\B', $data['edges'][0]['to']);
        self::assertSame('App\\A', $data['edges'][1]['from']);
        self::assertSame('App\\Z', $data['edges'][1]['to']);
        self::assertSame('App\\Z', $data['edges'][2]['from']);
        self::assertSame('App\\A', $data['edges'][2]['to']);
    }

    #[Test]
    public function itHandlesEmptyGraph(): void
    {
        $graph = $this->createGraph([]);
        $exporter = new JsonGraphExporter();
        $data = $this->decode($exporter->export($graph));

        self::assertSame(0, $data['statistics']['nodeCount']);
        self::assertSame(0, $data['statistics']['edgeCount']);
        self::assertSame([], $data['nodes']);
        self::assertSame([], $data['edges']);
    }

    #[Test]
    public function itFiltersIncludeNamespaces(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Service\\Foo'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Service\\Bar')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Tests\\FooTest'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Service\\Foo')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 20),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new JsonGraphExporter(includeNamespaces: [NamespacePatternStub::subtree('App\\Service')]);
        $data = $this->decode($exporter->export($graph));

        self::assertSame(2, $data['statistics']['nodeCount']);
        $fqns = array_column($data['nodes'], 'fqn');
        self::assertContains('App\\Service\\Foo', $fqns);
        self::assertContains('App\\Service\\Bar', $fqns);
        self::assertNotContains('App\\Tests\\FooTest', $fqns);

        // Only edge within included namespace should be present
        self::assertSame(1, $data['statistics']['edgeCount']);
    }

    #[Test]
    public function itFiltersExcludeNamespaces(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Service\\Foo'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Service\\Bar')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Tests\\FooTest'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Service\\Foo')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 20),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new JsonGraphExporter(excludeNamespaces: [NamespacePatternStub::subtree('App\\Tests')]);
        $data = $this->decode($exporter->export($graph));

        $fqns = array_column($data['nodes'], 'fqn');
        self::assertNotContains('App\\Tests\\FooTest', $fqns);
        self::assertSame(1, $data['statistics']['edgeCount']);
    }

    #[Test]
    public function itFiltersEdgesWhenNodesAreFiltered(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Service\\Foo'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Tests\\FooTest')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new JsonGraphExporter(excludeNamespaces: [NamespacePatternStub::subtree('App\\Tests')]);
        $data = $this->decode($exporter->export($graph));

        // Edge should not appear because target node is filtered out
        self::assertSame(0, $data['statistics']['edgeCount']);
        self::assertSame([], $data['edges']);
    }

    #[Test]
    public function itPreservesAllDependencyTypes(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Foo'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Bar')),
                DependencyType::Extends,
                new Location(RelativePath::fromString('test/file.php'), 1),
            ),
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Foo'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Bar')),
                DependencyType::Implements,
                new Location(RelativePath::fromString('test/file.php'), 2),
            ),
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Foo'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Bar')),
                DependencyType::StaticCall,
                new Location(RelativePath::fromString('test/file.php'), 3),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new JsonGraphExporter();
        $data = $this->decode($exporter->export($graph));

        $edge = $data['edges'][0];
        self::assertSame(['extends', 'implements', 'static_call'], $edge['types']);
        self::assertSame(3, $edge['count']);
    }

    #[Test]
    public function itPublishesAnAttributeArgumentKindBesideTheSameTargetsCodeKind(): void
    {
        $source = DeclarationPath::of(SymbolPath::fromClassFqn('App\\Entity'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $target = new LogicalClassPath(SymbolPath::fromClassFqn('App\\Repository'));
        $graph = $this->createGraph([
            Dependency::ofKind($source, $target, DependencyType::AttributeArgument, new Location(RelativePath::fromString('test.php'), 3)),
            Dependency::ofKind($source, $target, DependencyType::New_, new Location(RelativePath::fromString('test.php'), 7)),
        ]);

        $edge = $this->decode((new JsonGraphExporter())->export($graph))['edges'][0];

        self::assertSame(['attribute_argument', 'new'], $edge['types']);
        self::assertSame([], $edge['shape']);
        self::assertSame(2, $edge['count']);
    }

    /**
     * `nikic/php-parser` accepts a byte like 0xFF inside an identifier, so a
     * symbol name reaching this exporter need not be valid UTF-8. Before this
     * repair, `export()` let `json_encode`'s `JSON_THROW_ON_ERROR` throw
     * `Malformed UTF-8 characters` uncaught — `graph:export --format=json`
     * crashed with exit code 1 on an otherwise complete analysis.
     */
    #[Test]
    public function itRepairsInvalidUtf8InAClassNameInsteadOfFailing(): void
    {
        $broken = "Bad\xFFClass";
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\' . $broken), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Good')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new JsonGraphExporter();
        $json = $exporter->export($graph);

        self::assertTrue(mb_check_encoding($json, 'UTF-8'), 'the exported document is valid UTF-8');
        $data = $this->decode($json);
        self::assertGreaterThanOrEqual(1, $data['invalidUtf8Replaced'] ?? 0);
        self::assertStringContainsString(
            "Bad%FFClass",
            (string) json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * The legitimate case next to the repaired one: nothing in the document
     * needed repairing, so the repair mark must not appear.
     */
    #[Test]
    public function itAddsNoRepairMarkWhenTheInputIsValid(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Good'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Better')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new JsonGraphExporter();
        $data = $this->decode($exporter->export($graph));

        self::assertArrayNotHasKey(PublishedUtf8::REPAIR_KEY, $data);
    }

    #[Test]
    public function itOutputsPrettyPrintedJson(): void
    {
        $graph = $this->createGraph([]);
        $exporter = new JsonGraphExporter();
        $json = $exporter->export($graph);

        // Pretty-printed JSON contains newlines and indentation
        self::assertStringContainsString("\n", $json);
        self::assertStringContainsString('    ', $json);
        // Ends with newline
        self::assertStringEndsWith("\n", $json);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        return json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<Dependency> $dependencies
     */
    private function createGraph(array $dependencies): DependencyGraph
    {
        $bySource = [];
        $byTarget = [];
        /** @var array<string, SymbolPath> $classMap */
        $classMap = [];
        /** @var array<string, SymbolPath> $namespaceMap */
        $namespaceMap = [];

        foreach ($dependencies as $dep) {
            $source = $dep->sourceLogical();
            $target = $dep->targetLogical();
            $sourceKey = $source->toCanonical();
            $targetKey = $target->toCanonical();

            if (!isset($bySource[$sourceKey])) {
                $bySource[$sourceKey] = [];
            }
            $bySource[$sourceKey][] = $dep;

            if (!isset($byTarget[$targetKey])) {
                $byTarget[$targetKey] = [];
            }
            $byTarget[$targetKey][] = $dep;

            $classMap[$sourceKey] = $source;
            $classMap[$targetKey] = $target;

            $sourceNs = $source->namespace;
            $targetNs = $target->namespace;

            if ($sourceNs !== null) {
                $nsPath = SymbolPath::forNamespace($sourceNs);
                $namespaceMap[$nsPath->toCanonical()] = $nsPath;
            }
            if ($targetNs !== null) {
                $nsPath = SymbolPath::forNamespace($targetNs);
                $namespaceMap[$nsPath->toCanonical()] = $nsPath;
            }
        }

        return new DependencyGraph(
            new OrdinaryGraph($dependencies, array_values($classMap), array_values($namespaceMap), $bySource),
            $bySource,
            $byTarget,
            array_values($classMap),
            array_values($namespaceMap),
            NamespaceCouplings::none(),
            [],
            [],
            DependencyGraph::declarationsAmong($dependencies),
            [],
        );
    }
}
