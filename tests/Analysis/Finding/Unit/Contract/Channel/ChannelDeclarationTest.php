<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Finding\Unit\Contract\Channel;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Channel\JudgedMetrics;
use Qualimetrix\Analysis\Finding\Contract\Population\KeyPresent;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationGate;
use Qualimetrix\Core\Observation\WorseDirection;
use Qualimetrix\Core\Symbol\SymbolLevel;
use ReflectionClass;
use ReflectionParameter;

#[CoversClass(ChannelDeclaration::class)]
final class ChannelDeclarationTest extends TestCase
{
    #[Test]
    public function itClearsGatesWithoutLosingCombinedChangesOrMutatingEarlierCopies(): void
    {
        $channel = new FindingChannel('complexity.ccn');
        $judges = JudgedMetrics::of(MetricName::COMPLEXITY_CCN);
        $gate = new PopulationGate(
            'value',
            $channel,
            SymbolLevel::Callable,
            'declaration',
            new KeyPresent('value', $judges->keys),
            'Complexity missing.',
        );
        $original = ChannelDeclaration::judging(WorseDirection::Higher, $judges, SymbolLevel::Callable);
        $configured = $original->withGates($gate)
            ->withoutConfiguredWarningBoundary()
            ->selectedAs(ChannelSelectionRole::FilterExempt)
            ->readingRunEvidence()
            ->describedAs('Reports complexity.')
            ->asConfigurationError();
        $cleared = $configured->withGates();

        self::assertTrue($original->usesProducerWarningBoundary);
        self::assertTrue($original->reachedByRuleSuppression);
        self::assertSame([], $original->populationGates);
        self::assertSame([$gate], $configured->populationGates);
        self::assertSame([$gate], $configured->gatesFor($channel, SymbolLevel::Callable));
        self::assertSame([], $cleared->populationGates);
        self::assertSame([], $cleared->gatesFor($channel, SymbolLevel::Callable));
        self::assertFalse($cleared->usesProducerWarningBoundary);
        self::assertSame(ChannelSelectionRole::FilterExempt, $cleared->selectionRole);
        self::assertTrue($cleared->readsRunEvidence);
        self::assertSame('Reports complexity.', $cleared->description);
        self::assertTrue($cleared->isConfigurationError());
        self::assertFalse($cleared->reachedByRuleSuppression);
        self::assertSame($judges, $cleared->judges);
        self::assertSame(WorseDirection::Higher, $cleared->direction);
    }

    #[Test]
    public function itPreservesBoundaryEligibilityWhenSelectingAChannelRole(): void
    {
        $original = ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::Project)
            ->withoutConfiguredWarningBoundary();
        $selected = $original->selectedAs(ChannelSelectionRole::FollowsAddressedRule);

        self::assertSame(ChannelSelectionRole::Selectable, $original->selectionRole);
        self::assertSame(ChannelSelectionRole::FollowsAddressedRule, $selected->selectionRole);
        self::assertFalse($selected->usesProducerWarningBoundary);
        self::assertSame($original->direction, $selected->direction);
        self::assertSame($original->levels, $selected->levels);
        self::assertFalse($selected->isConfigurationError());
        self::assertSame(ChannelSelectionRole::FollowsAddressedRule, $selected->describedAs('A diagnostic')->selectionRole);
        self::assertSame(ChannelSelectionRole::FollowsAddressedRule, $selected->asConfigurationError()->selectionRole);
    }

    /**
     * {@see \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape} belongs to the producer, not to this class, so
     * a magnitude-without-direction / occurrence-with-a-direction pairing is
     * no longer a runtime refusal here at all — there is no `$shape` field
     * left to disagree with `$direction`. What remains representable-or-not
     * is `$direction` itself, and the constructor being private plus neither
     * factory taking the other shape's parameters is the whole reason it
     * cannot be built any way but the two below.
     */
    #[Test]
    public function itKeepsItsConstructorPrivateSoOnlyTheFactoriesCanShapeADeclaration(): void
    {
        $constructor = (new ReflectionClass(ChannelDeclaration::class))->getConstructor();

        self::assertNotNull($constructor);
        self::assertTrue($constructor->isPrivate());
    }

    /**
     * The one refusal left inside the constructor — an empty level list — is
     * unreachable through any factory, because all three take a mandatory
     * first level. Widening any signature to a variadic-only list puts it back
     * in reach, and this test is what says so out loud instead of leaving a
     * branch that looks live and is not.
     */
    #[Test]
    public function itLeavesTheEmptyLevelListRefusalUnstatableThroughTheFactorySignatures(): void
    {
        $reflection = new ReflectionClass(ChannelDeclaration::class);

        foreach (['magnitude', 'occurrence', 'judging'] as $name) {
            $factory = $reflection->getMethod($name);
            $levels = array_values(array_filter(
                $factory->getParameters(),
                static fn(ReflectionParameter $parameter): bool => $parameter->getName() === 'level',
            ));

            self::assertCount(1, $levels, $factory->getName() . '() must take a mandatory first level.');
            self::assertFalse($levels[0]->isVariadic());
            self::assertFalse($levels[0]->isOptional());
        }
    }

    /**
     * Neither factory can express the other shape's direction state:
     * `magnitude()`'s direction parameter is non-nullable, and `occurrence()`
     * has no direction parameter at all. Nothing in {@see ChannelDeclaration}
     * checks this at run time any more — {@see \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape} is a producer
     * property now, and registry assembly is what checks a producer's
     * declared shape against this nullability (see
     * {@see \Qualimetrix\Tests\Infrastructure\DependencyInjection\Unit\ChannelCatalog\ChannelDeclarationCompilerPassTest}).
     * This pins that the two signatures still make the mismatch
     * unrepresentable in the first place.
     */
    #[Test]
    public function itLeavesTheDirectionPairingUnrepresentableThroughTheFactorySignatures(): void
    {
        $magnitude = (new ReflectionClass(ChannelDeclaration::class))->getMethod('magnitude');
        $occurrence = (new ReflectionClass(ChannelDeclaration::class))->getMethod('occurrence');

        $direction = $magnitude->getParameters()[0];
        self::assertSame('direction', $direction->getName());
        self::assertFalse($direction->allowsNull(), 'A nullable direction would make a shapeless magnitude representable.');

        self::assertSame(
            ['level', 'moreLevels'],
            array_map(
                static fn(ReflectionParameter $parameter): string => $parameter->getName(),
                $occurrence->getParameters(),
            ),
            'An occurrence factory that accepted a direction would make a directed occurrence representable.',
        );
    }

    #[Test]
    public function itBuildsAMagnitudeDeclarationViaTheFactory(): void
    {
        $declaration = ChannelDeclaration::magnitude(WorseDirection::Lower, SymbolLevel::Class_);

        self::assertSame(WorseDirection::Lower, $declaration->direction);
    }

    #[Test]
    public function itBuildsAnOccurrenceDeclarationViaTheFactory(): void
    {
        $declaration = ChannelDeclaration::occurrence(SymbolLevel::Class_);

        self::assertNull($declaration->direction);
    }

    #[Test]
    public function itReportsLowerWorseTrueForALowerDirection(): void
    {
        self::assertTrue(ChannelDeclaration::magnitude(WorseDirection::Lower, SymbolLevel::Class_)->isLowerWorse());
    }

    #[Test]
    public function itReportsLowerWorseFalseForAHigherDirection(): void
    {
        self::assertFalse(ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::Class_)->isLowerWorse());
    }

    #[Test]
    public function itReportsLowerWorseNullForAnOccurrenceDeclaration(): void
    {
        self::assertNull(ChannelDeclaration::occurrence(SymbolLevel::Class_)->isLowerWorse());
    }

    #[Test]
    public function itRefusesARepeatedLevel(): void
    {
        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage('more than once');

        ChannelDeclaration::occurrence(SymbolLevel::Class_, SymbolLevel::Class_);
    }

    #[Test]
    public function itYieldsAConfigurationErrorOnlyThroughTheWither(): void
    {
        $plain = ChannelDeclaration::occurrence(SymbolLevel::Project);

        self::assertFalse($plain->isConfigurationError());
        self::assertFalse(ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::Project)->isConfigurationError());
        self::assertTrue($plain->asConfigurationError()->isConfigurationError());
        self::assertFalse($plain->isConfigurationError(), 'The wither must not mutate the declaration it copies.');
    }

    /**
     * `judging()` is `magnitude()` plus the metrics: same shape, same
     * direction requirement, no third {@see \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape}
     * case. A caller that could reach the metrics through
     * `magnitude()` or drop them here would make the two factories differ in
     * something other than that one declared fact.
     */
    #[Test]
    public function itBuildsAJudgingDeclarationThatIsAMagnitudeCarryingItsMetrics(): void
    {
        $declaration = ChannelDeclaration::judging(
            WorseDirection::Higher,
            JudgedMetrics::of(MetricName::COMPLEXITY_CCN),
            SymbolLevel::Callable,
        );

        self::assertSame(WorseDirection::Higher, $declaration->direction);
        self::assertNotNull($declaration->judges);
        self::assertSame([MetricName::COMPLEXITY_CCN], $declaration->judges->keys);
        self::assertFalse($declaration->isConfigurationError());
    }

    /**
     * Naming no judged metric is the default, not an omission to be filled in
     * later: `architecture.circular-dependency` and three others publish a
     * magnitude of their own making, and `null` is how they say so.
     */
    #[Test]
    public function itLeavesTheJudgedMetricsUnsetForTheTwoOlderFactories(): void
    {
        self::assertNull(ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::Project)->judges);
        self::assertNull(ChannelDeclaration::occurrence(SymbolLevel::Project)->judges);
    }

    #[Test]
    public function itCarriesTheJudgedMetricsThroughTheConfigurationErrorWither(): void
    {
        $declaration = ChannelDeclaration::judging(
            WorseDirection::Lower,
            JudgedMetrics::of(MetricName::MAINTAINABILITY_MI),
            SymbolLevel::Callable,
        )->asConfigurationError();

        self::assertNotNull($declaration->judges);
        self::assertSame([MetricName::MAINTAINABILITY_MI], $declaration->judges->keys);
    }

    #[Test]
    public function itOrdersDeclaredLevelsCanonicallySoTwoSpellingsOfOneChannelCompareEqual(): void
    {
        self::assertEquals(
            ChannelDeclaration::occurrence(SymbolLevel::Class_, SymbolLevel::Project, SymbolLevel::Namespace_),
            ChannelDeclaration::occurrence(SymbolLevel::Class_, SymbolLevel::Namespace_, SymbolLevel::Project),
        );
        self::assertSame(
            [SymbolLevel::Class_, SymbolLevel::Namespace_, SymbolLevel::Project],
            ChannelDeclaration::occurrence(SymbolLevel::Project, SymbolLevel::Class_, SymbolLevel::Namespace_)->levels,
        );
    }

    #[Test]
    public function itStatesNoDescriptionUntilOneIsDeclared(): void
    {
        self::assertNull(ChannelDeclaration::occurrence(SymbolLevel::Project)->description);
    }

    /**
     * The wither changes the text and nothing else — in either order with the
     * configuration-error stamp, which is the one other wither and must carry
     * the text across.
     */
    #[Test]
    public function itKeepsEveryOtherFactWhenADescriptionIsDeclared(): void
    {
        $plain = ChannelDeclaration::judging(
            WorseDirection::Lower,
            JudgedMetrics::of(MetricName::MAINTAINABILITY_MI),
            SymbolLevel::Callable,
        );

        $described = $plain->describedAs('Reports a fixture.');

        self::assertSame('Reports a fixture.', $described->description);
        self::assertSame($plain->direction, $described->direction);
        self::assertSame($plain->levels, $described->levels);
        self::assertEquals($plain->judges, $described->judges);
        self::assertFalse($described->isConfigurationError());

        $stamped = $described->asConfigurationError();
        self::assertTrue($stamped->isConfigurationError());
        self::assertSame('Reports a fixture.', $stamped->description);

        self::assertSame('Reports a fixture.', $plain->asConfigurationError()->describedAs('Reports a fixture.')->description);
        self::assertTrue($plain->asConfigurationError()->describedAs('Reports a fixture.')->isConfigurationError());
    }

    #[Test]
    public function itDeclinesTheProducerBoundaryWithoutLosingOtherChannelFacts(): void
    {
        $plain = ChannelDeclaration::judging(
            WorseDirection::Lower,
            JudgedMetrics::of(MetricName::MAINTAINABILITY_MI),
            SymbolLevel::Callable,
        )->describedAs('Reports a fixture.')->asConfigurationError();
        self::assertTrue($plain->usesProducerWarningBoundary);

        $declined = $plain->withoutConfiguredWarningBoundary();
        foreach ([$declined, $declined->describedAs('Reports another fixture.'), $declined->asConfigurationError()] as $copy) {
            self::assertFalse($copy->usesProducerWarningBoundary);
            self::assertSame(WorseDirection::Lower, $copy->direction);
            self::assertSame([SymbolLevel::Callable], $copy->levels);
            self::assertNotNull($copy->judges);
            self::assertSame([MetricName::MAINTAINABILITY_MI], $copy->judges->keys);
            self::assertTrue($copy->isConfigurationError());
        }
        self::assertSame('Reports a fixture.', $declined->description);
        self::assertSame('Reports another fixture.', $declined->describedAs('Reports another fixture.')->description);
        self::assertTrue($plain->usesProducerWarningBoundary);
    }

    #[Test]
    public function itRefusesABlankDescription(): void
    {
        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage('must not be blank');

        ChannelDeclaration::occurrence(SymbolLevel::Project)->describedAs("  \t");
    }
    #[Test]
    public function itPreservesExplicitRunEvidenceAndOtherFactsThroughEveryFluentCopy(): void
    {
        $base = ChannelDeclaration::magnitude(WorseDirection::Lower, SymbolLevel::Namespace_, SymbolLevel::Class_)
            ->describedAs('Reports run evidence.')
            ->withoutConfiguredWarningBoundary()
            ->selectedAs(ChannelSelectionRole::FilterExempt);
        self::assertFalse($base->readsRunEvidence);
        $run = $base->readingRunEvidence();
        self::assertTrue($run->readsRunEvidence);
        self::assertSame($base->direction, $run->direction);
        self::assertSame($base->levels, $run->levels);
        self::assertSame($base->description, $run->description);
        self::assertSame($base->usesProducerWarningBoundary, $run->usesProducerWarningBoundary);
        self::assertSame($base->selectionRole, $run->selectionRole);
        self::assertSame($base->judges, $run->judges);
        self::assertSame($base->isConfigurationError(), $run->isConfigurationError());

        foreach ([$run->asConfigurationError(), $run->describedAs('Another description.'), $run->withoutConfiguredWarningBoundary(), $run->selectedAs(ChannelSelectionRole::Selectable)] as $copy) {
            self::assertTrue($copy->readsRunEvidence);
            self::assertSame($run->direction, $copy->direction);
            self::assertSame($run->levels, $copy->levels);
            self::assertSame($run->judges, $copy->judges);
        }
        self::assertTrue($run->asConfigurationError()->readingRunEvidence()->isConfigurationError());
    }

    #[Test]
    public function itKeepsAggregateSitesDistinctFromValidatorDiagnostics(): void
    {
        $site = ChannelDeclaration::aggregateSite()->describedAs('Dependency site.')
            ->selectedAs(ChannelSelectionRole::Selectable)->withoutConfiguredWarningBoundary()
            ->readingRunEvidence()->withGates();
        self::assertTrue($site->isAggregateSite());
        self::assertFalse($site->isChangeEvent());
        self::assertTrue($site->readsRunEvidence);
        self::assertSame([SymbolLevel::Class_], $site->levels);
        self::assertFalse($site->usesProducerWarningBoundary);
        self::assertFalse($site->isConfigurationError());
        self::assertNull($site->direction);
        self::assertNull($site->judges);
        $this->expectException(LogicException::class);
        $site->asConfigurationError();
    }

    #[Test]
    public function itPreservesARunAuditAcrossCopiesAndRefusesValidatorClassification(): void
    {
        $audit = ChannelDeclaration::runAudit(SymbolLevel::File)->readingRunEvidence()->describedAs('Idle control.')->withGates();

        self::assertFalse($audit->reachedByRuleSuppression);
        self::assertFalse($audit->isConfigurationError());
        self::assertSame([SymbolLevel::File], $audit->levels);
        self::assertTrue(ChannelDeclaration::occurrence(SymbolLevel::File)->reachedByRuleSuppression);
        self::assertFalse(ChannelDeclaration::occurrence(SymbolLevel::File)->asConfigurationError()->reachedByRuleSuppression);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('cannot declare a run audit');
        $audit->asConfigurationError();
    }

    #[Test]
    public function itPreservesChangeEventsAcrossCopiesAndRefusesValidatorClassification(): void
    {
        $event = ChannelDeclaration::changeEvent();
        $copy = $event->describedAs('Changed assignment.')
            ->selectedAs(ChannelSelectionRole::Selectable)->withoutConfiguredWarningBoundary()
            ->readingRunEvidence()->withGates();

        foreach ([$event, $copy] as $declaration) {
            self::assertTrue($declaration->isChangeEvent());
            self::assertTrue($declaration->readsRunEvidence);
            self::assertSame([SymbolLevel::Class_], $declaration->levels);
            self::assertSame(ChannelSelectionRole::Selectable, $declaration->selectionRole);
            self::assertFalse($declaration->usesProducerWarningBoundary);
            self::assertFalse($declaration->isAggregateSite());
            self::assertFalse($declaration->isConfigurationError());
            self::assertNull($declaration->direction);
            self::assertNull($declaration->judges);
        }

        self::assertFalse(ChannelDeclaration::occurrence(SymbolLevel::Class_)->readingRunEvidence()->isChangeEvent());
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('cannot declare a change event');
        $copy->asConfigurationError();
    }

}
