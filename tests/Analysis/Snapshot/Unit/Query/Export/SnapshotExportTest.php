<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Query\Export;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\AttributeSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\TypeShape;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Analysis\Snapshot\Query\Export\SnapshotExport;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use UnexpectedValueException;

/** @phpstan-import-type Summary from SnapshotSelection */
#[CoversClass(SnapshotExport::class)]
final class SnapshotExportTest extends TestCase
{
    /** @var Summary */
    private const array SUMMARY = [
        'id' => 'fixed', 'created' => 1, 'status' => 'fixed snapshot', 'scope' => 'scope-key',
        'complete' => false, 'files' => 1, 'declarations' => 3, 'dependencies' => 5,
        'views' => [], 'failures' => [['parse', 'bad.php']], 'pin' => null,
    ];
    private const array COVERAGE = [
        'analyzedFiles' => ['a.php'], 'generatedExcludedFiles' => ['generated.php'], 'excluded' => ['excluded.php'],
    ];

    #[Test]
    public function itJoinsEachPhysicalDeclarationAndPreservesEveryOccurrenceBeforeGraphFiltering(): void
    {
        [$graph, $lines] = self::graph();
        $export = SnapshotExport::project($graph, self::createStub(AssignmentEvidence::class), self::SUMMARY, [
            'declarationLines' => $lines, ...self::COVERAGE,
        ]);
        $nodes = iterator_to_array($export['nodes'], false);
        self::assertSame(['A', 'A', 'Isolate', 'Missing', 'Countable'], array_column($nodes, 'name'));
        self::assertSame(['declared', 'declared', 'declared', 'unresolved', 'external'], array_column($nodes, 'status'));
        self::assertSame(['interface', 'interface', 'trait', null, null], array_column($nodes, 'kind'));
        self::assertSame(['a.php', 'a.php', 'a.php', null, null], array_column($nodes, 'file'));
        self::assertSame([2, 8, 15, null, null], array_column($nodes, 'line'));
        self::assertSame([...array_keys($lines), null, null], array_column($nodes, 'declaration'));
        self::assertSame([], iterator_to_array($export['viewDetails']));
        self::assertSame([], iterator_to_array($export['assignments']));

        $edges = iterator_to_array($export['edges'], false);
        self::assertCount(5, $edges);
        self::assertSame($edges[0], $edges[1]);
        self::assertSame($nodes[1]['declaration'], $edges[0]['sourceDeclaration']);
        self::assertSame('A', $edges[0]['source']);
        self::assertSame('A', $edges[0]['target']);
        self::assertSame('a', $edges[0]['observedTarget']);
        self::assertSame('dnf', $edges[0]['shape']);
        self::assertSame([['file' => 'a.php', 'line' => 10, 'kind' => 'type_hint']], $edges[0]['sites']);
        self::assertSame('nested_class', $edges[2]['attributeSite']);
        self::assertTrue($edges[2]['describesNestedAnonymousClass']);
        self::assertTrue($edges[3]['interfaceExtends']);
        self::assertSame('docblock', $edges[4]['sites'][0]['kind']);
    }

    #[Test]
    public function itPublishesCoverageAndViewEvidenceWithoutPrivateRosterOrReplayFacts(): void
    {
        [$graph, $lines] = self::graph();
        $summary = self::SUMMARY;
        $summary['views'] = ['design'];
        $views = self::createStub(AssignmentEvidence::class);
        $views->method('viewNames')->willReturn(['design']);
        $metadata = ['hasDeclaredEntries' => true, 'emptyTemplates' => [], 'absorbedBindings' => [], 'layers' => ['Api'], 'provisional' => true];
        $policy = ['coverage' => 'error'];
        $definitions = [['name' => 'Api', 'exposes' => []]];
        $row = ['viewName' => 'design', 'observedName' => 'Missing', 'edgeEndOnly' => true, 'matches' => []];
        $views->method('metadata')->willReturn($metadata);
        $views->method('policy')->willReturn($policy);
        $views->method('definitions')->willReturn($definitions);
        $views->method('assignments')->willReturn([$row]);
        $export = SnapshotExport::project($graph, $views, $summary, [
            ...self::COVERAGE, 'declarationLines' => $lines, 'scope' => ['private'], 'selection' => ['private'],
            'roots' => [['private', 'private']], 'outcomes' => ['private'], 'failures' => [['bad.php', 'parse']],
        ]);
        self::assertSame([
            'scope' => 'scope-key',
            'complete' => false,
            'failures' => [['parse', 'bad.php']],
            'coverage' => self::COVERAGE,
            'views' => ['design'],
            'viewDetails' => [['name' => 'design', 'metadata' => $metadata, 'policy' => $policy, 'definitions' => $definitions]],
            'assignments' => [$row],
        ], [
            ...array_diff_key($export, ['nodes' => true, 'edges' => true]),
            'viewDetails' => iterator_to_array($export['viewDetails'], false),
            'assignments' => iterator_to_array($export['assignments'], false),
        ]);
    }

    #[Test]
    public function itRefusesToGuessADeclarationLineFromAnEdge(): void
    {
        [$graph] = self::graph();
        $export = SnapshotExport::project($graph, self::createStub(AssignmentEvidence::class), self::SUMMARY, [
            ...self::COVERAGE, 'declarationLines' => [],
        ]);
        $this->expectException(UnexpectedValueException::class);
        iterator_to_array($export['nodes']);
    }

    /** @return array{GraphObservation,array<string,int>} */
    private static function graph(): array
    {
        $file = RelativePath::fromString('a.php');
        $first = DeclarationPath::of(SymbolPath::fromClassFqn('A'), $file, DeclarationOrdinal::fromRank(0));
        $second = DeclarationPath::of($first->logical, $file, DeclarationOrdinal::fromRank(1));
        $isolate = DeclarationPath::of(SymbolPath::fromClassFqn('Isolate'), $file, DeclarationOrdinal::fromRank(0));
        $location = new DependencyLocation($file, 10);
        $self = new LogicalClassPath(SymbolPath::fromClassFqn('a'));
        $missing = new LogicalClassPath(SymbolPath::fromClassFqn('Missing'));
        $parent = new LogicalClassPath(SymbolPath::fromClassFqn('Countable'));
        $type = Dependency::ofType($second, $self, DependencyType::TypeHint, $location, TypeShape::Dnf);
        $reader = new UnplacedExternalClassSpelling();
        $input = (new DependencyGraphBuilder($reader))->buildObserved([
            $type, $type,
            Dependency::ofAttribute($second, $missing, $location, AttributeSite::NestedClass, true),
            Dependency::ofClassLike($first, $parent, DependencyType::Extends, new DependencyLocation($file, 2), false, true),
            Dependency::ofKind($second, $missing, DependencyType::Docblock, $location),
        ], [
            ClassLikeDeclaration::of($first, ClassType::Interface_, false, false),
            ClassLikeDeclaration::of($second, ClassType::Interface_, false, false),
            ClassLikeDeclaration::of($isolate, ClassType::Trait_, false, false),
        ])->input;
        self::assertNotNull($input);
        $graph = GraphObservation::capture($input, $reader, 10000, 100000);
        self::assertNotNull($graph);

        return [$graph, [$first->toCanonical() => 2, $second->toCanonical() => 8, $isolate->toCanonical() => 15]];
    }
}
