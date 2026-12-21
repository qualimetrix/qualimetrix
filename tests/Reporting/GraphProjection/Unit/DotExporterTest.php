<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\GraphProjection\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraph;
use Qualimetrix\Analysis\Evidence\DependencyModel\NamespaceCouplings;
use Qualimetrix\Analysis\Evidence\DependencyModel\Projection\OrdinaryGraph;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Reporting\GraphProjection\Contract\GraphDirection;
use Qualimetrix\Reporting\GraphProjection\DotExporter;
use Qualimetrix\Reporting\GraphProjection\DotExporterOptions;
use Qualimetrix\Reporting\Publication\PublishedUtf8;
use Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub;

final class DotExporterTest extends TestCase
{
    #[Test]
    public function itExportsValidDot(): void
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
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 20),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new DotExporter();
        $dot = $exporter->export($graph);

        self::assertStringContainsString('digraph Dependencies', $dot);
        self::assertStringContainsString('"App\\\\ServiceA" -> "App\\\\ServiceB"', $dot);
        self::assertStringContainsString('"App\\\\ServiceB" -> "App\\\\ServiceC"', $dot);
    }

    #[Test]
    public function itGroupsByNamespace(): void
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
        $exporter = new DotExporter(new DotExporterOptions(groupByNamespace: true));
        $dot = $exporter->export($graph);

        self::assertStringContainsString('subgraph cluster_', $dot);
        self::assertStringContainsString('label="App\\\\Service"', $dot);
        self::assertStringContainsString('label="App\\\\Repository"', $dot);
    }

    #[Test]
    public function itUsesShortLabels(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Very\\Long\\Namespace\\UserService'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Very\\Long\\Namespace\\UserRepository')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new DotExporter(new DotExporterOptions(shortLabels: true));
        $dot = $exporter->export($graph);

        self::assertStringContainsString('label="UserService"', $dot);
        self::assertStringContainsString('label="UserRepository"', $dot);
    }

    #[Test]
    public function itUsesFullLabelsWhenDisabled(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\UserService'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\UserRepository')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new DotExporter(new DotExporterOptions(
            shortLabels: false,
            groupByNamespace: false, // Disable clusters to use full labels
        ));
        $dot = $exporter->export($graph);

        self::assertStringContainsString('label="App\\\\UserService"', $dot);
        self::assertStringContainsString('label="App\\\\UserRepository"', $dot);
    }

    #[Test]
    public function itUsesFullLabelsInClusterModeWhenShortLabelsDisabled(): void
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
        $exporter = new DotExporter(new DotExporterOptions(
            groupByNamespace: true,
            shortLabels: false,
        ));
        $dot = $exporter->export($graph);

        // With shortLabels=false and groupByNamespace=true, labels should be full FQN
        self::assertStringContainsString('label="App\\\\Service\\\\UserService"', $dot);
        self::assertStringContainsString('label="App\\\\Repository\\\\UserRepository"', $dot);
    }

    #[Test]
    public function itUsesShortLabelsInClusterMode(): void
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
        $exporter = new DotExporter(new DotExporterOptions(
            groupByNamespace: true,
            shortLabels: true,
        ));
        $dot = $exporter->export($graph);

        // With shortLabels=true (default) in cluster mode, labels should be class name only
        self::assertStringContainsString('label="UserService"', $dot);
        self::assertStringContainsString('label="UserRepository"', $dot);
    }

    #[Test]
    public function itEscapesSpecialCharacters(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Class"With"Quotes'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Another')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new DotExporter();
        $dot = $exporter->export($graph);

        // Backslashes should be escaped as \\
        // Quotes should be escaped as \"
        self::assertStringContainsString('\\"', $dot);
        self::assertStringContainsString('\\\\', $dot);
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
        $exporter = new DotExporter(new DotExporterOptions(
            includeNamespaces: [NamespacePatternStub::subtree('App\\Service')],
        ));
        $dot = $exporter->export($graph);

        self::assertStringContainsString('Foo', $dot);
        self::assertStringContainsString('Bar', $dot);
        self::assertStringNotContainsString('FooTest', $dot);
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
        $exporter = new DotExporter(new DotExporterOptions(
            excludeNamespaces: [NamespacePatternStub::subtree('App\\Tests')],
        ));
        $dot = $exporter->export($graph);

        self::assertStringContainsString('Foo', $dot);
        self::assertStringContainsString('Bar', $dot);
        self::assertStringNotContainsString('FooTest', $dot);
    }

    #[Test]
    public function itColorsByInstability(): void
    {
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\\Stable'), RelativePath::fromString("test.php"), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\\Unstable')),
                DependencyType::TypeHint,
                new Location(RelativePath::fromString('test/file.php'), 10),
            ),
        ];

        $graph = $this->createGraph($dependencies);
        $exporter = new DotExporter(new DotExporterOptions(colorByInstability: true));
        $dot = $exporter->export($graph);

        // Should contain color information
        self::assertStringContainsString('fillcolor=', $dot);
    }

    #[Test]
    public function itDisablesColorByInstability(): void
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
        $exporter = new DotExporter(new DotExporterOptions(colorByInstability: false));
        $dot = $exporter->export($graph);

        self::assertStringContainsString('fillcolor="lightblue"', $dot);
    }

    #[Test]
    public function itChangesDirection(): void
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
        $exporter = new DotExporter(new DotExporterOptions(direction: GraphDirection::TB));
        $dot = $exporter->export($graph);

        self::assertStringContainsString('rankdir=TB', $dot);
    }

    /**
     * `nikic/php-parser` accepts a byte like 0xFF inside an identifier, so a
     * symbol name reaching this exporter need not be valid UTF-8. Before this
     * repair, DOT export did not fail — `export()` wrote the raw invalid byte
     * straight into the document, silently, with no diagnostic: a
     * `graph:export` run exited 0 while producing a `.dot` file no
     * UTF-8-aware reader (or Graphviz) can parse.
     */
    #[Test]
    public function itRepairsInvalidUtf8InAClassNameInsteadOfCorruptingTheDocument(): void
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
        $exporter = new DotExporter(new DotExporterOptions(groupByNamespace: false));
        $dot = $exporter->export($graph);

        self::assertTrue(mb_check_encoding($dot, 'UTF-8'), 'the exported document is valid UTF-8');
        self::assertStringContainsString("Bad%FFClass", $dot);
        self::assertStringContainsString(PublishedUtf8::REPAIR_CHECK, $dot);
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
        $exporter = new DotExporter();
        $dot = $exporter->export($graph);

        self::assertStringNotContainsString(PublishedUtf8::REPAIR_CHECK, $dot);
    }

    #[Test]
    public function itExportsEmptyGraph(): void
    {
        $graph = $this->createGraph([]);
        $exporter = new DotExporter();
        $dot = $exporter->export($graph);

        self::assertStringContainsString('digraph Dependencies', $dot);
        self::assertStringContainsString('No classes to display', $dot);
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
        $exporter = new DotExporter(new DotExporterOptions(
            excludeNamespaces: [NamespacePatternStub::subtree('App\\Tests')],
        ));
        $dot = $exporter->export($graph);

        // Edge should not appear because one node is filtered out
        self::assertStringNotContainsString('Foo" -> "', $dot);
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
        $namespaceCe = [];
        $namespaceCa = [];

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
            NamespaceCouplings::fromScopes($namespaceCe, $namespaceCa, $namespaceCe, $namespaceCa),
            [],
            [],
            DependencyGraph::declarationsAmong($dependencies),
            [],
        );
    }
}
