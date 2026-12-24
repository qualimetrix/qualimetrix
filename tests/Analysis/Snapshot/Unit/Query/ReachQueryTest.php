<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Query;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachIndex;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachTree;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Snapshot\Query\Graph\DeclarationSites;
use Qualimetrix\Analysis\Snapshot\Query\Graph\ReachPreview;
use Qualimetrix\Analysis\Snapshot\Query\Graph\ReachQuery;
use Qualimetrix\Analysis\Snapshot\Query\Questions;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(Questions::class)]
#[CoversClass(ReachQuery::class)]
#[CoversClass(ReachPreview::class)]
#[CoversClass(DeclarationSites::class)]
final class ReachQueryTest extends TestCase
{
    private GraphObservation $graph;
    private AssignmentEvidence $facts;

    /** @var array<string,int> */
    private array $lines = [];

    protected function setUp(): void
    {
        $paths = $declarations = [];
        $file = RelativePath::fromString('Source.php');
        foreach (['Z', 'B', 'A', 'Dto', 'Other'] as $rank => $name) {
            $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), $file, DeclarationOrdinal::fromRank($rank));
            $paths[$name] = $path;
            $this->lines[$path->toCanonical()] = $rank + 2;
            $declarations[] = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
        }
        $edges = [
            self::edge($paths['A'], 'Other'),
            self::edge($paths['B'], 'Other'),
            self::edge($paths['B'], 'Dto'),
        ];
        $this->graph = self::observe($edges, $declarations);
        $facts = self::createStub(AssignmentEvidence::class);
        $facts->method('entryCriteria')->willReturn([['membership' => ['suffix' => ['A']], 'exclude' => null]]);
        $facts->method('entryOutcomes')->willReturn(['A' => '1', 'B' => '?', 'Dto' => '0', 'Other' => '0', 'Z' => '0']);
        $facts->method('maxReachWork')->willReturn(1000);
        $facts->method('viewNames')->willReturn(['roles']);
        $facts->method('metadata')->willReturn(['provisional' => true]);
        $facts->method('assignments')->willReturn([
            ['viewName' => 'roles', 'observedName' => 'A', 'matches' => [], 'undecided' => []],
            ['viewName' => 'roles', 'observedName' => 'B', 'matches' => [], 'undecided' => ['maybe'], 'contenders' => ['one', 'two']],
        ]);
        $this->facts = $facts;
    }

    #[Test]
    public function itSeparatesPossibleRootsFromProvenConsumersAndTheComplement(): void
    {
        $coverage = ['complete' => true, 'declarationLines' => $this->lines];
        $result = Questions::ask($this->graph, $this->facts, 'unreached', [], 1, $coverage);
        self::assertTrue($result['gap']);
        self::assertSame(2, $result['uncertainDeclarations']);
        self::assertSame(['Z'], array_column($result['items'], 'name'));
        self::assertSame(2, $result['items'][0]['sites'][0]['line']);
        $consumers = Questions::ask($this->graph, $this->facts, 'consumers', ['class' => 'Other'], 2, $coverage);
        self::assertSame(['A'], array_column($consumers['items'], 'name'));
        self::assertSame(1, $consumers['possibleConsumers']);
        self::assertTrue($consumers['gap']);
    }

    #[Test]
    public function itShowsTheFirstReferenceOfADirectConsumerWhateverTheTypeLeadsTo(): void
    {
        $file = RelativePath::fromString('Source.php');
        $declarations = $paths = $lines = [];
        foreach (['Base', 'Impl', 'User'] as $rank => $name) {
            $paths[$name] = DeclarationPath::of(SymbolPath::fromClassFqn($name), $file, DeclarationOrdinal::fromRank($rank));
            $declarations[] = ClassLikeDeclaration::of($paths[$name], ClassType::Class_, false, false);
            $lines[$paths[$name]->toCanonical()] = $rank + 1;
        }
        $graph = self::observe([
            self::edge($paths['Impl'], 'Base', DependencyType::Extends, 2),
            self::edge($paths['User'], 'Base', DependencyType::New_, 10),
            self::edge($paths['User'], 'Base', DependencyType::TypeHint, 20),
        ], $declarations);

        $coverage = ['complete' => true, 'declarationLines' => $lines];
        $answer = Questions::ask($graph, $this->facts, 'consumers', ['class' => 'Base', 'by' => 'class'], 5, $coverage);
        self::assertSame(['Impl', 'User'], array_column($answer['items'], 'name'));
        self::assertSame(['line' => 10, 'kind' => 'new'], array_intersect_key($answer['items'][1]['steps'][0], ['line' => 0, 'kind' => 0]));
    }

    #[Test]
    public function itPreservesAssignmentDoubtBeyondThePreview(): void
    {
        $args = ['class' => 'Other', 'by' => 'view:roles'];
        $coverage = ['complete' => true, 'declarationLines' => $this->lines];
        $result = Questions::ask($this->graph, $this->facts, 'consumers', $args, 1, $coverage);
        self::assertSame(1, $result['omitted']);
        self::assertSame([null], $result['items'][0]['groups']);
        self::assertFalse($result['items'][0]['uncertain']);
        self::assertTrue($result['uncertain']);
        self::assertTrue($result['provisional']);
        self::assertSame(['one', 'two'], Questions::ask($this->graph, $this->facts, 'consumers', $args, 2, $coverage)['items'][1]['groups']);
    }

    #[Test]
    public function itRefusesMissingPhysicalLines(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing snapshot declaration line');
        Questions::ask($this->graph, $this->facts, 'unreached', [], 1, ['complete' => true, 'declarationLines' => []]);
    }

    #[Test]
    public function itChargesOnlySelectedWitnessesAndNeverReturnsPartialSteps(): void
    {
        $tree = self::chain(600);
        $names = ['Node599', 'Node0'];
        $preview = new ReachPreview(1, null);
        self::assertCount(1, $preview->consumers($names, $tree)['items'][0]['steps']);
        try {
            (new ReachPreview(2, null))->consumers($names, $tree);
            self::fail('Expected cumulative output refusal.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('Lower --limit', $error->getMessage());
        }
        $this->expectException(ReachLimit::class);
        $this->expectExceptionMessage('output_bytes');
        $preview->consumers(['Node0'], $tree);
    }

    /**
     * @param list<Dependency> $edges
     * @param list<ClassLikeDeclaration> $declarations
     */
    private static function observe(array $edges, array $declarations): GraphObservation
    {
        $resolver = new UnplacedExternalClassSpelling();
        $input = (new DependencyGraphBuilder($resolver))->buildObserved($edges, $declarations)->input;
        self::assertNotNull($input);
        $graph = GraphObservation::capture($input, $resolver, 100000, 1000000);
        self::assertNotNull($graph);

        return $graph;
    }

    private static function chain(int $length): ReachTree
    {
        $file = RelativePath::fromString(str_repeat('s', 30000) . '.php');
        $links = $declarations = [];
        for ($i = 0; $i < $length; ++$i) {
            $name = 'Node' . $i;
            $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), $file, DeclarationOrdinal::fromRank($i));
            $links[] = self::edge($path, 'Node' . ($i + 1));
            $declarations[] = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
        }
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build($links, $declarations)->graph;

        return (new ReachIndex($graph, new ReachWork()))->multiSourceReach(['Node' . $length], direction: 'reverse');
    }

    private static function edge(DeclarationPath $path, string $to, DependencyType $type = DependencyType::New_, int $line = 10): Dependency
    {
        return Dependency::ofKind(
            $path,
            new LogicalClassPath(SymbolPath::fromClassFqn($to)),
            $type,
            new DependencyLocation($path->file, $line),
        );
    }
}
