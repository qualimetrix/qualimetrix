<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriteriaEvaluation;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TupleExtractor;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterion;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterionKind;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

/**
 * The border of the analysed set, read as a border rather than as an answer.
 *
 * `extends`, `implements` and `attributes` are answered from declaration edges
 * the run recorded. Where those run out, the lists are empty, and an empty list
 * used to mean "this class has no parents" rather than "this run did not look".
 * The distinction is invisible in the result of a single lookup, so every test
 * here pairs the broken shape with the control that must keep working.
 *
 * **Exactly which shape breaks.** A criterion naming the class's own DIRECT
 * parent is fine even when that parent is vendor code: the edge was recorded
 * from the analysed child. Only a link further up the chain is missing, which
 * is why {@see itMatchesACriterionNamingADirectParentOutsideTheAnalysedSet()}
 * and {@see itCannotDecideExtendsWhenAMidChainLinkIsOutsideTheAnalysedSet()}
 * sit next to each other.
 */
#[CoversClass(CriterionOutcome::class)]
#[CoversClass(CriteriaEvaluation::class)]
#[CoversClass(LayerCriteriaMatcher::class)]
#[CoversClass(ClassContextFactory::class)]
#[CoversClass(LayerDefinition::class)]
#[CoversClass(LayerRegistry::class)]
#[CoversClass(TupleExtractor::class)]
#[CoversClass(LayerExpansionStage::class)]
final class UndecidableMembershipTest extends TestCase
{
    private const string CHILD_NS = 'App\\Web';

    private const string CHILD = 'App\\Web\\OrderController';

    private const string MIDDLE = 'Vendor\\Lib\\Middle';

    private const string BASE = 'Vendor\\Lib\\Base';

    private const string UNRELATED_BASE = 'App\\Testing\\Base';

    #[Test]
    public function itMatchesACriterionNamingADirectParentOutsideTheAnalysedSet(): void
    {
        // The narrow boundary of the defect: the child was analysed, so its own
        // `extends` edge exists and names the vendor parent. Nothing here is
        // undecidable, and a cure that made it so would turn every
        // vendor-anchored layer into a coverage gap.
        $registry = $this->registryFor(
            new MembershipSpec(extends: [self::BASE]),
            [[self::CHILD, self::BASE, DependencyType::Extends]],
        );

        self::assertSame('web', $registry->resolveLayer($this->child()));
        self::assertSame([], $registry->undecidedLayers($this->child()));
    }

    #[Test]
    public function itCannotDecideExtendsWhenAMidChainLinkIsOutsideTheAnalysedSet(): void
    {
        // `App\Web\OrderController extends Vendor\Lib\Middle extends
        // Vendor\Lib\Base`, with only the child analysed. The walk stops at
        // Middle, so the criterion naming Base is not answered — and used to
        // report a confident non-match.
        $registry = $this->registryFor(
            new MembershipSpec(extends: [self::BASE]),
            [[self::CHILD, self::MIDDLE, DependencyType::Extends]],
        );

        self::assertNull($registry->resolveLayer($this->child()), 'An unproven membership is not a membership.');
        self::assertSame(
            ['web'],
            $registry->undecidedLayers($this->child()),
            'The layer the run could not answer must be nameable, or the gap reads as an ordinary one.',
        );
    }

    #[Test]
    public function itDecidesTheSameChainOnceEveryLinkIsAnalysed(): void
    {
        // Control for the case above: same criterion, same two edges, and the
        // middle link inside the analysed set. A decided answer, both ways.
        $registry = $this->registryFor(
            new MembershipSpec(extends: [self::BASE]),
            [
                [self::CHILD, self::MIDDLE, DependencyType::Extends],
                [self::MIDDLE, self::BASE, DependencyType::Extends],
            ],
            analysed: [self::CHILD, self::MIDDLE],
        );

        self::assertSame('web', $registry->resolveLayer($this->child()));
        self::assertSame([], $registry->undecidedLayers($this->child()));

        // The negative half needs every node of the chain analysed, the root
        // included: a walk that stops on an analysed class has seen that
        // class's own parents and knows there are none, while one that stops on
        // `Vendor\Lib\Base` has not — Base may well extend the named type.
        $absent = $this->registryFor(
            new MembershipSpec(extends: ['Vendor\\Lib\\Unrelated']),
            [
                [self::CHILD, self::MIDDLE, DependencyType::Extends],
                [self::MIDDLE, self::BASE, DependencyType::Extends],
            ],
            analysed: [self::CHILD, self::MIDDLE, self::BASE],
        );

        self::assertNull($absent->resolveLayer($this->child()));
        self::assertSame(
            [],
            $absent->undecidedLayers($this->child()),
            'A chain walked to its end inside the analysed set is a decided non-match, not a doubt.',
        );
    }

    #[Test]
    public function itCannotDecideImplementsWhenTheChainIsTruncated(): void
    {
        $registry = $this->registryFor(
            new MembershipSpec(implements: ['Vendor\\Lib\\Marker']),
            [[self::CHILD, self::MIDDLE, DependencyType::Extends]],
        );

        self::assertSame(['web'], $registry->undecidedLayers($this->child()));
    }

    #[Test]
    public function itCannotDecideAttributesForASymbolTheRunNeverAnalysed(): void
    {
        // The other half of the same mechanism, and the one that reaches every
        // dependency-edge end: a symbol seen only as an edge TARGET carries no
        // attribute facts at all, and `attributes:` used to answer "no" about
        // it. Attributes sit on the class itself, so an analysed class is
        // always decided — only this case is not.
        $registry = $this->registryFor(
            new MembershipSpec(attributes: ['Vendor\\Lib\\AsEntity']),
            [[self::CHILD, self::MIDDLE, DependencyType::Extends]],
        );

        self::assertSame([], $registry->undecidedLayers($this->child()), 'The analysed child is decided.');
        self::assertSame(
            ['web'],
            $registry->undecidedLayers(SymbolPath::forClass('Vendor\\Lib', 'Middle')),
            'The unanalysed edge end is not.',
        );
    }

    /**
     * Patterns and suffixes use the FQN. The other four kinds need declaration facts.
     *
     * @return iterable<string, array{0: MembershipSpec, 1: bool}>
     */
    public static function provideEveryCriterionKind(): iterable
    {
        yield 'patterns' => [new MembershipSpec(patterns: ['App\\Nowhere\\**']), false];
        yield 'suffix' => [new MembershipSpec(suffix: ['Absent']), false];
        yield 'attributes' => [new MembershipSpec(attributes: ['Vendor\\Lib\\AsEntity']), true];
        yield 'member attributes' => [new MembershipSpec(memberAttributes: ['Vendor\\Lib\\AsEntity']), true];
        yield 'implements' => [new MembershipSpec(implements: ['Vendor\\Lib\\Marker']), true];
        yield 'extends' => [new MembershipSpec(extends: [self::BASE]), true];
    }

    #[Test]
    #[DataProvider('provideEveryCriterionKind')]
    public function itDecidesEveryFqnAnsweredKindAndOnlyDoubtsTheFactAnsweredOnes(
        MembershipSpec $membership,
        bool $undecidableWithoutFacts,
    ): void {
        // One subject the run never analysed: every kind that reads declaration
        // facts is blind about it, every kind that reads the FQN is not.
        $registry = $this->registryFor(
            $membership,
            [[self::CHILD, self::MIDDLE, DependencyType::Extends]],
        );

        $subject = SymbolPath::forClass('Vendor\\Lib', 'Middle');

        self::assertNull($registry->resolveLayer($subject), 'None of these criteria can match this subject.');
        self::assertSame(
            $undecidableWithoutFacts ? ['web'] : [],
            $registry->undecidedLayers($subject),
        );
    }

    #[Test]
    public function itKeepsAHitFoundOnATruncatedChain(): void
    {
        // Evidence that was found stands: truncation can hide a match, never
        // invent one, so a positive hit is conclusive whatever the walk missed.
        $registry = $this->registryFor(
            new MembershipSpec(extends: [self::MIDDLE]),
            [[self::CHILD, self::MIDDLE, DependencyType::Extends]],
        );

        self::assertSame('web', $registry->resolveLayer($this->child()));
        self::assertSame([], $registry->undecidedLayers($this->child()));
    }

    #[Test]
    public function itLetsADecidedHitSettleAnUndecidableSiblingKindUnderMatchAny(): void
    {
        // Kleene OR: one kind that fired decides the layer regardless of a
        // sibling kind nobody could answer.
        $registry = $this->registryFor(
            new MembershipSpec(patterns: [self::CHILD_NS . '\\**'], extends: [self::BASE]),
            [[self::CHILD, self::MIDDLE, DependencyType::Extends]],
        );

        self::assertSame('web', $registry->resolveLayer($this->child()));
        self::assertSame([], $registry->undecidedLayers($this->child()));
    }

    #[Test]
    public function itLetsADecidedMissSettleAnUndecidableSiblingKindUnderMatchAll(): void
    {
        // Kleene AND, the mirror: one kind that definitively did not fire
        // decides the layer, so the undecidable sibling changes nothing.
        $registry = $this->registryFor(
            new MembershipSpec(
                patterns: ['App\\Nowhere\\**'],
                extends: [self::BASE],
                mode: MatchMode::All,
            ),
            [[self::CHILD, self::MIDDLE, DependencyType::Extends]],
        );

        self::assertNull($registry->resolveLayer($this->child()));
        self::assertSame(
            [],
            $registry->undecidedLayers($this->child()),
            'Under `all`, a criterion that failed settles the layer without the doubtful one.',
        );
    }

    #[Test]
    public function itCannotDecideMatchAllWhenEveryOtherKindFired(): void
    {
        $registry = $this->registryFor(
            new MembershipSpec(
                patterns: [self::CHILD_NS . '\\**'],
                extends: [self::BASE],
                mode: MatchMode::All,
            ),
            [[self::CHILD, self::MIDDLE, DependencyType::Extends]],
        );

        self::assertNull($registry->resolveLayer($this->child()));
        self::assertSame(['web'], $registry->undecidedLayers($this->child()));
    }

    #[Test]
    public function itKeepsMembershipAndPublishesTheDoubtWhenTheExcludeClauseCannotBeAnswered(): void
    {
        // The positive criteria caught the class; whether the clause that would
        // remove it fires is unknown. Withdrawing the membership would leave
        // the class in no layer and its edges unjudged — a missing answer,
        // worse than the doubtful one — so the match stands and the doubt is
        // published through the same exit an unanswered earlier layer uses.
        $registry = $this->registryFor(
            new MembershipSpec(
                patterns: [self::CHILD_NS . '\\**'],
                exclude: new ExcludeSpec(extends: [self::BASE]),
            ),
            [[self::CHILD, self::MIDDLE, DependencyType::Extends]],
        );

        self::assertSame('web', $registry->resolveLayer($this->child()));
        self::assertSame(['web'], $registry->undecidedLayers($this->child()));
        self::assertSame([self::MIDDLE], $registry->chainStopsAt($this->child()));
        self::assertSame(
            [],
            $registry->excludedLayers($this->child()),
            'A clause nobody could evaluate did not fire, so it must not be counted as one that did.',
        );
    }

    #[Test]
    public function itDoesNotWithdrawALaterLayersMatchBecauseAnEarlierOneIsUndecidable(): void
    {
        // Deliberate: dropping the decided match would leave the class in no
        // layer, so no allow-list would judge its edges and real violations
        // would stop being reported. The match stands; the doubt is published
        // beside it.
        $registry = new LayerRegistry(
            [
                new LayerDefinition('vendorish', new MembershipSpec(extends: [self::BASE])),
                new LayerDefinition('web', new MembershipSpec(patterns: [self::CHILD_NS . '\\**'])),
            ],
            new ClassContextFactory(),
        );
        $registry->bindGraph(
            self::graphWith([[self::CHILD, self::MIDDLE, DependencyType::Extends]]),
            [$this->child()],
        );

        self::assertSame('web', $registry->resolveLayer($this->child()));
        self::assertSame(['vendorish'], $registry->undecidedLayers($this->child()));
    }

    #[Test]
    public function itDoesNotNameALayerDeclaredAfterTheAssignedOneAsUndecided(): void
    {
        // First match wins, so a layer declared after the assigned one could
        // not have owned the class whatever it answered. Naming it would tell
        // every reader of this list that the assignment can change when it
        // cannot.
        $registry = new LayerRegistry(
            [
                new LayerDefinition('web', new MembershipSpec(patterns: [self::CHILD_NS . '\\**'])),
                new LayerDefinition('vendorish', new MembershipSpec(extends: [self::BASE])),
            ],
            new ClassContextFactory(),
        );
        $registry->bindGraph(
            self::graphWith([[self::CHILD, self::MIDDLE, DependencyType::Extends]]),
            [$this->child()],
        );

        self::assertSame('web', $registry->resolveLayer($this->child()));
        self::assertSame([], $registry->undecidedLayers($this->child()));
        self::assertSame([], $registry->chainStopsAt($this->child()));
    }

    #[Test]
    public function itNamesAnUnansweredExcludeWhateverLayerWonTheClass(): void
    {
        // A different question from the one above: not "can the assignment
        // change" but "did this clause ever answer". The clause on `infra`
        // went unanswered even though `web` won the class.
        $registry = new LayerRegistry(
            [
                new LayerDefinition('web', new MembershipSpec(patterns: [self::CHILD_NS . '\\**'])),
                new LayerDefinition('infra', new MembershipSpec(
                    patterns: ['App\\**'],
                    exclude: new ExcludeSpec(extends: [self::BASE]),
                )),
            ],
            new ClassContextFactory(),
        );
        $registry->bindGraph(
            self::graphWith([[self::CHILD, self::MIDDLE, DependencyType::Extends]]),
            [$this->child()],
        );

        self::assertSame([], $registry->undecidedLayers($this->child()));
        self::assertSame(['infra'], $registry->unansweredExcludeLayers($this->child()));
        self::assertSame([], $registry->contenders($this->child()), 'Nothing bears on the assignment, so nothing contests it.');
    }

    #[Test]
    public function itNamesEveryLayerThatCouldStillOwnAClassWhoseAssignmentIsInDoubt(): void
    {
        // `app` won the class on a match its own `exclude:` may withdraw. If
        // it does, `vendorish` — which the run could not answer either — or
        // else `web` owns the class; `rest`, declared after a match the run
        // established, could not own it whatever happened before it.
        $registry = new LayerRegistry(
            [
                new LayerDefinition('app', new MembershipSpec(
                    patterns: ['App\\**'],
                    exclude: new ExcludeSpec(extends: [self::BASE]),
                )),
                new LayerDefinition('vendorish', new MembershipSpec(extends: [self::BASE])),
                new LayerDefinition('web', new MembershipSpec(patterns: [self::CHILD_NS . '\\**'])),
                new LayerDefinition('rest', new MembershipSpec(patterns: ['**'])),
            ],
            new ClassContextFactory(),
        );
        $registry->bindGraph(
            self::graphWith([[self::CHILD, self::MIDDLE, DependencyType::Extends]]),
            [$this->child()],
        );

        self::assertSame('app', $registry->resolveLayer($this->child()));
        self::assertSame(['app', 'vendorish'], $registry->undecidedLayers($this->child()));
        self::assertSame(['app', 'vendorish', 'web'], $registry->contenders($this->child()));
        self::assertSame(['app', 'vendorish', 'web'], $registry->possibleOwners($this->child()));
        // The first established match is where the contest stops, and every
        // match behind it loses the class whatever `app`'s clause answers.
        self::assertSame(['web', 'rest'], array_map(
            static fn(LayerMatch $match): string => $match->layerName,
            $registry->establishedMatches($this->child()),
        ));
    }

    #[Test]
    public function itKeepsANamespaceSymbolDecisive(): void
    {
        // A namespace has no parents and no attributes, and that IS the answer
        // — a cure that made every namespace lookup undecidable would flood the
        // gap report with symbols no layer was ever meant to claim.
        $registry = $this->registryFor(
            new MembershipSpec(extends: [self::BASE]),
            [[self::CHILD, self::MIDDLE, DependencyType::Extends]],
        );

        $namespace = SymbolPath::forNamespace(self::CHILD_NS);

        self::assertNull($registry->resolveLayer($namespace));
        self::assertSame([], $registry->undecidedLayers($namespace));
    }

    #[Test]
    public function itAnswersDecisivelyWhenNoAnalysedUniverseWasBound(): void
    {
        // A registry assembled by hand, with a graph but no universe, cannot
        // tell a chain that ended from one that was cut — and says so by
        // keeping the answers it always gave rather than calling everything
        // doubtful.
        $registry = new LayerRegistry(
            [new LayerDefinition('web', new MembershipSpec(extends: [self::BASE]))],
            new ClassContextFactory(),
        );
        $registry->bindGraph(self::graphWith([[self::CHILD, self::MIDDLE, DependencyType::Extends]]));

        self::assertNull($registry->resolveLayer($this->child()));
        self::assertSame([], $registry->undecidedLayers($this->child()));
    }

    #[Test]
    public function itReportsWhereTheChainWasCut(): void
    {
        // The count alone would not tell a reader which boundary to look at.
        $factory = new ClassContextFactory();
        $factory->bindGraph(
            self::graphWith([[self::CHILD, self::MIDDLE, DependencyType::Extends]]),
            [$this->child()],
        );

        self::assertSame([self::MIDDLE], $factory->build($this->child())->chainStopsAt());
        self::assertTrue($factory->build($this->child())->declarationAnalysed);
    }

    #[Test]
    public function itProducesTheSamePatternEvidenceWithAndWithoutANeutralSuffix(): void
    {
        $context = new ClassContext(self::CHILD, 'OrderController', graphBacked: false);
        foreach ([
            [],
            ['class(App\Web)', 'Other\**'],
            ['class(App\Web\OrderController)', 'App'],
            ['App\{area}\*', 'App\**'],
        ] as $patterns) {
            $only = LayerCriteriaMatcher::evaluate($context, $patterns, [], [], [], [], []);
            // A miss is neutral for Any; a hit is neutral for All.
            $miss = LayerCriteriaMatcher::evaluate($context, $patterns, ['Service'], [], [], [], []);
            $hit = LayerCriteriaMatcher::evaluate($context, $patterns, ['Controller'], [], [], [], []);

            self::assertEquals($miss->matched, $only->matched);
            self::assertSame([], $only->undecidable);
            self::assertSame($miss->outcome(MatchMode::Any), $only->outcome(MatchMode::Any));
            self::assertSame($hit->outcome(MatchMode::All), $only->outcome(MatchMode::All));
        }
    }

    #[Test]
    public function itOnlyReportsAPatternErrorWhenTheWalkReachesIt(): void
    {
        $context = new ClassContext(self::CHILD, 'OrderController', graphBacked: false);
        $hit = LayerCriteriaMatcher::evaluate($context, ['App', '{'], [], [], [], [], []);
        self::assertSame('App', $hit->matched[0]->value);

        $this->expectException(InvalidArgumentException::class);
        LayerCriteriaMatcher::evaluate($context, ['Other', '{'], [], [], [], [], []);
    }

    #[Test]
    public function itRefusesUnbackedCriteriaBeforeTryingAnInvalidPattern(): void
    {
        $context = new ClassContext(self::CHILD, 'OrderController', graphBacked: false);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('without a dependency graph');
        LayerCriteriaMatcher::evaluate($context, ['{'], [], [], ['Marker'], [], []);
    }

    #[Test]
    public function itCountsEveryNonemptyKindIncludingDefiniteMisses(): void
    {
        $known = new ClassContext('App\Example', 'Example', ['Marker'], ['Port'], ['Base'], memberAttributeFqns: ['Member']);
        $unknown = new ClassContext(
            'App\Example',
            'Example',
            ancestryCuts: ['parentChain' => ['Missing'], 'interfaces' => ['Missing']],
            declarationAnalysed: false,
        );
        $hit = CriterionOutcome::Matches;
        $miss = CriterionOutcome::DoesNotMatch;
        $doubt = CriterionOutcome::Undecidable;
        for ($mask = 0; $mask < 64; ++$mask) {
            $hits = $misses = [];
            foreach (['App', 'Example', 'Marker', 'Member', 'Port', 'Base'] as $bit => $value) {
                $enabled = ($mask & (1 << $bit)) !== 0;
                $hits[] = $enabled ? [$value, $value] : [];
                $misses[] = $enabled ? ['Absent'] : [];
            }
            $positive = LayerCriteriaMatcher::evaluate($known, ...$hits);
            self::assertSame($hit, $positive->outcome(MatchMode::All));
            self::assertSame($mask === 0 ? $miss : $hit, $positive->outcome(MatchMode::Any));
            $negative = LayerCriteriaMatcher::evaluate($known, ...$misses);
            self::assertSame($mask === 0 ? $hit : $miss, $negative->outcome(MatchMode::All));
            self::assertSame($miss, $negative->outcome(MatchMode::Any));
            $partial = LayerCriteriaMatcher::evaluate($unknown, ...$hits);
            self::assertSame(($mask & 60) === 0 ? $hit : $doubt, $partial->outcome(MatchMode::All));
            self::assertSame(($mask & 3) !== 0 ? $hit : ($mask === 0 ? $miss : $doubt), $partial->outcome(MatchMode::Any));
            $mixed = LayerCriteriaMatcher::evaluate($unknown, ...$misses);
            self::assertSame(($mask & 3) !== 0 ? $miss : ($mask === 0 ? $hit : $doubt), $mixed->outcome(MatchMode::All));
            self::assertSame(($mask & 60) === 0 ? $miss : $doubt, $mixed->outcome(MatchMode::Any));
        }
    }

    #[Test]
    public function itRejectsAnImpossibleNumberOfDeclaredKinds(): void
    {
        foreach ([0, 7] as $count) {
            try {
                new CriteriaEvaluation([], [MatchedCriterionKind::Attribute], $count);
                self::fail('Inconsistent criterion count accepted.');
            } catch (LogicException $error) {
                self::assertSame('Invalid number of declared criterion kinds.', $error->getMessage());
            }
        }
    }

    #[Test]
    public function itRejectsLostPatternsInAnExclusion(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Exclusion substitution must preserve every pattern.');
        LayerCriteriaMatcher::excludeOutcome(new ClassContext('App\Example', 'Example'), new ExcludeSpec(['App']), []);
    }

    #[Test]
    public function itCombinesOutcomesTheSameWayForBothModes(): void
    {
        // The combinator directly, so a future caller that reimplements it can
        // be checked against one table rather than against a walk.
        $hit = [new MatchedCriterion(MatchedCriterionKind::Pattern, 'App\\**')];

        self::assertSame(
            CriterionOutcome::Matches,
            (new CriteriaEvaluation($hit, [MatchedCriterionKind::Extends], 2))->outcome(MatchMode::Any),
        );
        self::assertSame(
            CriterionOutcome::Undecidable,
            (new CriteriaEvaluation([], [MatchedCriterionKind::Extends], 2))->outcome(MatchMode::Any),
        );
        self::assertSame(
            CriterionOutcome::DoesNotMatch,
            (new CriteriaEvaluation([], [], 2))->outcome(MatchMode::Any),
        );
        self::assertSame(
            CriterionOutcome::Undecidable,
            (new CriteriaEvaluation($hit, [MatchedCriterionKind::Extends], 2))->outcome(MatchMode::All),
        );
        self::assertSame(
            CriterionOutcome::DoesNotMatch,
            (new CriteriaEvaluation([], [MatchedCriterionKind::Extends], 2))->outcome(MatchMode::All),
        );
        self::assertSame(
            CriterionOutcome::Matches,
            (new CriteriaEvaluation($hit, [], 1))->outcome(MatchMode::All),
        );
    }

    #[Test]
    public function itStillObservesATupleWhenTheTemplatesCriterionCannotBeDecided(): void
    {
        // Observation fails toward existence on purpose. Dropping the tuple
        // would delete the concrete layer, runtime would never evaluate the
        // class against it, and the doubt would come out as an ordinary
        // non-match with nothing left to report — the silence this package
        // exists to remove, reintroduced one step earlier.
        $factory = new ClassContextFactory();
        $factory->bindGraph(
            self::graphWith([['App\\Module\\Order\\Domain\\Order', self::MIDDLE, DependencyType::Extends]]),
            [SymbolPath::fromClassFqn('App\\Module\\Order\\Domain\\Order')],
        );

        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(
                patterns: ['App\\Module\\{module}\\Domain\\**'],
                extends: [self::BASE],
                mode: MatchMode::All,
            ),
        );

        $classes = new ClassSet([SymbolPath::fromClassFqn('App\\Module\\Order\\Domain\\Order')], $factory);
        $extractor = new TupleExtractor();

        $result = $extractor->collect($template, $classes);
        self::assertSame([['module' => 'Order']], $result['tuples']);
        self::assertTrue($result['hasProvisionalTuples']);
    }

    #[Test]
    public function itStillObservesATupleWhenTheTemplatesExcludeCannotBeDecided(): void
    {
        // Same rule on the other side of the clause: an `exclude:` the run
        // cannot evaluate must not remove the tuple, or the layer disappears
        // and the doubt about its membership has nowhere left to surface.
        $order = SymbolPath::fromClassFqn('App\\Module\\Order\\Domain\\Order');

        $factory = new ClassContextFactory();
        $factory->bindGraph(
            self::graphWith([['App\\Module\\Order\\Domain\\Order', self::MIDDLE, DependencyType::Extends]]),
            [$order],
        );

        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(
                patterns: ['App\\Module\\{module}\\Domain\\**'],
                exclude: new ExcludeSpec(extends: [self::BASE]),
            ),
        );

        $classes = new ClassSet([$order], $factory);
        $extractor = new TupleExtractor();
        $result = $extractor->collect($template, $classes);
        self::assertSame([['module' => 'Order']], $result['tuples']);
        self::assertTrue($result['hasProvisionalTuples']);
    }

    #[Test]
    public function itAcceptsEitherWitnessOrderButRequiresCertaintyPerTupleAndTemplate(): void
    {
        $unknown = SymbolPath::fromClassFqn(self::CHILD);
        $known = SymbolPath::fromClassFqn('App\Web\Known');
        $other = SymbolPath::fromClassFqn('App\Api\Other');
        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([
            [self::CHILD, self::MIDDLE, DependencyType::Extends],
            ['App\Web\Known', self::BASE, DependencyType::Extends],
            ['App\Api\Other', self::MIDDLE, DependencyType::Extends],
        ]), [$unknown, $known, $other]);
        $template = new TemplateLayerDefinition('base-{module}', new MembershipSpec(
            patterns: ['App\{module}\**'],
            extends: [self::BASE],
            mode: MatchMode::All,
        ));
        $extractor = new TupleExtractor();
        foreach ([[$known, $unknown], [$unknown, $known]] as $order) {
            $classes = new ClassSet($order, $factory);
            $result = $extractor->collect($template, $classes);
            self::assertFalse($result['hasProvisionalTuples']);
            self::assertSame([['module' => 'Web']], $result['tuples']);
            $views = (new LayerExpansionStage())->expand([
                'default' => ['entries' => [$template], 'path' => 'architecture.layers'],
            ], $classes, 1);
            self::assertFalse($views['default']->hasProvisionalTuples);
            self::assertCount(1, $views['default']->expandedLayers);
        }

        $all = new ClassSet([$known, $unknown, $other], $factory);
        $plain = new TemplateLayerDefinition('all-{module}', new MembershipSpec(['App\{module}\**']));
        $static = new LayerDefinition('shared', new MembershipSpec(['Shared']));
        $result = $extractor->collect($template, $all);
        self::assertTrue($result['hasProvisionalTuples']);
        self::assertSame([['module' => 'Api'], ['module' => 'Web']], $result['tuples']);

        $views = (new LayerExpansionStage())->expand([
            'first' => ['entries' => [$template, $plain], 'path' => 'architecture.views.first.layers'],
            'plain' => ['entries' => [$static, $plain], 'path' => 'architecture.views.plain.layers'],
            'last' => ['entries' => [$plain, $template], 'path' => 'architecture.views.last.layers'],
        ], $all, 10);
        self::assertTrue($views['first']->hasProvisionalTuples);
        self::assertSame(['base-Api' => true], $views['first']->provisionalLayers);
        self::assertCount(4, $views['first']->expandedLayers);
        self::assertFalse($views['plain']->hasProvisionalTuples);
        // The certain template in front owns every witness of the uncertain one.
        self::assertFalse($views['last']->hasProvisionalTuples);
        self::assertSame(['base-{module}'], $views['last']->emptyTemplateNames());
    }

    #[Test]
    public function itKeepsOptionalOwnersOnlyThroughTheFirstCertainNonProvisionalMatch(): void
    {
        $known = SymbolPath::fromClassFqn('App\Api\Known');
        $graph = self::graphWith([
            [self::CHILD, self::MIDDLE, DependencyType::Extends],
            ['App\Api\Known', self::BASE, DependencyType::Extends],
        ]);
        // Only Web binds the capture. Api still matches the expanded layer's second pattern.
        $template = [
            'name' => 'base-{module}',
            'patterns' => ['App\{module}\OrderController', 'App\**'],
            'extends' => self::BASE,
            'match' => 'all',
        ];
        $certain = ['name' => 'certain', 'suffix' => 'Known'];
        $excluded = ['name' => 'excluded', 'suffix' => 'Known', 'exclude' => ['suffix' => 'Known']];
        $views = (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'views' => [
                'early' => ['layers' => [$template, $excluded, $certain]],
                'late' => ['layers' => [$certain, $template]],
                'only' => ['layers' => [$template]],
            ],
        ]))->views;
        [, $bound, $provisional] = (new ViewBinding($views))->bind($graph, [$known, $this->child()], null);
        self::assertSame(['early' => true, 'late' => true, 'only' => true], $provisional);
        $early = $bound->get('early')->registry();
        self::assertSame(['base-Web' => true], $early->provisionalLayers);
        self::assertSame(['base-Web', 'certain'], $early->possibleOwners($known));
        self::assertSame('base-Web', $early->resolveLayer($known));
        self::assertSame([], $early->contenders($known));
        self::assertSame(['certain'], $bound->get('late')->registry()->possibleOwners($known));
        self::assertSame(['base-Web', null], $bound->get('only')->registry()->possibleOwners($known));
        self::assertSame(['base-Web', null], $early->possibleOwners($this->child()));
        self::assertSame([null], $early->possibleOwners(SymbolPath::fromClassFqn('Other\Outside')));
    }

    #[Test]
    public function itDiscardsAnUndecidablePositiveWhenTheBoundExcludeMatches(): void
    {
        $child = SymbolPath::fromClassFqn(self::CHILD);
        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([[self::CHILD, self::MIDDLE, DependencyType::Extends]]), [$child]);
        $classes = new ClassSet([$child], $factory);
        $template = new TemplateLayerDefinition('base-{module}', new MembershipSpec(
            patterns: ['App\{module}\**'],
            extends: [self::BASE],
            mode: MatchMode::All,
            exclude: new ExcludeSpec(patterns: ['App\{module}\OrderController']),
        ));

        $extractor = new TupleExtractor();
        self::assertSame(['tuples' => [], 'hasProvisionalTuples' => false, 'provisional' => [], 'exclude' => CriterionOutcome::Matches, 'excluded' => [['module' => 'Web']], 'absorbed' => []], $extractor->collect($template, $classes));
    }

    /** An earlier layer takes a class only by an established match. */
    #[Test]
    public function itLetsOnlyAnEstablishedEarlierMatchTakeAWitness(): void
    {
        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([[self::CHILD, self::MIDDLE, DependencyType::Extends]]), [$this->child()]);
        $classes = new ClassSet([$this->child()], $factory);
        $template = new TemplateLayerDefinition('module-{module}', new MembershipSpec(['App\{module}\**']));
        $unanswered = new LayerDefinition('unanswered', new MembershipSpec(extends: [self::BASE]));
        $doubtedMatch = new LayerDefinition('doubted', new MembershipSpec(['App'], exclude: new ExcludeSpec(extends: [self::BASE])));
        $excluded = new LayerDefinition('excluded', new MembershipSpec(['App'], exclude: new ExcludeSpec(['App'])));
        $established = new LayerDefinition('established', new MembershipSpec(suffix: ['Controller']));
        $extractor = new TupleExtractor();

        foreach ([[$unanswered], [$doubtedMatch], [$excluded], [$unanswered, $doubtedMatch, $excluded]] as $earlier) {
            $result = $extractor->collect($template, $classes, null, $earlier);
            self::assertSame([['module' => 'Web']], $result['tuples']);
            self::assertFalse($result['hasProvisionalTuples'], 'The doubt is about the class, not about the instance.');
            self::assertSame([], $result['absorbed']);
        }
        $result = $extractor->collect($template, $classes, null, [$unanswered, $established]);
        self::assertSame([], $result['tuples']);
        self::assertSame([['bindings' => ['module' => 'Web'], 'takenBy' => ['established' => [self::CHILD]]]], $result['absorbed']);

        $unsettled = new TemplateLayerDefinition('module-{module}', new MembershipSpec(['App\{module}\**'], exclude: new ExcludeSpec(extends: [self::BASE])));
        $result = $extractor->collect($unsettled, $classes, null, [$established]);
        self::assertSame([], $result['tuples']);
        self::assertSame(CriterionOutcome::Undecidable, $result['exclude']);
    }

    #[Test]
    public function itObservesNoTupleWhenTheTemplatesExcludeIsDecidedToFire(): void
    {
        // The control: an exclude the run CAN answer, and answers yes to, still
        // removes the class from observation.
        $order = SymbolPath::fromClassFqn('App\\Module\\Order\\Domain\\Order');

        $factory = new ClassContextFactory();
        $factory->bindGraph(
            self::graphWith([['App\\Module\\Order\\Domain\\Order', self::MIDDLE, DependencyType::Extends]]),
            [$order],
        );

        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(
                patterns: ['App\\Module\\{module}\\Domain\\**'],
                exclude: new ExcludeSpec(extends: [self::MIDDLE]),
            ),
        );

        self::assertSame([], (new TupleExtractor())->collect($template, new ClassSet([$order], $factory))['tuples']);
    }

    #[Test]
    public function itObservesNoTupleWhenTheTemplatesCriterionIsDecidedAgainst(): void
    {
        // The control that keeps the rule above from meaning "never filter":
        // a criterion the run CAN answer, and answers no to, still removes the
        // class from observation.
        $order = SymbolPath::fromClassFqn('App\\Module\\Order\\Domain\\Order');

        $factory = new ClassContextFactory();
        $factory->bindGraph(self::graphWith([]), [$order]);

        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(
                patterns: ['App\\Module\\{module}\\Domain\\**'],
                suffix: ['Repository'],
                mode: MatchMode::All,
            ),
        );

        self::assertSame([], (new TupleExtractor())->collect($template, new ClassSet([$order], $factory))['tuples']);
    }

    /**
     * Three shapes of a class whose parent chain is fully known although part
     * of its ancestry was never analysed, each asked through an `extends`
     * criterion in the three roles it can play.
     *
     * A PHP class ends its chain on ground whose hierarchy is known without
     * reading a file. An interface — PHP's or a vendor's — cannot hide a parent
     * class, so an unanalysed one says nothing about `extends`.
     *
     * @return iterable<string, array{0: array{0: string, 1: string, 2: DependencyType}, 1: MembershipSpec, 2: ?string}>
     */
    public static function provideKnownParentChainInEveryRole(): iterable
    {
        $shapes = [
            'PHP parent' => [self::CHILD, 'RuntimeException', DependencyType::Extends],
            'PHP interface' => [self::CHILD, 'JsonSerializable', DependencyType::Implements],
            'vendor interface' => [self::CHILD, 'Vendor\\Contract\\Thing', DependencyType::Implements],
        ];

        foreach ($shapes as $shape => $edge) {
            yield $shape . ', positive criterion' => [
                $edge,
                new MembershipSpec(extends: [self::UNRELATED_BASE]),
                null,
            ];
            yield $shape . ', exclude clause' => [
                $edge,
                new MembershipSpec(
                    patterns: [self::CHILD_NS . '\\**'],
                    exclude: new ExcludeSpec(extends: [self::UNRELATED_BASE]),
                ),
                'web',
            ];
            yield $shape . ', match all' => [
                $edge,
                new MembershipSpec(
                    patterns: [self::CHILD_NS . '\\**'],
                    extends: [self::UNRELATED_BASE],
                    mode: MatchMode::All,
                ),
                null,
            ];
        }
    }

    /**
     * @param array{0: string, 1: string, 2: DependencyType} $edge
     */
    #[Test]
    #[DataProvider('provideKnownParentChainInEveryRole')]
    public function itDecidesExtendsWhenTheParentChainIsKnown(
        array $edge,
        MembershipSpec $membership,
        ?string $expectedLayer,
    ): void {
        $registry = $this->registryFor($membership, [$edge]);

        self::assertSame($expectedLayer, $registry->resolveLayer($this->child()));
        self::assertSame(
            [],
            $registry->undecidedLayers($this->child()),
            'Nothing that could hide a parent class was left unread.',
        );
    }

    /**
     * @return iterable<string, array{0: MembershipSpec}>
     */
    public static function provideCriteriaNamingAPhpAncestor(): iterable
    {
        yield 'direct PHP parent' => [new MembershipSpec(extends: ['RuntimeException'])];
        yield 'PHP grandparent' => [new MembershipSpec(extends: ['Exception'])];
        yield 'interface of a PHP parent' => [new MembershipSpec(implements: ['Throwable'])];
    }

    #[Test]
    #[DataProvider('provideCriteriaNamingAPhpAncestor')]
    public function itMatchesACriterionNamingAPhpAncestor(MembershipSpec $membership): void
    {
        $registry = $this->registryFor($membership, [[self::CHILD, 'RuntimeException', DependencyType::Extends]]);

        self::assertSame('web', $registry->resolveLayer($this->child()));
    }

    #[Test]
    public function itDecidesAgainstAPhpClassThatIsNotInTheChain(): void
    {
        // The chain above `RuntimeException` is known to its root, so a PHP
        // class outside it is a decided "no", not a doubt.
        $registry = $this->registryFor(
            new MembershipSpec(extends: ['LogicException']),
            [[self::CHILD, 'RuntimeException', DependencyType::Extends]],
        );

        self::assertNull($registry->resolveLayer($this->child()));
        self::assertSame([], $registry->undecidedLayers($this->child()));
    }

    #[Test]
    public function itReachesAPhpInterfaceThroughAnAnalysedInterfaceExtendingOne(): void
    {
        $contract = 'App\\Web\\Listing';
        $registry = $this->registryFor(
            new MembershipSpec(implements: ['Traversable']),
            [
                [self::CHILD, $contract, DependencyType::Implements],
                [$contract, 'IteratorAggregate', DependencyType::Extends],
            ],
            analysed: [self::CHILD, $contract],
        );

        self::assertSame('web', $registry->resolveLayer($this->child()));
    }

    #[Test]
    public function itStillDoubtsImplementsWhenAnInterfaceLeavesTheAnalysedSet(): void
    {
        // The other half of the split: an unread vendor interface may extend
        // the named one, so `implements` stays unanswered while `extends`
        // beside it is decided.
        $registry = $this->registryFor(
            new MembershipSpec(implements: ['Vendor\\Contract\\Other']),
            [[self::CHILD, 'Vendor\\Contract\\Thing', DependencyType::Implements]],
        );

        self::assertNull($registry->resolveLayer($this->child()));
        self::assertSame(['web'], $registry->undecidedLayers($this->child()));
    }

    #[Test]
    public function itDoubtsBothKindsWhenTheParentChainLeavesTheAnalysedSet(): void
    {
        // An unread parent may extend the named class and may implement the
        // named interface, so a cut in the parent chain reaches both kinds.
        foreach ([new MembershipSpec(extends: [self::BASE]), new MembershipSpec(implements: ['Vendor\\Lib\\Marker'])] as $membership) {
            $registry = $this->registryFor($membership, [[self::CHILD, self::MIDDLE, DependencyType::Extends]]);

            self::assertSame(['web'], $registry->undecidedLayers($this->child()));
        }
    }

    #[Test]
    public function itNamesWhereTheChainStopsOnlyBesideAnUnansweredLayer(): void
    {
        // An unread vendor interface is a cut, but not one `extends` reads:
        // with every layer answered there is no boundary to report.
        $answered = $this->registryFor(
            new MembershipSpec(extends: [self::UNRELATED_BASE]),
            [[self::CHILD, 'Vendor\\Contract\\Thing', DependencyType::Implements]],
        );
        self::assertSame([], $answered->chainStopsAt($this->child()));

        $unanswered = $this->registryFor(
            new MembershipSpec(extends: [self::BASE]),
            [[self::CHILD, self::MIDDLE, DependencyType::Extends]],
        );
        self::assertSame([self::MIDDLE], $unanswered->chainStopsAt($this->child()));
    }

    /**
     * @return iterable<string, array{0: MembershipSpec, 1: ?string}>
     */
    public static function provideCriteriaAboutAPhpClassAsAnEdgeEnd(): iterable
    {
        yield 'extends, miss' => [new MembershipSpec(extends: [self::UNRELATED_BASE]), null];
        yield 'extends, hit' => [new MembershipSpec(extends: ['Exception']), 'web'];
        yield 'implements, hit' => [new MembershipSpec(implements: ['Throwable']), 'web'];
        yield 'attributes, miss' => [new MembershipSpec(attributes: ['Vendor\\Lib\\AsEntity']), null];
    }

    #[Test]
    public function itReadsTheAttributesOfAPhpClassSeenOnlyAsAnEdgeEnd(): void
    {
        // `stdClass` carries `#[\AllowDynamicProperties]` in PHP's own
        // declaration; an empty list would answer "no" about it.
        $registry = $this->registryFor(
            new MembershipSpec(attributes: ['AllowDynamicProperties']),
            [[self::CHILD, 'stdClass', DependencyType::Extends]],
        );

        self::assertSame('web', $registry->resolveLayer(SymbolPath::fromClassFqn('stdClass')));
    }

    #[Test]
    public function itReadsTheOwnInterfacesOfAPhpClassSeenOnlyAsAnEdgeEnd(): void
    {
        // `Exception` has no parent to inherit `Throwable` from: the interface
        // is its own.
        $registry = $this->registryFor(
            new MembershipSpec(implements: ['Throwable']),
            [[self::CHILD, 'Exception', DependencyType::Extends]],
        );

        self::assertSame('web', $registry->resolveLayer(SymbolPath::fromClassFqn('Exception')));
    }

    #[Test]
    #[DataProvider('provideCriteriaAboutAPhpClassAsAnEdgeEnd')]
    public function itDecidesACriterionAboutAPhpClassSeenOnlyAsAnEdgeEnd(MembershipSpec $membership, ?string $expected): void
    {
        // `RuntimeException` is never analysed — it is the far end of the
        // child's `extends` edge — but PHP declares it, so its own supertypes
        // and attributes are known rather than missing.
        $registry = $this->registryFor($membership, [[self::CHILD, 'RuntimeException', DependencyType::Extends]]);
        $subject = SymbolPath::fromClassFqn('RuntimeException');

        self::assertSame($expected, $registry->resolveLayer($subject));
        self::assertSame([], $registry->undecidedLayers($subject));
    }

    /**
     * @return iterable<string, array{0: MembershipSpec, 1: ?string}>
     */
    public static function provideCriteriaAboutAPhpClassNoLocalRuntimeLoads(): iterable
    {
        yield 'named PHP ancestor' => [new MembershipSpec(extends: ['PDO']), 'web'];
        yield 'unrelated base' => [new MembershipSpec(extends: [self::UNRELATED_BASE]), null];
    }

    #[Test]
    #[DataProvider('provideCriteriaAboutAPhpClassNoLocalRuntimeLoads')]
    public function itDecidesAboutAPhpClassWhetherOrNotThisRuntimeLoadsIt(MembershipSpec $membership, ?string $expected): void
    {
        // `Pdo\Firebird` needs pdo_firebird, which few runtimes load. Its
        // hierarchy is a fact about PHP, not about the analysing machine, so
        // the answer is the same on every one of them.
        $registry = $this->registryFor($membership, [[self::CHILD, 'Pdo\\Firebird', DependencyType::Extends]]);

        self::assertSame($expected, $registry->resolveLayer($this->child()));
        self::assertSame([], $registry->undecidedLayers($this->child()));
    }

    #[Test]
    public function itExcludesImpossibleReachOwnersDespiteAnUnknownAncestor(): void
    {
        $excluded = new LayerDefinition('vendor', new MembershipSpec(
            extends: [self::BASE],
            exclude: new ExcludeSpec(suffix: ['Controller']),
        ));
        $fallback = new LayerDefinition('web', new MembershipSpec(patterns: ['**']));
        foreach ([[$excluded], [$excluded, $fallback]] as $layers) {
            $registry = new LayerRegistry($layers);
            $registry->bindGraph(self::graphWith([[self::CHILD, self::MIDDLE, DependencyType::Extends]]), [$this->child()]);
            self::assertSame(['vendor'], $registry->undecidedLayers($this->child()));
            self::assertSame([\count($layers) === 1 ? null : 'web'], $registry->possibleOwners($this->child()));
        }
    }

    private function child(): SymbolPath
    {
        return SymbolPath::forClass(self::CHILD_NS, 'OrderController');
    }

    /**
     * @param list<array{0: string, 1: string, 2: DependencyType}> $edges
     * @param list<string>|null $analysed FQNs the run analysed; defaults to the
     *                                    child alone, which is the shape the
     *                                    defect needs.
     */
    private function registryFor(MembershipSpec $membership, array $edges, ?array $analysed = null): LayerRegistry
    {
        $registry = new LayerRegistry(
            [new LayerDefinition('web', $membership)],
            new ClassContextFactory(),
        );

        $registry->bindGraph(
            self::graphWith($edges),
            array_map(
                static fn(string $fqn): SymbolPath => SymbolPath::fromClassFqn($fqn),
                $analysed ?? [self::CHILD],
            ),
        );

        return $registry;
    }

    /**
     * @param list<array{0: string, 1: string, 2: DependencyType}> $edges
     */
    private static function graphWith(array $edges): DependencyGraphInterface
    {
        $deps = [];
        foreach ($edges as [$source, $target, $type]) {
            $deps[] = Dependency::ofKind(
                DeclarationPath::of(
                    SymbolPath::fromClassFqn($source),
                    RelativePath::fromString('test.php'),
                    DeclarationOrdinal::fromRank(0),
                ),
                new LogicalClassPath(SymbolPath::fromClassFqn($target)),
                $type,
                Location::none(),
            );
        }

        return new readonly class ($deps) implements DependencyGraphInterface {
            /**
             * @param list<Dependency> $deps
             */
            public function __construct(private array $deps) {}

            public function getOrdinaryClasses(): array
            {
                return $this->getAllClasses();
            }

            public function getOrdinaryNamespaces(): array
            {
                return $this->getAllNamespaces();
            }

            public function getCycleDependencies(SymbolPath $class): array
            {
                return $this->getClassDependencies($class);
            }

            public function getClassDependencies(SymbolPath $class): array
            {
                return [];
            }

            public function getClassDependents(SymbolPath $class): array
            {
                return [];
            }

            public function getClassCe(SymbolPath $class): int
            {
                return 0;
            }

            public function getClassCa(SymbolPath $class): int
            {
                return 0;
            }

            public function getNamespaceCe(SymbolPath $namespace): int
            {
                return 0;
            }

            public function getNamespaceCa(SymbolPath $namespace): int
            {
                return 0;
            }

            public function getNamespaceOwnCe(SymbolPath $namespace): int
            {
                return 0;
            }

            public function getNamespaceOwnCa(SymbolPath $namespace): int
            {
                return 0;
            }

            public function getAllClasses(): array
            {
                return [];
            }

            public function getAllNamespaces(): array
            {
                return [];
            }

            public function getAllDependencies(): array
            {
                return $this->deps;
            }

            public function getDeclarationDependencies(): array
            {
                return $this->deps;
            }

            public function getClassLikeDeclarations(): array
            {
                return [];
            }
        };
    }
}
