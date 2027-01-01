<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\UncontestedFacts;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\ExpansionWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\PlacementAlternatives;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewPlacement;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

#[CoversClass(UncontestedFacts::class)]
#[CoversClass(ViewPlacement::class)]
#[CoversClass(PlacementAlternatives::class)]
final class StaticPlacementTest extends TestCase
{
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itSwitchesBetweenObservedAndIsolatedAnswersWithoutReadingPackages(bool $reverse): void
    {
        $uses = self::body('UsesBridge');
        $miss = self::body('Miss');
        $bodies = [self::body('Invoice'), $uses, $miss, self::body('Receipt')];
        $paths = array_map(static fn(ClassLikeDeclaration $body) => $body->logical->symbolPath, $bodies);
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($uses, 'Bridge', DependencyType::Extends),
            self::edge($miss, 'Unseen', DependencyType::Extends),
        ], $bodies)->graph;
        $reads = [];
        $source = self::createStub(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $source->method('supertypesOf')->willReturnCallback(static function (string $name) use (&$reads): ExternalSupertypes {
            $reads[] = $name;
            return $name === 'Bridge'
                ? new ExternalSupertypes(true, 'Bridge', ClassType::Class_, null, ['cOUNTABLE'], [], false, false, null)
                : ExternalSupertypes::notPlaced();
        });
        $binding = self::binding([
            ['name' => 'trusted', 'implements' => ['\\Countable']],
            ['name' => 'other', 'patterns' => ['**']],
        ]);
        [$classes, $views] = $binding->bind($graph, $paths, $source);
        $view = $views->get('default');
        self::assertNotNull($view);
        $accepted = $classes->contextFactory;
        foreach ([$paths[0], $paths[1], SymbolPath::fromClassFqn('mISS'), $paths[3]] as $path) {
            $accepted->build($path);
        }
        self::assertNull($accepted->cachedPath($paths[2]->toCanonical()));
        self::assertNotSame(['trusted'], $view->registry()->possibleOwners($paths[1]));
        $before = $accepted->observations();
        $queries = $reads;
        $forced = (new UncontestedFacts($graph, [], AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        $reference = new LayerRegistry($view->layers(), $forced);
        $facts = new UncontestedFacts($graph, [], AssignmentWork::forPlacement());
        [$owners] = ViewPlacement::placement($view, $facts, ViewPlacement::refinement());
        $reusable = $facts->prepareReuse($accepted);
        self::assertTrue($reusable('Invoice'));
        self::assertFalse($reusable('iNVOICE'));
        foreach ($reverse ? [3, 2, 1, 0] : [0, 1, 2, 3] as $index) {
            $path = $paths[$index];
            $expected = $reference->possibleOwners($path);
            if ($index === 1) {
                self::assertSame(['trusted'], $expected);
            }
            self::assertSame($expected, $owners($path));
            self::assertSame($before, $accepted->observations());
            self::assertSame($queries, $reads);
        }

        // A spelling correction alone activates isolation. The byte allowance
        // covers propagation and both independent hits, but not a graph bind.
        $hits = new UncontestedFacts($graph, [], AssignmentWork::forPlacement(bytes: 2000));
        [$cached] = ViewPlacement::placement($view, $hits);
        try {
            for ($i = 0; $i < 20; ++$i) {
                $cached($paths[0]);
            }
            self::fail('Every reuse check must pay for its path.');
        } catch (AssignmentLimit $failure) {
            self::assertSame('Assignment byte budget exhausted.', $failure->getMessage());
        }
        $limited = new UncontestedFacts($graph, [], AssignmentWork::forPlacement(bytes: 2000));
        [$cheap] = ViewPlacement::placement($view, $limited);
        self::assertSame(['other'], $cheap(SymbolPath::fromClassFqn('Invoice')));
        self::assertSame(['other'], $cheap($paths[3]));
        self::assertSame($before, $accepted->observations());
        self::assertSame($queries, $reads);
        $this->expectException(AssignmentLimit::class);
        $cheap($paths[$reverse ? 2 : 1]);
    }

    #[Test]
    public function itChargesBothMembershipWalksAndRefinementForAnEmptyProjectStringable(): void
    {
        $subject = self::body('Subject');
        $bodies = [$subject, self::body('Stringable', ClassType::Interface_), self::body('T', ClassType::Trait_)];
        $graph = AdjacencyGraphBuilder::builder()->build([self::edge($subject, 'T', DependencyType::TraitUse)], $bodies)->graph;
        $names = array_map(static fn(int $i): string => '\\I' . $i, range(1, 255));
        $names[] = '\\Stringable';
        $binding = self::binding([
            ['name' => 'yes', 'implements' => $names],
            ['name' => 'no', 'patterns' => ['**'], 'exclude' => ['implements' => $names]],
            ['name' => 'fallback', 'patterns' => ['class(Subject)']],
        ]);
        $paths = array_map(static fn(ClassLikeDeclaration $body) => $body->logical->symbolPath, $bodies);
        [, $views] = $binding->bind($graph, $paths, null);
        $view = $views->get('default');
        self::assertNotNull($view);
        // Two 256-name sides cost 1024 units for membership, then 1024
        // for the ordinary refinement scans plus 512 conditional lookups.
        foreach ([1300, 1800] as $entries) {
            $facts = new UncontestedFacts($graph, ['t' => true], AssignmentWork::forPlacement(1600));
            $refine = new PlacementAlternatives(new ExpansionWork(AssignmentWork::forPlacement($entries)));
            [$owners] = ViewPlacement::placement($view, $facts, $refine->refine(...));
            self::assertSame($entries === 1300 ? ['yes', 'no', 'fallback'] : ['yes', 'no'], $owners($paths[0]));
        }
        $limited = new UncontestedFacts($graph, ['t' => true], AssignmentWork::forPlacement(900));
        [$owners] = ViewPlacement::placement($view, $limited);
        self::assertSame(['yes'], $owners($paths[1]));
        $this->expectException(AssignmentLimit::class);
        $owners($paths[0]);
    }

    #[Test]
    public function itChargesConditionalLookupsForEachExpandedTemplateInstance(): void
    {
        $subject = self::body('App\\Sales\\Subject');
        $bodies = [$subject, self::body('App\\Other\\Witness'), self::body('Stringable', ClassType::Interface_), self::body('T', ClassType::Trait_)];
        $graph = AdjacencyGraphBuilder::builder()->build([self::edge($subject, 'T', DependencyType::TraitUse)], $bodies)->graph;
        $names = array_map(static fn(int $i): string => '\\I' . $i, range(1, 255));
        $names[] = '\\Stringable';
        $binding = self::binding([
            ['name' => 'region-{m}', 'patterns' => ['App\\{m}\\**'], 'exclude' => ['implements' => $names]],
            ['name' => 'fallback', 'patterns' => ['**']],
        ]);
        $paths = array_map(static fn(ClassLikeDeclaration $body) => $body->logical->symbolPath, $bodies);
        [, $views] = $binding->bind($graph, $paths, null);
        $view = $views->get('default');
        self::assertNotNull($view);
        // Replay costs about 15,340 units. Two instances with 256 exclusions
        // each require another 1024 units for the two membership walks.
        foreach ([17_000, 16_100] as $entries) {
            $facts = new UncontestedFacts($graph, ['t' => true], AssignmentWork::forPlacement($entries));
            [$owners, $layers] = ViewPlacement::placement($view, $facts);
            self::assertSame(3, $layers);
            self::assertSame(['region-Other'], $owners($paths[1]));
            if ($entries === 16_100) {
                $this->expectException(AssignmentLimit::class);
            }
            self::assertSame(['region-Sales', 'fallback'], $owners($paths[0]));
        }
    }

    #[Test]
    public function itSharesSpellingsOnlyForIdenticalCutsAndChargesEachReplay(): void
    {
        $a = self::body('A');
        $b = self::body('B');
        $graph = (new DependencyGraphBuilder(new \Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling()))->build([
            self::edge($a, 'JsonSerializable', DependencyType::Implements),
            self::edge($b, 'Countable', DependencyType::Implements),
        ], [$a, $b])->graph;
        [$classes] = self::binding([['name' => 'all', 'patterns' => ['**']]])->bind(
            $graph,
            [$a->logical->symbolPath, $b->logical->symbolPath],
            null,
        );
        $accepted = $classes->contextFactory;
        $remaining = [];
        foreach (['a', 'b', 'a'] as $name) {
            $work = AssignmentWork::forPlacement();
            $facts = new UncontestedFacts($graph, [$name => true], $work);
            $replay = $facts->bindWitnesses($accepted);
            self::assertSame(['A', 'B', 'JsonSerializable', 'Countable'], $accepted->observedNames());
            $expected = $name === 'a' ? ['B', 'A', 'Countable'] : ['A', 'B', 'JsonSerializable'];
            self::assertSame($expected, $replay->observedNames());
            $remaining[] = [$work->entries, $work->bytes];
        }
        self::assertSame($remaining[0], $remaining[2]);
    }

    /** @param list<array<string,mixed>> $layers */
    private static function binding(array $layers): ViewBinding
    {
        $document = ArchitectureDocument::file(['layers' => $layers]);
        return new ViewBinding((new ArchitectureConfigurationFactory())->fromResolved($document)->views);
    }

    private static function body(string $name, ClassType $type = ClassType::Class_): ClassLikeDeclaration
    {
        $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString("src/$name.php"), DeclarationOrdinal::fromRank(0));
        return ClassLikeDeclaration::of($path, $type, false, false);
    }

    private static function edge(ClassLikeDeclaration $body, string $target, DependencyType $type): Dependency
    {
        return Dependency::ofKind($body->declaration, new LogicalClassPath(SymbolPath::fromClassFqn($target)), $type, Location::none());
    }
}
