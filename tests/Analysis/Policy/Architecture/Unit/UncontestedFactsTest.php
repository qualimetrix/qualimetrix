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
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\HeaderSources;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\UncontestedFacts;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\ExpansionWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\RepeatedFacts;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootWork;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;

#[CoversClass(UncontestedFacts::class)]
#[CoversClass(HeaderSources::class)]
final class UncontestedFactsTest extends TestCase
{
    #[Test]
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function itUsesTheRequiredDepthOfEachProofInEitherQueryOrder(bool $method, bool $shorter): void
    {
        $links = ['Deep' => ['T1'], 'Short' => ['Tail'], 'Tail' => ['mArked']];
        for ($i = 1; $i <= 255; ++$i) {
            $links["T$i"] = [$i === 255 ? 'Tail' : 'T' . ($i + 1)];
        }
        if ($shorter) {
            $links['T1'][] = 'mArked';
        }
        $this->checkInstalledProofs($links, ['Deep' => $shorter && $method, 'Short' => true, 'T1' => true], $method);
    }

    #[Test]
    public function itRetriesASharedSourceReachedByAShorterPathWithinTheSameSearch(): void
    {
        $links = ['Detour' => ['Tail'], 'Tail' => ['T1']];
        for ($i = 1; $i <= 254; ++$i) {
            $links["T$i"] = [$i === 254 ? 'mArked' : 'T' . ($i + 1)];
        }
        $links['Bridge'] = ['Absent', 'Detour', 'Tail'];
        // Observe the last header independently: the accepted walk stops on the detour.
        $this->checkInstalledProofs($links, ['Bridge' => true, 'T254' => true], true);
    }

    #[Test]
    public function itSharesAnExhaustivelyUnknownChainAcrossDifferentParents(): void
    {
        $links = $expected = [];
        for ($i = 0; $i < 150; ++$i) {
            $links["Bridge$i"] = ['T0'];
            $expected["Bridge$i"] = false;
        }
        for ($i = 0; $i < 110; ++$i) {
            $links["T$i"] = $i === 109 ? ['emptyTrait', 'Absent'] : ['T' . ($i + 1)];
        }
        $this->checkInstalledProofs($links, $expected, false);
    }

    #[Test]
    public function itKeepsThePositiveExitFromACycleAndDoesNotTurnAClosedCycleIntoAbsence(): void
    {
        $links = [
            'Left' => ['Right', 'mArked'], 'Right' => ['Left'],
            'Closed' => ['Loop', 'emptyTrait'], 'Loop' => ['Closed'],
            'Missing' => ['Absent', 'mArked'], 'Collision' => ['Conflicting', 'emptyTrait'],
            'Alias' => ['Middle'], 'Middle' => ['FinalTrait'], 'FinalTrait' => ['emptyTrait'],
            'Builtin' => ['emptyTrait'], 'Doubt' => ['emptyTrait', 'Adapted'],
            'Dispute' => ['emptyTrait', 'Contested'], 'Unreadable' => ['emptyTrait', 'Broken'],
        ];
        $this->checkInstalledProofs($links, [
            'Right' => true, 'Left' => true, 'Closed' => false, 'Missing' => true, 'Collision' => false,
            'Alias' => false, 'Builtin' => true, 'Doubt' => false, 'Dispute' => false, 'Unreadable' => false,
        ], true, ['Alias', 'Left']);
    }

    #[Test]
    public function itBoundsASharedDiamondWithAnUnknownLeafAndPreservesAnIndependentPositiveBranch(): void
    {
        $links = ['Open' => ['L0', 'emptyTrait'], 'Proved' => ['L0', 'mArked']];
        for ($i = 0; $i < 25; ++$i) {
            $links["L$i"] = $links["R$i"] = ['L' . ($i + 1), 'R' . ($i + 1)];
        }
        $this->checkInstalledProofs($links, ['Open' => false, 'Proved' => true], true);
    }

    /**
     * The accepted factory reads the traits when it first sees each parent.
     * The children's own methods stop the isolated walk before those traits.
     *
     * @param array<string, list<string>> $links
     * @param array<string, bool> $expected Parent to expected method completeness of its child.
     * @param list<string> $aliases
     */
    private function checkInstalledProofs(array $links, array $expected, bool $method, array $aliases = []): void
    {
        $bodies = [self::body('Marked', $method, ClassType::Trait_), self::body('EmptyTrait', type: ClassType::Trait_)];
        $adapted = self::body('Adapted', type: ClassType::Trait_);
        $bodies[] = ClassLikeDeclaration::of($adapted->declaration, ClassType::Trait_, false, true);
        $bodies[] = self::body('Contested', type: ClassType::Trait_);
        $paths = $edges = [];
        foreach ($expected as $name => $known) {
            $bodies[] = $body = self::body('Child' . $name, true);
            $paths[$name] = $body->logical->symbolPath;
            $edges[] = self::edge($body, $name);
        }
        $graph = AdjacencyGraphBuilder::builder()->build($edges, $bodies)->graph;
        $source = self::createStub(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $reads = [];
        $source->method('supertypesOf')->willReturnCallback(static function (string $name) use ($links, $aliases, &$reads): ExternalSupertypes {
            $reads[] = $name;
            if ($name === 'Conflicting') {
                return new ExternalSupertypes(true, 'Marked', ClassType::Trait_, null, [], [], false, false, null);
            }
            if ($name === 'Broken') {
                return ExternalSupertypes::unreadable('unavailable');
            }
            return isset($links[$name])
                ? new ExternalSupertypes(true, $name, ClassType::Class_, null, $name === 'Builtin' ? ['Countable'] : [], $links[$name], false, \in_array($name, $aliases, true), null)
                : ExternalSupertypes::notPlaced();
        });
        $accepted = new ClassContextFactory();
        $accepted->bindExternalSupertypeSource($source);
        $accepted->bindGraph($graph, self::paths($bodies));
        foreach ($paths as $name => $path) {
            $accepted->build(SymbolPath::fromClassFqn($name));
            $accepted->build($path);
        }
        $before = [$reads, $accepted->observations()];
        foreach ([$paths, array_reverse($paths)] as $order) {
            $facts = new UncontestedFacts($graph, ['contested' => true], AssignmentWork::forPlacement(entries: 100_000));
            $safe = $facts->bindWitnesses($accepted);
            foreach ($order as $name => $path) {
                $answer = $safe->build($path);
                self::assertSame($expected[$name], $answer->implicitStringableKnown, $name);
                self::assertSame([$name], $answer->parentClasses);
                self::assertSame($name === 'Builtin' ? ['Stringable', 'Countable'] : ['Stringable'], $answer->interfaces);
            }
            self::assertEqualsCanonicalizing(array_keys($paths), array_keys($safe->observations()[1]));
            self::assertSame($before, [$reads, $accepted->observations()]);
        }
    }

    #[Test]
    #[TestWith([ClassType::Trait_])]
    #[TestWith([ClassType::Interface_])]
    public function itDischargesTheOldDoubtForEitherDefiniteMethodStatus(ClassType $type): void
    {
        foreach (['Marked', 'mArked'] as $name) {
            foreach (['none', 'method', 'alias', 'other alias', 'missing'] as $case) {
                $invoice = self::body('Invoice');
                $marked = self::body('Marked', $case === 'method', $type);
                $stringable = self::body('Stringable', type: ClassType::Interface_);
                $bodies = [
                    $invoice, ClassLikeDeclaration::of($marked->declaration, $type, $case === 'method', $case === 'alias'),
                    $stringable, self::body('Flag', type: ClassType::Interface_),
                ];
                $graph = AdjacencyGraphBuilder::builder()->build([
                    self::edge($invoice, 'Bridge'),
                    self::edge($stringable, 'Flag'),
                ], $bodies)->graph;
                $interfaces = ['Countable'];
                $traits = [];
                if ($type === ClassType::Interface_) {
                    $interfaces[] = $name;
                } else {
                    $traits[] = $name;
                }
                if ($case === 'missing') {
                    $traits[] = 'Unreadable';
                }
                $bridge = new ExternalSupertypes(true, 'Bridge', ClassType::Class_, null, $interfaces, $traits, false, $case === 'other alias', null);
                $calls = [];
                $source = self::createStub(ExternalSupertypeSourceInterface::class);
                $source->method('isConfigured')->willReturn(true);
                $source->method('supertypesOf')->willReturnCallback(static function (string $query) use ($bridge, &$calls): ExternalSupertypes {
                    $calls[] = $query;
                    return $query === 'Bridge' ? $bridge : ExternalSupertypes::notPlaced();
                });
                $accepted = new ClassContextFactory();
                $accepted->bindExternalSupertypeSource($source);
                $accepted->bindGraph($graph, self::paths($bodies));
                $path = $invoice->logical->symbolPath;
                $original = $accepted->build($path);
                $before = [$calls, $accepted->observations()];
                $safe = (new UncontestedFacts($graph, [], AssignmentWork::forPlacement()))->bindWitnesses($accepted);
                $answer = $safe->build($path);
                $expected = match ($case) {
                    'none' => CriterionOutcome::DoesNotMatch,
                    'method' => CriterionOutcome::Matches,
                    default => CriterionOutcome::Undecidable,
                };
                foreach (['Stringable', 'Flag'] as $criterion) {
                    $spec = new MembershipSpec(implements: [$criterion]);
                    self::assertSame($expected, LayerCriteriaMatcher::reachMembership($answer, $spec), "$name $case $criterion");
                }
                self::assertTrue($answer->interfacesKnown());
                if ($case === 'method') {
                    self::assertSame(CriterionOutcome::DoesNotMatch, LayerCriteriaMatcher::reachMembership($answer, new MembershipSpec(extends: ['Stringable'])));
                }
                if ($name === 'mArked' && $case === 'none') {
                    self::assertFalse($original->implicitStringableKnown);
                    self::assertTrue($answer->implicitStringableKnown);
                }
                self::assertSame($before, [$calls, $accepted->observations()]);
            }
        }
    }

    #[Test]
    #[TestWith(['method'])]
    #[TestWith(['none'])]
    #[TestWith(['alias'])]
    #[TestWith(['missing'])]
    #[TestWith(['terminal'])]
    #[TestWith(['terminal positive'])]
    #[TestWith(['terminal alias'])]
    #[TestWith(['method before alias'])]
    public function itChecksOnlyTheBridgeDoubtsPresentWhenEachSubjectWasBuilt(string $case): void
    {
        $early = self::body('Early', true);
        $late = self::body('Late', true);
        $marked = self::body('Marked', str_starts_with($case, 'method'), ClassType::Trait_);
        $bodies = [$early, $late, $marked];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($early, 'Bridge'),
            self::edge($late, 'Bridge'),
        ], $bodies)->graph;
        $traits = match ($case) {
            'missing' => ['mArked', 'Absent'],
            'method before alias' => ['mArked', 'Decorator'],
            default => ['mArked'],
        };
        $interfaces = str_starts_with($case, 'terminal') ? ['ExternalMarker'] : [];
        $bridge = new ExternalSupertypes(true, 'Bridge', ClassType::Class_, null, $interfaces, $traits, false, $case === 'alias', null);
        $source = self::createStub(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $reads = [];
        $source->method('supertypesOf')->willReturnCallback(static function (string $name) use ($bridge, $case, &$reads): ExternalSupertypes {
            $reads[] = $name;
            if ($name === 'ExternalMarker') {
                return new ExternalSupertypes(true, $name, ClassType::Interface_, null, [], [], $case === 'terminal positive', $case === 'terminal alias', null);
            }
            if ($name === 'Decorator') {
                return new ExternalSupertypes(true, $name, ClassType::Trait_, null, [], [], false, true, null);
            }
            return $name === 'Bridge' ? $bridge : ExternalSupertypes::notPlaced();
        });
        $accepted = new ClassContextFactory();
        $accepted->bindExternalSupertypeSource($source);
        $accepted->bindGraph($graph, self::paths($bodies));
        $a = $early->logical->symbolPath;
        $b = $late->logical->symbolPath;
        $first = $accepted->build($a);
        self::assertTrue($first->implicitStringableKnown);
        $parent = SymbolPath::fromClassFqn('Bridge');
        self::assertSame($case === 'terminal positive', $accepted->build($parent)->implicitStringableKnown);
        self::assertSame($first, $accepted->build($a));
        self::assertSame($case === 'terminal positive', $accepted->build($b)->implicitStringableKnown);
        $before = [$reads, $accepted->observations()];
        foreach ([[$a, $b], [$b, $a]] as $paths) {
            $safe = (new UncontestedFacts($graph, [], AssignmentWork::forPlacement()))->bindWitnesses($accepted);
            foreach ($paths as $path) {
                $answer = $safe->build($path);
                self::assertSame($path === $a || \in_array($case, ['method', 'method before alias', 'none', 'terminal', 'terminal positive'], true), $answer->implicitStringableKnown);
                self::assertContains('Stringable', $answer->interfaces);
            }
            self::assertSame(['Bridge', ...$interfaces], array_keys($safe->observations()[1]));
            self::assertSame($before, [$reads, $accepted->observations()]);
        }
    }

    #[Test]
    public function itUsesTheExactObservationCutoffWhenTheSubjectAlsoHadItsOwnStaleDoubt(): void
    {
        $invoice = self::body('Invoice');
        $bodies = [$invoice, self::body('Marked', true, ClassType::Trait_)];
        $graph = AdjacencyGraphBuilder::builder()->build([self::edge($invoice, 'Bridge')], $bodies)->graph;
        $source = self::createStub(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $reads = [];
        $source->method('supertypesOf')->willReturnCallback(static function (string $name) use (&$reads): ExternalSupertypes {
            $reads[] = $name;

            return match ($name) {
                'Bridge' => new ExternalSupertypes(true, $name, ClassType::Class_, 'Lib\P', [], ['mArked'], false, false, null),
                'Lib\P', 'Lib\p' => new ExternalSupertypes(true, $name, ClassType::Class_, null, [], [], false, true, null),
                default => ExternalSupertypes::notPlaced(),
            };
        });
        $accepted = new ClassContextFactory();
        $accepted->bindExternalSupertypeSource($source);
        $early = SymbolPath::fromClassFqn('invoice');
        $late = $invoice->logical->symbolPath;
        $parent = SymbolPath::fromClassFqn('Lib\P');
        foreach ([$early, $late] as $first) {
            $second = $first === $early ? $late : $early;
            $accepted->bindGraph($graph, self::paths($bodies));
            self::assertSame(['Invoice' => 0], $accepted->methodDoubts());
            $accepted->build(SymbolPath::fromClassFqn('Lib\p'));
            $initial = $accepted->build($first);
            self::assertFalse($initial->implicitStringableKnown);
            self::assertSame('Invoice', $initial->fqn);
            $accepted->build($parent);
            self::assertSame($initial, $accepted->build($first));
            self::assertFalse($accepted->build($second)->implicitStringableKnown);
            self::assertSame(['Invoice' => 0, 'Lib\p' => 1, 'Lib\P' => 3], $accepted->methodDoubts());
            $before = [$reads, $accepted->observations()];
            $safe = (new UncontestedFacts($graph, [], AssignmentWork::forPlacement()))->bindWitnesses($accepted);
            self::assertFalse($safe->build($second)->implicitStringableKnown);
            self::assertTrue($safe->build($first)->implicitStringableKnown);
            self::assertContains('Stringable', $safe->build($second)->interfaces);
            self::assertSame($before, [$reads, $accepted->observations()]);
        }
    }

    #[Test]
    public function itDropsAnOldDoubtWhenTheOnlyPathToItsSourceDisappears(): void
    {
        $subject = self::body('SimpleXMLElement');
        $stringable = self::body('Stringable', type: ClassType::Interface_);
        $flag = self::body('Flag', type: ClassType::Interface_);
        $bodies = [$subject, $stringable, $flag];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($stringable, 'Flag'),
            self::edge($flag, 'Absent'),
        ], $bodies)->graph;
        $accepted = new ClassContextFactory();
        $accepted->bindGraph($graph, self::paths($bodies));
        $path = $subject->logical->symbolPath;
        self::assertFalse($accepted->build($path)->implicitStringableKnown);
        self::assertContains('Flag', $accepted->build($path)->interfaces);
        $safe = (new UncontestedFacts($graph, [], AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        self::assertTrue($safe->build($path)->implicitStringableKnown);
        self::assertSame([], $safe->build($path)->interfaces);
        $copy = new ClassContextFactory();
        $copy->bindGraph($graph, self::paths($bodies));
        $copy->reuseObserved($accepted, $path);
        self::assertNull($copy->methodDoubts());
        $incomplete = (new UncontestedFacts($graph, [], AssignmentWork::forPlacement()))->bindWitnesses($copy);
        self::assertFalse($incomplete->build($path)->implicitStringableKnown);
    }

    #[Test]
    #[TestWith(['interface'])]
    #[TestWith(['trait'])]
    public function itDoesNotTransferASkippedSourceOrAnInterfaceCutToTheClassParent(string $kind): void
    {
        $subject = self::body('Invoice');
        $bodies = [$subject, self::body('Marked', true, ClassType::Trait_)];
        $graph = AdjacencyGraphBuilder::builder()->build([self::edge($subject, 'Bridge')], $bodies)->graph;
        $bridge = new ExternalSupertypes(
            true,
            'Bridge',
            ClassType::Class_,
            null,
            $kind === 'interface' ? ['Absent'] : [],
            $kind === 'trait' ? ['mArked', 'Absent'] : ['mArked'],
            false,
            false,
            null,
        );
        $source = self::createStub(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $source->method('supertypesOf')->willReturnCallback(static fn(string $name): ExternalSupertypes => $name === 'Bridge' ? $bridge : ExternalSupertypes::notPlaced());
        $accepted = new ClassContextFactory();
        $accepted->bindExternalSupertypeSource($source);
        $accepted->bindGraph($graph, self::paths($bodies));
        $path = $subject->logical->symbolPath;
        self::assertFalse($accepted->build($path)->implicitStringableKnown);
        $safe = (new UncontestedFacts($graph, [], AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        $answer = $safe->build($path);
        self::assertSame(CriterionOutcome::DoesNotMatch, LayerCriteriaMatcher::reachMembership($answer, new MembershipSpec(extends: ['Stringable'])));
        self::assertSame(CriterionOutcome::Matches, LayerCriteriaMatcher::reachMembership($answer, new MembershipSpec(implements: ['Stringable'])));
        self::assertSame($kind === 'interface' ? CriterionOutcome::Undecidable : CriterionOutcome::DoesNotMatch, LayerCriteriaMatcher::reachMembership($answer, new MembershipSpec(implements: ['Other'])));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itPreservesAnObservedAliasBeyondTheBuiltinMethodLookup(bool $parentFirst): void
    {
        $invoice = self::body('Invoice');
        $node = self::body('DOMNode', true);
        $bodies = [$invoice, $node];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($invoice, 'DOMElement'),
            self::edge($node, 'Lib\P'),
        ], $bodies)->graph;
        $source = $this->createMock(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $source->expects(self::once())->method('supertypesOf')->with('Lib\P')
            ->willReturn(new ExternalSupertypes(true, 'Lib\P', ClassType::Class_, null, [], [], false, true, null));
        $accepted = new ClassContextFactory();
        $accepted->bindExternalSupertypeSource($source);
        $accepted->bindGraph($graph, self::paths($bodies));
        $parent = SymbolPath::fromClassFqn('Lib\P');
        if ($parentFirst) {
            $accepted->build($parent);
        }
        $path = $invoice->logical->symbolPath;
        $ordinary = $accepted->build($path);
        $accepted->build($parent);
        self::assertSame(!$parentFirst, $ordinary->implicitStringableKnown);
        $safe = (new UncontestedFacts($graph, [], AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        $answer = $safe->build($path);
        self::assertSame(['DOMElement', 'DOMNode', 'Lib\P'], $answer->parentClasses);
        self::assertContains('Stringable', $answer->interfaces);
        self::assertSame(!$parentFirst, $answer->implicitStringableKnown);
        $spec = new MembershipSpec(extends: ['Stringable']);
        self::assertSame($parentFirst ? CriterionOutcome::Undecidable : CriterionOutcome::DoesNotMatch, LayerCriteriaMatcher::reachMembership($answer, $spec));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itBoundsOnlyTheKindThatCanReceiveTheImplicitEdge(bool $interface): void
    {
        $type = $interface ? ClassType::Interface_ : ClassType::Class_;
        $consumer = self::body('Consumer', type: $type);
        $trait = self::body('T', true, ClassType::Trait_);
        $stringable = self::body('Stringable', type: ClassType::Interface_);
        $marked = self::body('Marked', type: ClassType::Interface_);
        $bodies = [$consumer, $trait, $stringable, $marked];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($consumer, 'T', DependencyType::TraitUse),
            self::edge($stringable, 'Marked'),
            self::edge($marked, 'Stringable'),
        ], $bodies)->graph;
        $accepted = new ClassContextFactory();
        $accepted->bindGraph($graph, self::paths($bodies));
        $path = $consumer->logical->symbolPath;
        $ordinary = $accepted->build($path);
        self::assertContains('Marked', $ordinary->interfaces);
        $safe = (new UncontestedFacts($graph, ['t' => true], AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        $answer = $safe->build($path);
        self::assertNotContains('Marked', $answer->interfaces);
        self::assertSame(CriterionOutcome::Undecidable, LayerCriteriaMatcher::reachMembership($answer, new MembershipSpec(implements: ['Marked'])));
        self::assertSame($interface ? CriterionOutcome::Undecidable : CriterionOutcome::DoesNotMatch, LayerCriteriaMatcher::reachMembership($answer, new MembershipSpec(extends: ['Marked'])));
        self::assertSame(CriterionOutcome::DoesNotMatch, LayerCriteriaMatcher::reachMembership($answer, new MembershipSpec(implements: ['Other'], extends: ['Other'])));
        self::assertSame($ordinary, $accepted->build($path));
        self::assertSame(array_keys(get_object_vars($ordinary)), array_keys(get_object_vars($answer)));
        self::assertSame(['parentChain', 'interfaces'], array_keys($ordinary->ancestryCuts));
        self::assertTrue($answer->hasConditionalAncestry());

        $exclude = new ExcludeSpec(implements: ['Marked']);
        $spec = new MembershipSpec(implements: ['Other', 'Stringable'], exclude: $exclude);
        $facts = new RepeatedFacts(new ExpansionWork(AssignmentWork::forPlacement()));
        $evaluate = LayerCriteriaMatcher::alternatives($answer, $spec, $facts);
        LayerCriteriaMatcher::alternatives($answer, $spec, $facts);
        self::assertSame(4, $facts->alternatives());
        self::assertContains(CriterionOutcome::Matches, array_map($evaluate, range(0, 3)));
        self::assertSame(CriterionOutcome::Undecidable, LayerCriteriaMatcher::excludeOutcome($answer, $exclude, []));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itPreservesTheOrdinaryInterfaceFallbackBeforeAddingTheMethod(bool $explicit): void
    {
        $type = ClassType::Interface_;
        $iterator = self::body('Iterator', true, $type);
        $consumer = self::body('Consumer');
        $bodies = [$consumer, $iterator, self::body('Marker', type: $type)];
        $edges = [self::edge($consumer, 'Iterator', DependencyType::Implements)];
        if ($explicit) {
            $edges[] = self::edge($iterator, 'Marker');
        }
        $graph = AdjacencyGraphBuilder::builder()->build($edges, $bodies)->graph;
        $accepted = new ClassContextFactory();
        $accepted->bindGraph($graph, self::paths($bodies));
        $ordinary = $accepted->build($iterator->logical->symbolPath);
        $child = $accepted->build($consumer->logical->symbolPath);
        $safe = (new UncontestedFacts($graph, [], AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        $updated = $safe->build($iterator->logical->symbolPath);
        self::assertContains('Stringable', $updated->parentClasses);
        self::assertContains('Stringable', $updated->interfaces);
        self::assertSame($ordinary->parentClasses, array_values(array_diff($updated->parentClasses, ['Stringable'])));
        self::assertSame($ordinary->interfaces, array_values(array_diff($updated->interfaces, ['Stringable'])));
        $projected = $safe->build($consumer->logical->symbolPath);
        self::assertSame(isset($child->interfaceSet['Traversable']), isset($projected->interfaceSet['Traversable']));
        self::assertSame($explicit, isset($projected->interfaceSet['Marker']));
        self::assertContains('Stringable', $projected->interfaces);
    }

    #[Test]
    public function itOpensAnUnknownTailWithoutEquatingTheMarkerAndTheConditionalEdge(): void
    {
        $subject = self::body('Subject');
        $stringable = self::body('Stringable', type: ClassType::Interface_);
        $bodies = [$subject, $stringable, self::body('T', type: ClassType::Trait_), self::body('Certain', type: ClassType::Interface_)];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($subject, 'T', DependencyType::TraitUse),
            self::edge($subject, 'Certain', DependencyType::Implements),
            self::edge($stringable, 'Missing'),
        ], $bodies)->graph;
        $accepted = new ClassContextFactory();
        $accepted->bindGraph($graph, self::paths($bodies));
        $safe = (new UncontestedFacts($graph, ['t' => true], AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        $answer = $safe->build($subject->logical->symbolPath);
        self::assertSame(CriterionOutcome::Matches, LayerCriteriaMatcher::reachMembership($answer, new MembershipSpec(implements: ['Certain', 'Unknown'])));
        $spec = new MembershipSpec(implements: ['Stringable'], exclude: new ExcludeSpec(implements: ['Unknown']));
        self::assertSame(CriterionOutcome::Undecidable, LayerCriteriaMatcher::reachMembership($answer, $spec));
        $facts = new RepeatedFacts(new ExpansionWork(AssignmentWork::forPlacement()));
        $evaluate = LayerCriteriaMatcher::alternatives($answer, $spec, $facts);
        LayerCriteriaMatcher::alternatives($answer, $spec, $facts);
        self::assertSame(4, $facts->alternatives());
        self::assertContains(CriterionOutcome::Matches, array_map($evaluate, range(0, 3)));
    }

    #[Test]
    #[TestWith([0, false])]
    #[TestWith([255, false])]
    #[TestWith([256, true])]
    public function itCountsTheConditionalHopAgainstTheAncestryLimit(int $depth, bool $open): void
    {
        $invoice = self::body('Invoice');
        $current = self::body('Stringable', type: ClassType::Interface_);
        $bodies = [$invoice, $current, self::body('T', type: ClassType::Trait_)];
        $edges = [self::edge($invoice, 'T', DependencyType::TraitUse)];
        for ($i = 1; $i <= $depth; ++$i) {
            $edges[] = self::edge($current, "Marker$i");
            $bodies[] = $current = self::body("Marker$i", type: ClassType::Interface_);
        }
        $graph = AdjacencyGraphBuilder::builder()->build($edges, $bodies)->graph;
        $accepted = new ClassContextFactory();
        $accepted->bindGraph($graph, self::paths($bodies));
        $safe = (new UncontestedFacts($graph, ['t' => true], AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        $answer = $safe->build($invoice->logical->symbolPath);
        self::assertSame($open ? CriterionOutcome::Undecidable : CriterionOutcome::DoesNotMatch, LayerCriteriaMatcher::reachMembership($answer, new MembershipSpec(implements: ['Other'])));
        self::assertSame(CriterionOutcome::DoesNotMatch, LayerCriteriaMatcher::reachMembership($answer, new MembershipSpec(extends: ['Other'])));
        if ($depth > 0) {
            self::assertSame(CriterionOutcome::Undecidable, LayerCriteriaMatcher::reachMembership($answer, new MembershipSpec(implements: ["Marker$depth"])));
        }
    }

    #[Test]
    public function itKeepsRealThrowablePathsAndSuppressesOnlyTheOrdinarySyntheticDefault(): void
    {
        $exception = self::body('Exception');
        $explicit = self::body('Error');
        $inherited = self::body('Child');
        $node = self::body('DOMElement', true);
        $list = self::body('DOMNodeList', true);
        $bodies = [$exception, $explicit, $inherited, $node, $list, self::body('Override'), self::body('T', type: ClassType::Trait_)];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($exception, 'T', DependencyType::TraitUse),
            self::edge($explicit, 'Throwable', DependencyType::Implements),
            self::edge($inherited, 'RuntimeException'),
            self::edge($list, 'Countable', DependencyType::Implements),
        ], $bodies)->graph;
        $accepted = new ClassContextFactory();
        $accepted->bindGraph($graph, self::paths($bodies));
        foreach (self::paths($bodies) as $path) {
            $accepted->build($path);
        }
        $safe = (new UncontestedFacts($graph, ['t' => true], AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        $unknown = $safe->build($exception->logical->symbolPath);
        self::assertNotContains('Throwable', $unknown->interfaces);
        self::assertNotContains('Stringable', $unknown->interfaces);
        self::assertFalse($unknown->implicitStringableKnown);
        foreach ([$explicit, $inherited] as $body) {
            $answer = $safe->build($body->logical->symbolPath);
            self::assertContains('Throwable', $answer->interfaces);
            self::assertContains('Stringable', $answer->interfaces);
        }
        $dom = $safe->build($node->logical->symbolPath);
        self::assertContains('DOMNode', $dom->parentClasses);
        self::assertContains('DOMChildNode', $dom->interfaces);
        self::assertContains('Stringable', $dom->interfaces);
        self::assertNotContains('Traversable', $safe->build($list->logical->symbolPath)->interfaces);
        self::assertSame(['Attribute'], $safe->build(SymbolPath::fromClassFqn('Override'))->attributeFqns);
    }

    #[Test]
    #[TestWith(['Countable', 'Marked', false])]
    #[TestWith(['Countable', 'mARKED', true])]
    #[TestWith(['cOUNTABLE', 'Marked', true])]
    #[TestWith(['cOUNTABLE', 'mARKED', true])]
    public function itActivatesForEitherSpellingAndNeverForAnUnrelatedInstalledReference(string $builtin, string $project, bool $active): void
    {
        $invoice = self::body('Invoice');
        $marked = self::body('Marked', type: ClassType::Interface_);
        $bodies = [$invoice, $marked];
        $graph = AdjacencyGraphBuilder::builder()->build([self::edge($invoice, 'Bridge')], $bodies)->graph;
        $source = new class ($builtin, $project) implements ExternalSupertypeSourceInterface {
            public int $calls = 0;

            public function __construct(private string $builtin, private string $project) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                ++$this->calls;
                return $fqcn === 'Bridge'
                    ? new ExternalSupertypes(true, 'Bridge', ClassType::Class_, null, [$this->builtin, $this->project, 'vENDOR\Unknown'], [], false, false, null)
                    : ExternalSupertypes::notPlaced();
            }
        };
        $accepted = new ClassContextFactory();
        $accepted->bindExternalSupertypeSource($source);
        $accepted->bindGraph($graph, self::paths($bodies));
        $path = $invoice->logical->symbolPath;
        $ordinary = $accepted->build($path);
        self::assertContains($builtin, $ordinary->interfaces);
        self::assertContains($project, $ordinary->interfaces);
        $before = $accepted->observations();
        $calls = $source->calls;
        $facts = new UncontestedFacts($graph, [], AssignmentWork::forPlacement(), ['invoice' => $path, 'marked' => $marked->logical->symbolPath]);
        self::assertSame($active, $facts->forPlacement($accepted) !== null);
        $answer = ($facts->forPlacement($accepted)?->bindWitnesses($accepted) ?? $accepted)->build($path);
        self::assertContains('Countable', $answer->interfaces);
        self::assertContains('Marked', $answer->interfaces);
        self::assertContains('vENDOR\Unknown', $answer->interfaces);
        self::assertSame($before, $accepted->observations());
        self::assertSame($calls, $source->calls);
    }

    #[Test]
    public function itTraversesAllThreeInstalledRelationsAndKeepsIndependentEvidence(): void
    {
        $invoice = self::body('Invoice');
        $consumer = self::body('Consumer');
        $other = self::body('Other');
        $bodies = [
            $invoice, $consumer, $other, self::body('Base'), self::body('Marker', type: ClassType::Interface_),
            self::body('Mixin', true, ClassType::Trait_), self::body('Stable', type: ClassType::Interface_),
        ];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($invoice, 'Bridge'),
            self::edge($consumer, 'Wrapper', DependencyType::TraitUse),
            self::edge($other, 'Independent'),
        ], $bodies)->graph;
        $answers = [
            'Bridge' => new ExternalSupertypes(true, 'Bridge', ClassType::Class_, 'bASE', ['mARKER', 'sTABLE'], [], false, false, null),
            'Wrapper' => new ExternalSupertypes(true, 'Wrapper', ClassType::Trait_, null, [], ['Mixin'], false, false, null),
            'Independent' => new ExternalSupertypes(true, 'Independent', ClassType::Class_, null, ['Stable'], [], false, false, null),
        ];
        $source = new class ($answers) implements ExternalSupertypeSourceInterface {
            public int $reads = 0;

            /** @param array<string, ExternalSupertypes> $answers */
            public function __construct(private readonly array $answers) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                ++$this->reads;
                return $this->answers[$fqcn] ?? ExternalSupertypes::notPlaced();
            }
        };
        $accepted = new ClassContextFactory();
        $accepted->bindExternalSupertypeSource($source);
        $accepted->bindGraph($graph, self::paths($bodies));
        $accepted->build($invoice->logical->symbolPath);
        self::assertContains('Stringable', $accepted->build($consumer->logical->symbolPath)->interfaces);
        $original = $accepted->build($other->logical->symbolPath);
        $reads = $source->reads;
        $before = $accepted->observations();
        $conflicts = array_fill_keys(['base', 'marker', 'mixin'], true);
        $safe = (new UncontestedFacts($graph, $conflicts, AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        $answer = $safe->build($invoice->logical->symbolPath);
        self::assertSame(['Bridge', 'Base'], $answer->parentClasses);
        self::assertEqualsCanonicalizing(['Marker', 'Stable'], $answer->interfaces);
        self::assertEqualsCanonicalizing(['Base', 'Marker'], $answer->chainStopsAt());
        $trait = $safe->build($consumer->logical->symbolPath);
        self::assertFalse($trait->implicitStringableKnown);
        self::assertNotContains('Stringable', $trait->interfaces);
        self::assertSame($original, $safe->build($other->logical->symbolPath));
        self::assertTrue($original->interfacesKnown());
        self::assertSame($reads, $source->reads);
        self::assertSame($before, $accepted->observations());
    }

    #[Test]
    #[TestWith(['IntlDateFormatter', false])]
    #[TestWith(['IntlDateFormatter', true])]
    #[TestWith(['SimpleXMLElement', false])]
    #[TestWith(['SimpleXMLElement', true])]
    public function itUsesTheProjectMethodBeforeNestedTraitsAndPhp(string $name, bool $own): void
    {
        $consumer = self::body($name, $own);
        $outer = self::body('OuterTrait', type: ClassType::Trait_);
        $inner = self::body('InnerTrait', true, ClassType::Trait_);
        $bodies = [$consumer, $outer, $inner];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($consumer, 'OuterTrait', DependencyType::TraitUse),
            self::edge($outer, 'InnerTrait', DependencyType::TraitUse),
        ], $bodies)->graph;
        $accepted = new ClassContextFactory();
        $accepted->bindGraph($graph, self::paths($bodies));
        $path = $consumer->logical->symbolPath;
        $ordinary = $accepted->build($path);
        self::assertSame($name === 'SimpleXMLElement', isset($ordinary->interfaceSet['Stringable']));
        $safe = new UncontestedFacts($graph, ['innertrait' => true], AssignmentWork::forPlacement());
        $answer = $safe->bindWitnesses($accepted)->build($path);
        self::assertSame($own, isset($answer->interfaceSet['Stringable']));
        self::assertSame($own, $answer->implicitStringableKnown);
        self::assertTrue($answer->parentChainKnown());
        self::assertSame([], $answer->parentClasses);
        self::assertTrue($answer->declarationAnalysed);
        self::assertSame($ordinary, $accepted->build($path));
    }

    #[Test]
    public function itCutsASingleGappedHeaderButKeepsIncomingAndDerivedNames(): void
    {
        $invoice = self::body('Invoice', true);
        $node = self::body('DOMNode');
        $child = self::body('DOMChildNode', type: ClassType::Interface_);
        $stringable = self::body('Stringable', type: ClassType::Interface_);
        $bodies = [$invoice, $node, $child, $stringable, self::body('Override')];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($invoice, 'DOMElement'),
            self::edge($node, 'Marked', DependencyType::Implements),
            self::edge($child, 'Marked'),
            self::edge($stringable, 'Marked'),
        ], $bodies)->graph;
        $accepted = new ClassContextFactory();
        $accepted->bindGraph($graph, self::paths($bodies));
        $path = $invoice->logical->symbolPath;
        self::assertContains('Marked', $accepted->build($path)->interfaces);
        $conflicts = array_fill_keys(['domnode', 'domchildnode', 'stringable', 'override'], true);
        $safe = (new UncontestedFacts($graph, $conflicts, AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        $answer = $safe->build($path);
        self::assertSame(['DOMElement', 'DOMNode'], $answer->parentClasses);
        self::assertContains('DOMChildNode', $answer->interfaces);
        self::assertContains('Stringable', $answer->interfaces);
        self::assertNotContains('Marked', $answer->interfaces);
        self::assertEqualsCanonicalizing(['DOMNode', 'DOMChildNode', 'Stringable'], $answer->chainStopsAt());
        $override = $safe->build(SymbolPath::fromClassFqn('oVERRIDE'));
        self::assertSame('Override', $override->fqn);
        self::assertFalse($override->declarationAnalysed);
        self::assertSame([], $override->attributeFqns);
        self::assertSame([], $override->memberAttributeFqns);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itKeepsPriorAliasDoubtWithoutReadingOrCompletingEitherCache(bool $parentFirst): void
    {
        $a = self::body('A', true);
        $affected = self::body('Affected', true);
        $cold = self::body('Cold', true);
        $bodies = [$a, $affected, $cold, self::body('Dup', type: ClassType::Trait_)];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($a, 'Lib\P'),
            self::edge($affected, 'Lib\P'),
            self::edge($affected, 'Dup', DependencyType::TraitUse),
            self::edge($cold, 'Missing'),
        ], $bodies)->graph;
        $source = $this->createMock(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $source->expects(self::once())->method('supertypesOf')->with('Lib\P')
            ->willReturn(new ExternalSupertypes(true, 'Lib\P', ClassType::Class_, null, [], [], false, true, null));
        $accepted = new ClassContextFactory();
        $accepted->bindExternalSupertypeSource($source);
        $accepted->bindGraph($graph, self::paths($bodies));
        $p = SymbolPath::fromClassFqn('Lib\P');
        if ($parentFirst) {
            $accepted->build($p);
        }
        $original = $accepted->build($a->logical->symbolPath);
        $accepted->build($affected->logical->symbolPath);
        $accepted->build($p);
        self::assertSame(!$parentFirst, $original->implicitStringableKnown);
        $before = $accepted->observations();
        $facts = new UncontestedFacts($graph, ['dup' => true], AssignmentWork::forPlacement());
        $safe = $facts->bindWitnesses($accepted);
        self::assertSame($safe, $facts->bindWitnesses($accepted));
        self::assertSame($original, $safe->build($a->logical->symbolPath));
        $rebuilt = $safe->build($affected->logical->symbolPath);
        self::assertSame(!$parentFirst, $rebuilt->implicitStringableKnown);
        self::assertContains('Stringable', $rebuilt->interfaces);
        self::assertSame(['Missing'], $safe->build($cold->logical->symbolPath)->chainStopsAt());
        self::assertSame($before, $accepted->observations());
    }

    #[Test]
    #[TestWith([10, 134217728])]
    #[TestWith([4000000, 100000])]
    public function itChargesTheObservedInstallationBeforeCopyingIt(int $entries, int $bytes): void
    {
        $body = self::body('A');
        $graph = AdjacencyGraphBuilder::builder()->build([self::edge($body, 'P')], [$body])->graph;
        $source = self::createStub(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $source->method('supertypesOf')->willReturnCallback(static fn(string $name): ExternalSupertypes => $name === 'P'
            ? new ExternalSupertypes(true, 'P', ClassType::Class_, str_repeat('MiXeD', 30000), [], [], false, false, null)
            : ExternalSupertypes::unreadable('unavailable'));
        $accepted = new ClassContextFactory();
        $accepted->bindExternalSupertypeSource($source);
        $accepted->bindGraph($graph, self::paths([$body]));
        $accepted->build($body->logical->symbolPath);
        $facts = new UncontestedFacts($graph, ['a' => true], (new RootWork($entries, $bytes))->assignment);
        $this->expectException(AssignmentLimit::class);
        $facts->bindWitnesses($accepted);
    }

    private static function body(string $name, bool $own = false, ClassType $type = ClassType::Class_): ClassLikeDeclaration
    {
        $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString("$name.php"), DeclarationOrdinal::fromRank(0));
        return ClassLikeDeclaration::of($path, $type, $own, false);
    }

    private static function edge(ClassLikeDeclaration $body, string $target, DependencyType $type = DependencyType::Extends): Dependency
    {
        return Dependency::ofKind($body->declaration, new LogicalClassPath(SymbolPath::fromClassFqn($target)), $type, Location::none());
    }

    /**
     * @param list<ClassLikeDeclaration> $bodies
     *
     * @return list<SymbolPath>
     */
    private static function paths(array $bodies): array
    {
        return array_map(static fn(ClassLikeDeclaration $body) => $body->logical->symbolPath, $bodies);
    }
}
