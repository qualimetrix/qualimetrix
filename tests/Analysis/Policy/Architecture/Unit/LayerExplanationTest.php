<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use LogicException;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterionKind;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\CriterionAlternatives;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\LayerExplanation;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;
use RuntimeException;

#[CoversClass(LayerExplanation::class)]
#[CoversClass(CriterionAlternatives::class)]
final class LayerExplanationTest extends TestCase
{
    private const string NAME = 'App\OrderService';

    #[Test]
    public function itPreservesEveryAlternativeEvenWhenExcluded(): void
    {
        $layer = new LayerDefinition('app', new MembershipSpec(
            patterns: ['App', 'Other', 'App'],
            suffix: ['Service', 'service', 'OrderService'],
            mode: MatchMode::All,
            exclude: new ExcludeSpec(patterns: ['Other', 'App', 'App']),
        ), exposedPatterns: ['App', 'Other', 'App']);
        $why = self::explain($layer);
        LayerExplanation::verify($layer, $why->context);
        self::assertTrue($why->membership->isExcluded());
        self::assertSame([], $why->membership->matchedCriteria);
        self::assertSame(['App', 'Service'], array_column($why->positiveCriteria->matched, 'value'));
        self::assertNotNull($why->exclusionCriteria);
        self::assertSame(['App'], array_column($why->exclusionCriteria->matched, 'value'));
        self::assertTrue($why->exclusionApplied);
        self::assertSame(CriterionOutcome::Matches, $why->positive);
        self::assertSame(CriterionOutcome::Matches, $why->exclusion);
        $rows = iterator_to_array($why->alternatives());
        self::assertSame(['App', 'Other', 'App', 'Service', 'service', 'OrderService', 'Other', 'App', 'App'], array_column($rows, 'value'));
        self::assertSame([0, 1, 2, 0, 1, 2, 0, 1, 2], array_column($rows, 'position'));
        self::assertSame([...array_fill(0, 6, 'positive'), ...array_fill(0, 3, 'exclude')], array_column($rows, 'side'));
        $hit = CriterionOutcome::Matches;
        $miss = CriterionOutcome::DoesNotMatch;
        self::assertSame([$hit, $miss, $hit, $hit, $miss, $hit, $miss, $hit, $hit], array_column($rows, 'outcome'));
        self::assertTrue($why->exposed);
        self::assertSame([true, false, true], array_column(iterator_to_array($why->exposures()), 'matches'));
    }

    #[Test]
    public function itChecksGraphDependentExclusionsEvenAfterAPositiveMiss(): void
    {
        $context = new ClassContext(self::NAME, 'OrderService', graphBacked: false);
        $layer = new LayerDefinition('app', new MembershipSpec(
            patterns: ['Other\**'],
            exclude: new ExcludeSpec(patterns: ['App'], memberAttributes: ['App\Marker']),
        ));
        self::assertFalse($layer->matches($context)->matched);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('member_attributes');
        LayerExplanation::verify($layer, $context);
    }

    #[Test]
    public function itDistinguishesHypotheticalExclusionFromRuntimeJudgement(): void
    {
        $exclude = new ExcludeSpec(patterns: ['App']);
        $unknown = self::explain(new LayerDefinition('app', new MembershipSpec(
            extends: ['Vendor\Base'],
            exclude: $exclude,
        )), false);
        self::assertSame(CriterionOutcome::Undecidable, $unknown->positive);
        self::assertSame([MatchedCriterionKind::Extends], $unknown->positiveCriteria->undecidable);
        self::assertTrue($unknown->membership->undecided);
        self::assertSame(CriterionOutcome::Matches, $unknown->exclusion);
        self::assertFalse($unknown->exclusionApplied);
        $miss = self::explain(new LayerDefinition('app', new MembershipSpec(['Other'], exclude: $exclude), exposedPatterns: []));
        self::assertSame(CriterionOutcome::DoesNotMatch, $miss->positive);
        self::assertFalse($miss->exclusionApplied);
        self::assertSame(CriterionOutcome::Matches, $miss->exclusion);
        self::assertFalse($miss->exposed);
        $doubt = self::explain(new LayerDefinition('app', new MembershipSpec(['App'], exclude: new ExcludeSpec(attributes: ['Marker']))), false);
        self::assertTrue($doubt->exclusionApplied);
        self::assertTrue($doubt->membership->matched);
        self::assertTrue($doubt->membership->undecided);
        self::assertSame(CriterionOutcome::Undecidable, $doubt->exclusion);
        self::assertSame([MatchedCriterionKind::Attribute], $doubt->exclusionCriteria?->undecidable);
        $allowed = self::explain(new LayerDefinition('app', new MembershipSpec(
            patterns: ['App'],
            suffix: ['Controller'],
            mode: MatchMode::Any,
            exclude: new ExcludeSpec(patterns: ['Other'], suffix: ['Service'], mode: MatchMode::All),
        )));
        self::assertSame(CriterionOutcome::Matches, $allowed->positive);
        self::assertSame(['App'], array_column($allowed->positiveCriteria->matched, 'value'));
        self::assertNotNull($allowed->exclusionCriteria);
        self::assertSame(['Service'], array_column($allowed->exclusionCriteria->matched, 'value'));
        self::assertTrue($allowed->membership->matched);
        self::assertTrue($allowed->exclusionApplied);
        self::assertSame(CriterionOutcome::DoesNotMatch, $allowed->exclusion);
    }

    #[Test]
    public function itFoldsTheAnswersForEachKindToTheFirstHitOrTheRemainingDoubt(): void
    {
        foreach ([true, false] as $complete) {
            $context = new ClassContext(
                self::NAME,
                'OrderService',
                ['Marker'],
                ['Port'],
                ['Base'],
                ancestryCuts: ['parentChain' => $complete ? [] : ['Missing'], 'interfaces' => []],
                memberAttributeFqns: ['Member'],
                implicitStringableKnown: false,
                declarationAnalysed: $complete,
            );
            foreach ([['App', 'Service', 'Marker', 'Member', 'Port', 'Base'], array_fill(0, 6, 'Absent')] as $hits) {
                foreach ([true, false] as $first) {
                    $lists = array_map(static fn(string $hit): array => $first ? [$hit, 'Missing', $hit] : ['Missing', $hit, $hit], $hits);
                    $lists[4][] = $lists[5][] = 'Stringable';
                    $aggregate = LayerCriteriaMatcher::evaluate($context, ...$lists);
                    foreach ([MembershipSpec::class, ExcludeSpec::class] as $type) {
                        $spec = new $type($lists[0], $lists[1], $lists[2], $lists[4], $lists[5], memberAttributes: $lists[3]);
                        $rows = iterator_to_array(CriterionAlternatives::evaluate($context, $spec));
                        foreach (MatchedCriterionKind::cases() as $index => $kind) {
                            $answers = array_values(array_filter($rows, static fn(array $row): bool => $row['kind'] === $kind));
                            self::assertSame($lists[$index], array_column($answers, 'value'));
                            $outcomes = array_column($answers, 'outcome');
                            if (\in_array($kind, [MatchedCriterionKind::MemberAttribute, MatchedCriterionKind::Implements, MatchedCriterionKind::Extends], true)) {
                                $miss = $complete ? CriterionOutcome::DoesNotMatch : CriterionOutcome::Undecidable;
                                $known = $hits[$index] === 'Absent' ? $miss : CriterionOutcome::Matches;
                                $expected = $first ? [$known, $miss, $known] : [$miss, $known, $known];
                                if ($kind !== MatchedCriterionKind::MemberAttribute) {
                                    $expected[] = CriterionOutcome::Undecidable;
                                }
                                self::assertSame($expected, $outcomes);
                            }
                            $hit = array_search(CriterionOutcome::Matches, $outcomes, true);
                            $match = array_find($aggregate->matched, static fn($match): bool => $match->kind === $kind);
                            self::assertSame($hit === false ? null : $answers[$hit]['value'], $match?->value);
                            self::assertSame($hit === false && \in_array(CriterionOutcome::Undecidable, $outcomes, true), \in_array($kind, $aggregate->undecidable, true));
                        }
                    }
                }
            }
        }
    }

    #[Test]
    public function itRefusesAColdContextWithoutConsultingTheInstall(): void
    {
        $registry = new LayerRegistry([new LayerDefinition('app', new MembershipSpec(['App']))]);
        $source = new class implements ExternalSupertypeSourceInterface {
            private int $calls = 0;

            public function isConfigured(): bool
            {
                ++$this->calls;

                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                ++$this->calls;

                return ExternalSupertypes::notPlaced();
            }

            public function calls(): int
            {
                return $this->calls;
            }
        };
        $registry->contextFactory->bindExternalSupertypeSource($source);
        $class = SymbolPath::fromClassFqn(self::NAME);
        $registry->bindGraph(AdjacencyGraphBuilder::empty(), [$class]);
        try {
            LayerExplanation::forLayer($registry, 0, self::NAME);
            self::fail('Cold context was accepted.');
        } catch (LogicException $error) {
            self::assertStringContainsString('already resolved', $error->getMessage());
        }
        $coldCalls = $source->calls();
        self::assertSame('app', $registry->resolveLayer($class));
        $calls = $source->calls();
        self::assertSame(0, $coldCalls);
        self::assertGreaterThan(0, $calls);
        $why = LayerExplanation::forLayer($registry, 0, self::NAME);
        self::assertSame($calls, $source->calls());
        self::assertNull($why->exclusion);
        self::assertNull($why->exclusionCriteria);
        self::assertFalse($why->exclusionApplied);
        self::assertTrue($why->exposed);
        $registry->bindGraph(AdjacencyGraphBuilder::empty(), [$class]);
        self::assertNull($registry->contextFactory->cachedObserved(self::NAME));
        $registry->resolveLayer($class);
        self::assertNotSame($why->context, LayerExplanation::forLayer($registry, 0, self::NAME)->context);
        self::assertTrue($why->membership->matched);
        $this->expectException(OutOfBoundsException::class);
        LayerExplanation::forLayer($registry, 1, self::NAME);
    }

    #[Test]
    public function itKeepsPriorAnswersWhenTheSameClassIsReboundWithDifferentFacts(): void
    {
        $layer = new LayerDefinition('app', new MembershipSpec(attributes: ['Marker', 'Other']));
        $class = SymbolPath::fromClassFqn(self::NAME);
        $graph = AdjacencyGraphBuilder::build([self::NAME => []]);
        $registry = new LayerRegistry([$layer]);
        $registry->bindGraph($graph, [$class]);
        $registry->resolveLayer($class);
        $old = LayerExplanation::forLayer($registry, 0, self::NAME);
        $prefix = $old->alternatives();
        self::assertSame(CriterionOutcome::DoesNotMatch, $prefix->current()['outcome']);
        unset($prefix);
        $registry->bindGraph($graph, []);
        $registry->resolveLayer($class);
        $new = LayerExplanation::forLayer($registry, 0, self::NAME);
        self::assertSame(CriterionOutcome::Undecidable, $new->positive);
        self::assertSame(CriterionOutcome::DoesNotMatch, $old->positive);
        self::assertSame([CriterionOutcome::DoesNotMatch, CriterionOutcome::DoesNotMatch], array_column(iterator_to_array($old->alternatives()), 'outcome'));
        self::assertSame([CriterionOutcome::Undecidable, CriterionOutcome::Undecidable], array_column(iterator_to_array($new->alternatives()), 'outcome'));
    }

    #[Test]
    public function itExplainsLaterExpandedLayersWithoutChangingTheWinner(): void
    {
        $document = ArchitectureDocument::file(['views' => [
            'modules' => ['layers' => [
                ['name' => 'winner', 'suffix' => ['Service']],
                ['name' => 'module-{module}', 'patterns' => ['App\{module}\**', 'Legacy\{module}\**'], 'exposes' => ['App\{module}\Api\**']],
            ]],
            'roles' => ['layers' => [['name' => 'other', 'suffix' => ['Controller']]]],
        ]]);
        $configured = (new ArchitectureConfigurationFactory())->fromResolved($document)->views;
        $name = 'App\Order\OrderService';
        $class = SymbolPath::fromClassFqn($name);
        // The instance exists for its other class.
        [, $views] = (new ViewBinding($configured))->bind(AdjacencyGraphBuilder::empty(), [$class, SymbolPath::fromClassFqn('App\Order\Item')], null);
        $registry = $views->get('modules')->registry();
        self::assertSame('winner', $registry->resolveLayer($class));
        $later = LayerExplanation::forLayer($registry, 1, $name);
        self::assertSame('module-Order', $later->layer->name);
        self::assertTrue($later->membership->matched);
        self::assertFalse($later->exposed);
        self::assertSame(['App\Order\**', 'Legacy\Order\**'], array_column(iterator_to_array($later->alternatives()), 'value'));
        self::assertSame('App\Order\Api\**', $later->exposures()->current()['pattern']);
        self::assertFalse(LayerExplanation::forLayer($views->get('roles')->registry(), 0, $name)->membership->matched);
        self::assertSame('winner', $registry->resolveLayer($class));
    }

    #[Test]
    public function itPropagatesAnEvaluationFailureAfterTheFirstHit(): void
    {
        $late = str_repeat('A', 100000) . '?';
        $exposure = str_repeat('B', 100000);
        foreach ([$late, $exposure] as $pattern) {
            if (@preg_match(CapturePattern::compile($pattern)->regex, self::NAME) !== false) {
                self::markTestSkipped('This PCRE build accepts an oversized pattern used to force a late compilation failure.');
            }
        }
        $why = self::explain(new LayerDefinition('app', new MembershipSpec(['App', $late])));
        $stream = $why->alternatives();
        self::assertSame(CriterionOutcome::Matches, $stream->current()['outcome']);
        set_error_handler(static fn(int $level, string $message): bool => str_contains($message, 'preg_match()'), \E_WARNING);
        try {
            $stream->next();
            self::fail('A failed PCRE evaluation must invalidate the explanation.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('PCRE compile/match failure', $error->getMessage());
        } finally {
            restore_error_handler();
        }
        $exposures = self::explain(new LayerDefinition('app', new MembershipSpec(['App']), exposedPatterns: ['App', $exposure]))->exposures();
        self::assertTrue($exposures->current()['matches']);
        set_error_handler(static fn(int $level, string $message): bool => str_contains($message, 'preg_match()'), \E_WARNING);
        try {
            $exposures->next();
            self::fail('A failed exposure must invalidate the explanation.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('PCRE compile/match failure', $error->getMessage());
        } finally {
            restore_error_handler();
        }
        self::assertTrue(self::explain(new LayerDefinition('next', new MembershipSpec(['App'])))->membership->matched);
    }

    private static function explain(LayerDefinition $layer, bool $analysed = true): LayerExplanation
    {
        $class = SymbolPath::fromClassFqn(self::NAME);
        $registry = new LayerRegistry([$layer]);
        $registry->bindGraph(AdjacencyGraphBuilder::build([self::NAME => []]), $analysed ? [$class] : []);
        $registry->resolveLayer($class);

        return LayerExplanation::forLayer($registry, 0, self::NAME);
    }
}
