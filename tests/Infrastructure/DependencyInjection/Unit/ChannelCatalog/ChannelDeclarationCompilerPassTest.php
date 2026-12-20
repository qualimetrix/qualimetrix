<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\DependencyInjection\Unit\ChannelCatalog;

use LogicException;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\GotoRule;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\ComplexityRule;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricReachInterface;
use Qualimetrix\Analysis\Evidence\Coupling\ClassRank\ClassRankRule;
use Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationRule;
use Qualimetrix\Analysis\Evidence\Maintainability\MaintainabilityRule;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricReachCatalogInterface;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\RemediationTimeRegistry;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Channel\JudgedMetrics;
use Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface;
use Qualimetrix\Analysis\Finding\Contract\Population\KeyPresent;
use Qualimetrix\Analysis\Finding\Contract\Population\KeyThreshold;
use Qualimetrix\Analysis\Finding\Contract\Population\NameMatches;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationGate;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleFamily;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Analysis\Finding\Rule\RuleInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationRule;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationValidator;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule;
use Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassSummary;
use Qualimetrix\Analysis\Policy\Inline\Directive\UnusedDirectiveRule;
use Qualimetrix\Core\Observation\WorseDirection;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Infrastructure\DependencyInjection\ChannelCatalog\ChannelDeclarationCompilerPass;
use Qualimetrix\Infrastructure\DependencyInjection\ComputedMetrics\ComputedMetricsConfigurator;
use Qualimetrix\Infrastructure\DependencyInjection\Measurement\MeasurementConfigurator;
use Qualimetrix\Infrastructure\DependencyInjection\RuleCatalog\ConfigurationValidatorCompilerPass;
use Qualimetrix\Infrastructure\DependencyInjection\RuleCatalog\RuleConfigurator;
use Qualimetrix\Infrastructure\DependencyInjection\RuleCatalog\RuleRegistryCompilerPass;
use Qualimetrix\Infrastructure\Rule\ChannelUniverse;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(ChannelDeclarationCompilerPass::class)]
final class ChannelDeclarationCompilerPassTest extends TestCase
{
    /** @return iterable<string, array{bool}> */
    public static function producerRegistrationOrders(): iterable
    {
        yield 'rule first' => [true];
        yield 'validator first' => [false];
    }

    #[Test]
    #[DataProvider('producerRegistrationOrders')]
    public function itRefusesAValidatorThatNamesAChannelInsteadOfAProducerInEitherOrder(bool $ruleFirst): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $definitions = [
            LayerDeclarationRule::class => RuleRegistryCompilerPass::TAG,
            FixtureValidatorNamingAChannel::class => ConfigurationValidatorCompilerPass::TAG,
        ];
        if (!$ruleFirst) {
            $definitions = array_reverse($definitions, true);
        }
        foreach ($definitions as $class => $tag) {
            $container->register($class, $class)->addTag($tag);
        }

        self::expectException(LogicException::class);
        self::expectExceptionMessage('names producer "architecture.unmatched-exclude", which is not a registered rule');
        (new ChannelDeclarationCompilerPass())->process($container);
    }
    #[Test]
    public function itCollectsDeclarationsFromEveryTaggedRuleIntoTheRegistry(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(GotoRule::class)
            ->setClass(GotoRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(MaintainabilityRule::class)
            ->setClass(MaintainabilityRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        // A rule with no channelDeclarations() at all must contribute nothing
        // and must not break the pass. A dedicated fixture, not a production
        // rule: after this package every production rule declares something,
        // so any production rule used here would break the moment a later
        // package declares it — which is exactly how this exemplar drifted
        // twice already (ClassCountRule, then UnusedPrivateRule).
        $container->register(FixtureRuleWithNoChannelDeclarations::class)
            ->setClass(FixtureRuleWithNoChannelDeclarations::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        (new ChannelDeclarationCompilerPass())->process($container);

        $definition = $container->getDefinition(ChannelUniverse::class);
        /** @var array<string, ChannelDeclaration> $declarations */
        $declarations = $definition->getArgument('$staticDeclarations');

        self::assertSame(
            ['code-smell.goto', 'maintainability.mi'],
            array_keys($declarations),
        );
        self::assertEquals(
            ChannelDeclaration::occurrence(SymbolLevel::Callable, SymbolLevel::File),
            $declarations['code-smell.goto'],
        );
        self::assertEquals(
            ChannelDeclaration::judging(
                WorseDirection::Lower,
                JudgedMetrics::of(MetricName::MAINTAINABILITY_MI),
                SymbolLevel::Callable,
            )->withGates(
                new PopulationGate('exclude-tests', new FindingChannel('maintainability.mi'), SymbolLevel::Callable, 'callable', new NameMatches('exclude-tests', true), 'The configured test-file exclusion applies.'),
                new PopulationGate('minimum-statements', new FindingChannel('maintainability.mi'), SymbolLevel::Callable, 'callable', new KeyThreshold('minimum-statements', [MetricName::SIZE_METHOD_STATEMENT_COUNT], '>=', 'minimum-statements', 'zero', true), 'Statement count is below the configured minimum.'),
                new PopulationGate('maintainability', new FindingChannel('maintainability.mi'), SymbolLevel::Callable, 'callable', new KeyPresent('maintainability', [MetricName::MAINTAINABILITY_MI]), 'Maintainability was not published.'),
            ),
            $declarations['maintainability.mi'],
        );
        self::assertSame(
            [
                'code-smell.goto' => ['code-smell.goto'],
                'maintainability.mi' => ['maintainability.mi'],
            ],
            $container->getDefinition(ChannelUniverse::class)
                ->getArgument('$staticChannelKeysByProducer'),
        );
    }

    #[Test]
    public function itPairsACodeWithTheDeclaringRulesOwnName(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(ComplexityRule::class)
            ->setClass(ComplexityRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        (new ChannelDeclarationCompilerPass())->process($container);

        $declarations = $container->getDefinition(ChannelUniverse::class)
            ->getArgument('$staticDeclarations');

        self::assertArrayHasKey('complexity.ccn', $declarations);
    }

    #[Test]
    public function itAttributesDiagnosticChannelsToTheirProducerRule(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(LayerViolationRule::class)
            ->setClass(LayerViolationRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(LayerDeclarationRule::class)
            ->setClass(LayerDeclarationRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(LayerDeclarationValidator::class)
            ->setClass(LayerDeclarationValidator::class)
            ->addTag(ConfigurationValidatorCompilerPass::TAG);

        (new ChannelDeclarationCompilerPass())->process($container);

        $channelsByProducer = $container->getDefinition(ChannelUniverse::class)
            ->getArgument('$staticChannelKeysByProducer');

        self::assertContains(
            'architecture.coverage-gap',
            $channelsByProducer[LayerDeclarationRule::NAME],
        );
    }

    /**
     * `architecture.coverage-gap` is emitted by {@see LayerDeclarationValidator}
     * under its own identity, distinct from the producer rule's `NAME`
     * (`architecture.layer-declaration`) — it inherits that rule's declared
     * `REMEDIATION_MINUTES` rather than defining remediation on the validator.
     */
    #[Test]
    public function itAttributesRemediationMinutesToADiagnosticsOwnChannelName(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(LayerViolationRule::class)
            ->setClass(LayerViolationRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(LayerDeclarationRule::class)
            ->setClass(LayerDeclarationRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(LayerDeclarationValidator::class)
            ->setClass(LayerDeclarationValidator::class)
            ->addTag(ConfigurationValidatorCompilerPass::TAG);
        $container->register(RemediationTimeRegistry::class)
            ->setClass(RemediationTimeRegistry::class)
            ->setArguments(['$declarations' => null, '$minutesByRule' => []]);

        (new ChannelDeclarationCompilerPass())->process($container);

        $minutesByRule = $container->getDefinition(RemediationTimeRegistry::class)
            ->getArgument('$minutesByRule');

        self::assertSame(LayerViolationRule::REMEDIATION_MINUTES, $minutesByRule[LayerViolationRule::NAME]);
        self::assertSame(LayerDeclarationRule::REMEDIATION_MINUTES, $minutesByRule['architecture.coverage-gap']);
    }

    #[Test]
    public function itDoesNothingWhenTheRegistryIsNotRegistered(): void
    {
        $container = new ContainerBuilder();
        $container->register(GotoRule::class)
            ->setClass(GotoRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        (new ChannelDeclarationCompilerPass())->process($container);

        self::assertFalse($container->hasDefinition(ChannelUniverse::class));
    }

    #[Test]
    public function itRejectsARuleWithoutItsOwnDescriptionConstant(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleWithInheritedDescription::class)
            ->setClass(FixtureRuleWithInheritedDescription::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        self::expectException(LogicException::class);
        self::expectExceptionMessage('FixtureRuleWithInheritedDescription must declare its own DESCRIPTION constant');

        (new ChannelDeclarationCompilerPass())->process($container);
    }

    #[Test]
    public function itRejectsAnEmptyRuleNameBeforeCollectingItsMetadata(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleWithEmptyName::class)
            ->setClass(FixtureRuleWithEmptyName::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        self::expectException(LogicException::class);
        self::expectExceptionMessage('FixtureRuleWithEmptyName must declare a public non-empty string NAME constant');

        (new ChannelDeclarationCompilerPass())->process($container);
    }

    /**
     * Refused rather than skipped: a producer that contributes nothing to the
     * universe and says so nowhere is the one integrity failure in this pass
     * that used to be silent.
     */
    #[Test]
    public function itThrowsOnATaggedServiceWithNoClass(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register('rule.null_class')
            ->addTag(RuleRegistryCompilerPass::TAG);

        self::expectException(LogicException::class);
        self::expectExceptionMessage('names no class');

        (new ChannelDeclarationCompilerPass())->process($container);
    }

    #[Test]
    public function itThrowsOnAChannelDeclaredByTwoDifferentRuleServices(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register('rule.goto_1')
            ->setClass(GotoRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register('rule.goto_2')
            ->setClass(GotoRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        self::expectException(LogicException::class);
        self::expectExceptionMessage('Duplicate channel declaration for "code-smell.goto"');

        (new ChannelDeclarationCompilerPass())->process($container);
    }

    /**
     * ADR 0031: shape moved off {@see ChannelDeclaration} onto the
     * producer. Registry assembly is the one place left that can catch a
     * producer whose declared {@see ChannelShape} disagrees with the
     * direction its own channel carries.
     */
    #[Test]
    public function itThrowsWhenAProducersDeclaredShapeDisagreesWithItsChannelDirection(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleWithShapeMismatch::class)
            ->setClass(FixtureRuleWithShapeMismatch::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        self::expectException(LogicException::class);
        self::expectExceptionMessage('carries no direction, but producer "fixture.shape-mismatch" declares shape "magnitude"');

        (new ChannelDeclarationCompilerPass())->process($container);
    }

    /**
     * ADR 0046: a channel names the catalog metric its magnitude is read
     * from, and the key it names has to exist. Refused at container build
     * because that is the one place a `Analysis.Finding` declaration and the
     * `Analysis.Evidence.Measurement` catalog are both in hand without either
     * capability importing the other.
     */
    #[Test]
    public function itThrowsWhenAChannelJudgesAMetricTheCatalogDoesNotPublish(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleJudgingAnUnknownMetric::class)
            ->setClass(FixtureRuleJudgingAnUnknownMetric::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        self::expectException(LogicException::class);
        self::expectExceptionMessage('judges "complexity.ccn.mux", which is not a metric the catalog publishes');

        (new ChannelDeclarationCompilerPass())->process($container);
    }

    /**
     * The aggregate half of the same check: `size.class-count.sum` is not a
     * `MetricName` constant, and the synthetic fixture declares it exactly.
     * A check that only compared against constant values would have forced
     * every aggregate-reading channel to declare a key its rule never asks
     * for.
     */
    #[Test]
    public function itAcceptsAnAggregateSpellingOfAPublishedMetric(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleJudgingAnAggregate::class)
            ->setClass(FixtureRuleJudgingAnAggregate::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        (new ChannelDeclarationCompilerPass())->process($container);

        $declarations = $container->getDefinition(ChannelUniverse::class)->getArgument('$staticDeclarations');
        self::assertIsArray($declarations);
        $declaration = $declarations[FixtureRuleJudgingAnAggregate::NAME];
        self::assertInstanceOf(ChannelDeclaration::class, $declaration);
        self::assertNotNull($declaration->judges);
        self::assertSame(['size.class-count.sum'], $declaration->judges->keys);
    }

    /**
     * A judged metric is where a *reported magnitude* comes from, so an
     * `occurrence` producer naming one is refused — and refused under its own
     * message, ahead of the direction check, which would otherwise report the
     * same fixture as a direction disagreement and say nothing about the
     * judged metric that caused it. `coupling.class-rank` is the live case
     * this keeps honest: it reads a catalog metric and is deliberately
     * `occurrence` (ADR 0017 point 5), so "just declare it" must not be a
     * thing the build quietly permits.
     */
    #[Test]
    public function itThrowsWhenAnOccurrenceProducerNamesAJudgedMetric(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureOccurrenceRuleJudgingAMetric::class)
            ->setClass(FixtureOccurrenceRuleJudgingAMetric::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        self::expectException(LogicException::class);
        self::expectExceptionMessage('names a judged metric, but producer "fixture.judging-occurrence" declares shape "occurrence"');

        (new ChannelDeclarationCompilerPass())->process($container);
    }

    /**
     * The display family is derived from a producer's name rather than
     * declared beside it, so a name with no first segment would reach
     * `qmx rules` as an empty group heading. Refused at container build
     * instead — the listing has no way to ask about a producer it is already
     * printing.
     */
    #[Test]
    public function itThrowsWhenAProducerNameIsMalformed(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleWithoutAFamily::class)
            ->setClass(FixtureRuleWithoutAFamily::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        self::expectException(LogicException::class);
        self::expectExceptionMessage('Producer ".orphan" is not a well-formed name');

        (new ChannelDeclarationCompilerPass())->process($container);
    }

    /**
     * A validator borrows its producer rule's name (ADR 0030); ADR 0031 adds
     * that the two must also agree on what their shared producer's findings
     * mean for baseline purposes.
     */
    #[Test]
    public function itThrowsWhenTwoClassesUnderOneProducerNameDeclareDifferentShapes(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleForShapeAgreement::class)
            ->setClass(FixtureRuleForShapeAgreement::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(FixtureValidatorWithDisagreeingShape::class)
            ->setClass(FixtureValidatorWithDisagreeingShape::class)
            ->addTag(ConfigurationValidatorCompilerPass::TAG);

        self::expectException(LogicException::class);
        self::expectExceptionMessage('declares shape "magnitude" for producer "fixture.shape-agreement", but the rule declares "occurrence"');

        (new ChannelDeclarationCompilerPass())->process($container);
    }

    #[Test]
    public function itRecordsEveryTaggedRuleNameEvenWhenItDeclaresNoChannel(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(GotoRule::class)
            ->setClass(GotoRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(FixtureRuleWithNoChannelDeclarations::class)
            ->setClass(FixtureRuleWithNoChannelDeclarations::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        (new ChannelDeclarationCompilerPass())->process($container);

        $support = $container->getDefinition(ChannelUniverse::class)
            ->getArgument('$thresholdOverrideSupportByRule');

        self::assertSame(
            ['code-smell.goto' => false, 'fixture.no-channel-declarations' => false],
            $support,
            'A rule name exists whether or not the rule declares channels — computed.health declares none at all.',
        );
    }

    #[Test]
    public function itCarriesTheDeclaredThresholdOverrideSupportRatherThanInferringIt(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(ComplexityRule::class)
            ->setClass(ComplexityRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(GotoRule::class)
            ->setClass(GotoRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        (new ChannelDeclarationCompilerPass())->process($container);

        $support = $container->getDefinition(ChannelUniverse::class)
            ->getArgument('$thresholdOverrideSupportByRule');

        self::assertTrue($support[ComplexityRule::NAME]);
        self::assertFalse($support[GotoRule::NAME]);
    }

    /**
     * The rule half of the description split: a channel not named after its
     * producer would otherwise publish the producer's own text as its own.
     */
    #[Test]
    public function itThrowsWhenARulesChannelNotNamedAfterItDeclaresNoDescription(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleWithUndescribedSecondaryChannel::class)
            ->setClass(FixtureRuleWithUndescribedSecondaryChannel::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        self::expectException(LogicException::class);
        self::expectExceptionMessage('Channel "fixture.secondary.undescribed" declared by');

        (new ChannelDeclarationCompilerPass())->process($container);
    }

    /**
     * The validator half: every channel a validator declares borrows its
     * producer's name, so none of them is named after it and each needs its
     * own text.
     */
    #[Test]
    public function itThrowsWhenAValidatorsChannelDeclaresNoDescription(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleForShapeAgreement::class)
            ->setClass(FixtureRuleForShapeAgreement::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(FixtureValidatorWithUndescribedChannel::class)
            ->setClass(FixtureValidatorWithUndescribedChannel::class)
            ->addTag(ConfigurationValidatorCompilerPass::TAG);

        self::expectException(LogicException::class);
        self::expectExceptionMessage('Channel "fixture.undescribed-diagnostic" declared by');

        (new ChannelDeclarationCompilerPass())->process($container);
    }

    /** The channel named after its producer is described by the producer alone. */
    #[Test]
    public function itThrowsWhenTheChannelNamedAfterItsProducerDeclaresADescriptionToo(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleDescribingItsOwnChannel::class)
            ->setClass(FixtureRuleDescribingItsOwnChannel::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        self::expectException(LogicException::class);
        self::expectExceptionMessage('Channel "fixture.self-described" declared by');

        (new ChannelDeclarationCompilerPass())->process($container);
    }

    /**
     * The legitimate forms beside the two refusals: an undescribed channel
     * named after its producer and a described one that is not both
     * assemble, and the description reaches the registry intact.
     */
    #[Test]
    public function itAcceptsADescribedSecondaryChannelBesideAnUndescribedPrimaryOne(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(LayerViolationRule::class)
            ->setClass(LayerViolationRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(LayerDeclarationRule::class)
            ->setClass(LayerDeclarationRule::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(LayerDeclarationValidator::class)
            ->setClass(LayerDeclarationValidator::class)
            ->addTag(ConfigurationValidatorCompilerPass::TAG);

        (new ChannelDeclarationCompilerPass())->process($container);

        /** @var array<string, ChannelDeclaration> $declarations */
        $declarations = $container->getDefinition(ChannelUniverse::class)->getArgument('$staticDeclarations');

        self::assertNull($declarations[LayerViolationRule::NAME]->description);
        self::assertNotNull($declarations[ArchitectureChannels::DOUBTED_ASSIGNMENT_DIAGNOSTIC_NAME]->description);
        // Stamped as a configuration error, and still carrying its own text.
        self::assertTrue($declarations['architecture.coverage-gap']->isConfigurationError());
        self::assertNotNull($declarations['architecture.coverage-gap']->description);
    }

    #[Test]
    public function itRefusesARuleChannelWithBothCatalogJudgesAndExplicitRunEvidence(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleWithConflictingReach::class)
            ->setClass(FixtureRuleWithConflictingReach::class)
            ->addTag(RuleRegistryCompilerPass::TAG);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('names catalog judges and explicit run evidence');
        (new ChannelDeclarationCompilerPass())->process($container);
    }

    #[Test]
    public function itRefusesAValidatorChannelWithBothCatalogJudgesAndExplicitRunEvidence(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleJudgingAnAggregate::class)
            ->setClass(FixtureRuleJudgingAnAggregate::class)
            ->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(FixtureValidatorWithConflictingReach::class)
            ->setClass(FixtureValidatorWithConflictingReach::class)
            ->addTag(ConfigurationValidatorCompilerPass::TAG);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('names catalog judges and explicit run evidence');
        (new ChannelDeclarationCompilerPass())->process($container);
    }

    #[Test]
    public function itKeepsTheSixRunEvidenceEmittersExplicitAtTheirOwners(): void
    {
        foreach ([
            ClassRankRule::channelDeclarations()[ClassRankRule::NAME],
            LayerViolationRule::channelDeclarations()[LayerViolationRule::NAME],
            UnassignedClassSummary::unassignedClassChannel(),
            CircularDependencyRule::channelDeclarations()[CircularDependencyRule::NAME],
            CodeDuplicationRule::channelDeclarations()[CodeDuplicationRule::NAME],
            array_values(UnusedDirectiveRule::channelDeclarations())[0],
        ] as $declaration) {
            self::assertTrue($declaration->readsRunEvidence);
            self::assertNull($declaration->judges);
        }
    }

    #[Test]
    public function itSuppliesMandatoryReachPortsThroughTheExistingComposition(): void
    {
        $container = new ContainerBuilder();
        (new MeasurementConfigurator())->configure($container);
        (new ComputedMetricsConfigurator())->configure($container);
        (new RuleConfigurator())->configure($container);

        $universe = $container->getDefinition(ChannelUniverse::class);
        self::assertSame(MetricReachCatalogInterface::class, (string) $universe->getArgument('$metricReachCatalog'));
        self::assertSame(ComputedMetricReachInterface::class, (string) $universe->getArgument('$computedMetricReach'));
        self::assertSame('qmx.measurement.aggregation', (string) $container->getAlias(MetricReachCatalogInterface::class));
        $reach = $container->getDefinition((string) $container->getAlias(ComputedMetricReachInterface::class));
        self::assertSame(MetricReachCatalogInterface::class, (string) $reach->getArgument(0));
    }

    #[Test]
    public function itChargesOnlyTheProjectMagnitudeEvenWhenItsSitesAreDeclaredFirst(): void
    {
        $minutes = self::compileSites([
            'fixture.site' => ChannelDeclaration::aggregateSite()->describedAs('One contributing site.'),
            FixtureAggregate::NAME => ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::Project),
        ]);
        self::assertSame(0, $minutes['fixture.site']);
        self::assertSame(15, $minutes[FixtureAggregate::NAME]);
    }

    #[Test]
    public function itPublishesAnExplicitZeroForThePrimaryChangeEvent(): void
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureRuleWithShapeMismatch::class, FixtureRuleWithShapeMismatch::class)->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(RemediationTimeRegistry::class)->setArguments(['$declarations' => null, '$minutesByRule' => []]);
        FixtureRuleWithShapeMismatch::$shape = ChannelShape::Occurrence;
        try {
            (new ChannelDeclarationCompilerPass())->process($container);
        } finally {
            FixtureRuleWithShapeMismatch::$shape = ChannelShape::Magnitude;
        }

        $minutes = $container->getDefinition(RemediationTimeRegistry::class)->getArgument('$minutesByRule');
        self::assertSame([FixtureRuleWithShapeMismatch::NAME => 0], $minutes);
    }

    #[Test]
    public function itRefusesChangeEventsWithPositiveRemediationMinutes(): void
    {
        self::expectException(LogicException::class);
        self::expectExceptionMessage('requires zero remediation minutes');
        self::compileSites([FixtureAggregate::NAME => ChannelDeclaration::changeEvent()], ChannelShape::Occurrence);
    }

    /** @return iterable<string, array{array<string, ChannelDeclaration>, ChannelShape}> */
    public static function invalidSites(): iterable
    {
        $site = ChannelDeclaration::aggregateSite()->describedAs('One contributing site.');
        $secondary = ['fixture.site' => $site];
        yield 'no primary' => [$secondary, ChannelShape::Magnitude];
        yield 'site as primary' => [[FixtureAggregate::NAME => $site], ChannelShape::Magnitude];
        yield 'class magnitude' => [$secondary + [FixtureAggregate::NAME => ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::Class_)], ChannelShape::Magnitude];
        yield 'occurrence rule' => [$secondary + [FixtureAggregate::NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)], ChannelShape::Occurrence];
    }

    /** @param array<string, ChannelDeclaration> $declarations */
    #[Test]
    #[DataProvider('invalidSites')]
    public function itRefusesSitesWithoutTheirOwnProjectMagnitude(array $declarations, ChannelShape $shape): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Aggregate site');
        self::compileSites($declarations, $shape);
    }

    /**
     * @param array<string, ChannelDeclaration> $declarations
     *
     * @return array<string, int>
     */
    private static function compileSites(array $declarations, ChannelShape $shape = ChannelShape::Magnitude): array
    {
        $container = new ContainerBuilder();
        self::registerUniverse($container);
        $container->register(FixtureAggregate::class, FixtureAggregate::class)->addTag(RuleRegistryCompilerPass::TAG);
        $container->register(RemediationTimeRegistry::class)->setArguments(['$declarations' => null, '$minutesByRule' => []]);
        FixtureAggregate::$channels = $declarations;
        FixtureAggregate::$shape = $shape;
        try {
            (new ChannelDeclarationCompilerPass())->process($container);
            return $container->getDefinition(RemediationTimeRegistry::class)->getArgument('$minutesByRule');
        } finally {
            FixtureAggregate::$channels = [];
            FixtureAggregate::$shape = ChannelShape::Magnitude;
        }
    }

    private static function registerUniverse(ContainerBuilder $container): void
    {
        $container->register(ChannelUniverse::class)
            ->setArguments([
                '$staticDeclarations' => [],
                '$staticChannelKeysByProducer' => [],
                '$thresholdOverrideSupportByRule' => [],
                '$computedMetricRuleName' => '',
            ]);
    }
}

/** @internal */
final class FixtureAggregate extends AbstractRule
{
    public const string NAME = 'fixture.aggregate';
    public const string DESCRIPTION = 'Aggregate with dependency sites.';
    public const string DOCS_PAGE = 'rules/architecture.md';
    public const int REMEDIATION_MINUTES = 15;
    public static ChannelShape $shape = ChannelShape::Magnitude;
    /** @var array<string, ChannelDeclaration> */
    public static array $channels = [];

    public static function shape(): ChannelShape
    {
        return self::$shape;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return self::$channels;
    }

    public static function getOptionsClass(): string
    {
        return FixtureOptionsWithNoChannelDeclarations::class;
    }

    public function analyze(AnalysisContext $context): array
    {
        return [];
    }
}

/** @internal */
final class FixtureRuleWithInheritedDescription extends AbstractRule
{
    public const string NAME = 'fixture.inherited-description';

    public const string DOCS_PAGE = 'rules/code-smell.md';

    public const int REMEDIATION_MINUTES = 15;

    public const ChannelShape SHAPE = ChannelShape::Occurrence;

    public static function getOptionsClass(): string
    {
        return RuleOptionsInterface::class;
    }

    public function analyze(AnalysisContext $context): array
    {
        return [];
    }
}

/** @internal */
final class FixtureRuleWithEmptyName extends AbstractRule
{
    public const string NAME = '';

    public const string DESCRIPTION = 'A fixture with an empty rule name.';

    public const string DOCS_PAGE = 'rules/code-smell.md';

    public const int REMEDIATION_MINUTES = 15;

    public const ChannelShape SHAPE = ChannelShape::Occurrence;

    public static function getOptionsClass(): string
    {
        return RuleOptionsInterface::class;
    }

    public function analyze(AnalysisContext $context): array
    {
        return [];
    }
}

/**
 * @internal
 *
 * The "declares nothing" exemplar for {@see ChannelDeclarationCompilerPassTest}.
 * Deliberately a dedicated fixture, not a production rule: every production
 * rule reachable from the explicit capability roots,
 * including `src/Analysis/Policy/Architecture/LayerViolation/*Rule.php`,
 * `src/Analysis/Evidence/CircularDependency/*Rule.php`, and
 * `src/Analysis/Evidence/Duplication/*Rule.php` now declares a channel under
 * ADR 0017, so pointing this test at
 * one would break again the moment a future package declared it — which is
 * exactly how this exemplar drifted twice already (`ClassCountRule`, then
 * `UnusedPrivateRule`). A fixture with no production meaning cannot drift
 * that way.
 */
final class FixtureRuleWithNoChannelDeclarations implements RuleInterface
{
    public const string NAME = 'fixture.no-channel-declarations';

    public const string DOCS_PAGE = 'rules/code-smell.md';

    public const int REMEDIATION_MINUTES = 15;

    public function getName(): string
    {
        return self::NAME;
    }

    public static function getDescription(): string
    {
        return 'Fixture rule with no channelDeclarations() method, for the compiler pass "declares nothing" case.';
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Occurrence;
    }

    /**
     * @return list<\Qualimetrix\Analysis\Finding\Contract\Finding>
     */
    /**
     * A double with no producers of its own: an empty activity declares
     * nothing, and absence is not disablement.
     *
     * @return array<string, array<string, bool>>
     */
    public function levelActivity(): array
    {
        return [];
    }

    public function analyze(AnalysisContext $context): array
    {
        return [];
    }

    /**
     * @return class-string<RuleOptionsInterface>
     */
    public static function getOptionsClass(): string
    {
        return FixtureOptionsWithNoChannelDeclarations::class;
    }
}

/** @internal A change event whose producer claims magnitude unless the test corrects its shape. */
final class FixtureRuleWithShapeMismatch implements RuleInterface
{
    public const string NAME = 'fixture.shape-mismatch';

    public const string DOCS_PAGE = 'rules/architecture.md';

    public const int REMEDIATION_MINUTES = 0;
    public static ChannelShape $shape = ChannelShape::Magnitude;

    public function getName(): string
    {
        return self::NAME;
    }

    public static function getDescription(): string
    {
        return 'A change in a declaration.';
    }

    public static function shape(): ChannelShape
    {
        return self::$shape;
    }

    /**
     * @return list<\Qualimetrix\Analysis\Finding\Contract\Finding>
     */
    /**
     * A double with no producers of its own: an empty activity declares
     * nothing, and absence is not disablement.
     *
     * @return array<string, array<string, bool>>
     */
    public function levelActivity(): array
    {
        return [];
    }

    public function analyze(AnalysisContext $context): array
    {
        return [];
    }

    /**
     * @return class-string<RuleOptionsInterface>
     */
    public static function getOptionsClass(): string
    {
        return FixtureOptionsWithNoChannelDeclarations::class;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [self::NAME => ChannelDeclaration::changeEvent()];
    }
}

/**
 * @internal
 *
 * A rule and a validator that share one producer name but disagree on
 * {@see ConfigurationValidatorInterface::shape()} —
 * {@see ChannelDeclarationCompilerPassTest::itThrowsWhenTwoClassesUnderOneProducerNameDeclareDifferentShapes()}.
 */
final class FixtureRuleForShapeAgreement implements RuleInterface
{
    public const string NAME = 'fixture.shape-agreement';

    public const string DOCS_PAGE = 'rules/code-smell.md';

    public const int REMEDIATION_MINUTES = 5;

    public function getName(): string
    {
        return self::NAME;
    }

    public static function getDescription(): string
    {
        return 'Fixture rule half of a mismatched producer pair.';
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Occurrence;
    }

    /**
     * @return list<\Qualimetrix\Analysis\Finding\Contract\Finding>
     */
    /**
     * A double with no producers of its own: an empty activity declares
     * nothing, and absence is not disablement.
     *
     * @return array<string, array<string, bool>>
     */
    public function levelActivity(): array
    {
        return [];
    }

    public function analyze(AnalysisContext $context): array
    {
        return [];
    }

    /**
     * @return class-string<RuleOptionsInterface>
     */
    public static function getOptionsClass(): string
    {
        return FixtureOptionsWithNoChannelDeclarations::class;
    }

    /**
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array
    {
        return [self::NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)];
    }
}

/** @internal Declares `magnitude`, disagreeing with {@see FixtureRuleForShapeAgreement::shape()}. */
final class FixtureValidatorWithDisagreeingShape implements ConfigurationValidatorInterface
{
    public static function producerRuleName(): string
    {
        return FixtureRuleForShapeAgreement::NAME;
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Magnitude;
    }

    /**
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array
    {
        return [
            'fixture.diagnostic' => ChannelDeclaration::magnitude(
                WorseDirection::Higher,
                SymbolLevel::Project,
            ),
        ];
    }

    public function validate(AnalysisContext $context): array
    {
        return [];
    }
}

/** @internal A channel can carry remediation minutes without being a producer. */
final class FixtureValidatorNamingAChannel implements ConfigurationValidatorInterface
{
    public static function producerRuleName(): string
    {
        return ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME;
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Occurrence;
    }

    public static function channelDeclarations(): array
    {
        return [];
    }

    public function validate(AnalysisContext $context): array
    {
        return [];
    }
}

/**
 * @internal
 *
 * Minimal {@see RuleOptionsInterface} for {@see FixtureRuleWithNoChannelDeclarations}.
 * Never actually invoked by this test — the compiler pass never calls
 * `getOptionsClass()` — but the return type must be a real class-string.
 */
final class FixtureOptionsWithNoChannelDeclarations implements RuleOptionsInterface
{
    /**
     */
    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        return new self();
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function getSeverity(int|float $value): ?Severity
    {
        return null;
    }

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([]);
    }
}

/**
 * @internal
 *
 * A name whose first dot-separated segment is empty — the one shape
 * {@see RuleFamily} cannot answer for, and therefore the shape
 * {@see ChannelDeclarationCompilerPassTest::itThrowsWhenAProducerNameIsMalformed()}
 * requires the container build to refuse.
 */
final class FixtureRuleWithoutAFamily implements RuleInterface
{
    public const string NAME = '.orphan';

    public const string DOCS_PAGE = 'rules/code-smell.md';

    public const int REMEDIATION_MINUTES = 15;

    public function getName(): string
    {
        return self::NAME;
    }

    public static function getDescription(): string
    {
        return 'Fixture rule whose name has no non-empty first segment.';
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Occurrence;
    }

    /**
     * @return list<\Qualimetrix\Analysis\Finding\Contract\Finding>
     */
    /**
     * A double with no producers of its own: an empty activity declares
     * nothing, and absence is not disablement.
     *
     * @return array<string, array<string, bool>>
     */
    public function levelActivity(): array
    {
        return [];
    }

    public function analyze(AnalysisContext $context): array
    {
        return [];
    }

    /**
     * @return class-string<RuleOptionsInterface>
     */
    public static function getOptionsClass(): string
    {
        return FixtureOptionsWithNoChannelDeclarations::class;
    }
}

/**
 * @internal
 *
 * A key one character away from a real aggregate spelling — the typo class the
 * catalog check exists for.
 */
final class FixtureRuleJudgingAnUnknownMetric implements RuleInterface
{
    public const string NAME = 'fixture.unknown-judged-metric';

    public const string DOCS_PAGE = 'rules/code-smell.md';

    public const int REMEDIATION_MINUTES = 5;

    public function getName(): string
    {
        return self::NAME;
    }

    public static function getDescription(): string
    {
        return 'Fixture rule for the judged-metric half of registry assembly.';
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Magnitude;
    }

    /**
     * A double with no producers of its own: an empty activity declares
     * nothing, and absence is not disablement.
     *
     * @return array<string, array<string, bool>>
     */
    public function levelActivity(): array
    {
        return [];
    }

    /**
     * @return list<\Qualimetrix\Analysis\Finding\Contract\Finding>
     */
    public function analyze(AnalysisContext $context): array
    {
        return [];
    }

    /**
     * @return class-string<RuleOptionsInterface>
     */
    public static function getOptionsClass(): string
    {
        return FixtureOptionsWithNoChannelDeclarations::class;
    }

    /**
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array
    {
        return [self::NAME => ChannelDeclaration::judging(
            WorseDirection::Higher,
            JudgedMetrics::of('complexity.ccn.mux'),
            SymbolLevel::Class_,
        )];
    }
}

/**
 * @internal
 *
 * Judges an aggregate spelling, which no `MetricName` constant equals.
 */
final class FixtureRuleJudgingAnAggregate implements RuleInterface
{
    public const string NAME = 'fixture.aggregate-judged-metric';

    public const string DOCS_PAGE = 'rules/code-smell.md';

    public const int REMEDIATION_MINUTES = 5;

    public function getName(): string
    {
        return self::NAME;
    }

    public static function getDescription(): string
    {
        return 'Fixture rule for the judged-metric half of registry assembly.';
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Magnitude;
    }

    /**
     * A double with no producers of its own: an empty activity declares
     * nothing, and absence is not disablement.
     *
     * @return array<string, array<string, bool>>
     */
    public function levelActivity(): array
    {
        return [];
    }

    /**
     * @return list<\Qualimetrix\Analysis\Finding\Contract\Finding>
     */
    public function analyze(AnalysisContext $context): array
    {
        return [];
    }

    /**
     * @return class-string<RuleOptionsInterface>
     */
    public static function getOptionsClass(): string
    {
        return FixtureOptionsWithNoChannelDeclarations::class;
    }

    /**
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array
    {
        return [self::NAME => ChannelDeclaration::judging(
            WorseDirection::Higher,
            JudgedMetrics::of('size.class-count.sum'),
            SymbolLevel::Namespace_,
        )];
    }
}

/**
 * @internal
 *
 * Declares `occurrence` and names a judged metric anyway.
 */
final class FixtureOccurrenceRuleJudgingAMetric implements RuleInterface
{
    public const string NAME = 'fixture.judging-occurrence';

    public const string DOCS_PAGE = 'rules/code-smell.md';

    public const int REMEDIATION_MINUTES = 5;

    public function getName(): string
    {
        return self::NAME;
    }

    public static function getDescription(): string
    {
        return 'Fixture rule for the judged-metric half of registry assembly.';
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Occurrence;
    }

    /**
     * A double with no producers of its own: an empty activity declares
     * nothing, and absence is not disablement.
     *
     * @return array<string, array<string, bool>>
     */
    public function levelActivity(): array
    {
        return [];
    }

    /**
     * @return list<\Qualimetrix\Analysis\Finding\Contract\Finding>
     */
    public function analyze(AnalysisContext $context): array
    {
        return [];
    }

    /**
     * @return class-string<RuleOptionsInterface>
     */
    public static function getOptionsClass(): string
    {
        return FixtureOptionsWithNoChannelDeclarations::class;
    }

    /**
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array
    {
        return [self::NAME => ChannelDeclaration::judging(
            WorseDirection::Higher,
            JudgedMetrics::of('cohesion.lcom'),
            SymbolLevel::Class_,
        )];
    }
}

/**
 * @internal
 *
 * A primary channel plus one named otherwise and left undescribed —
 * {@see ChannelDeclarationCompilerPassTest::itThrowsWhenARulesChannelNotNamedAfterItDeclaresNoDescription()}.
 */
final class FixtureRuleWithUndescribedSecondaryChannel implements RuleInterface
{
    public const string NAME = 'fixture.secondary';

    public const string DOCS_PAGE = 'rules/code-smell.md';

    public const int REMEDIATION_MINUTES = 5;

    public function getName(): string
    {
        return self::NAME;
    }

    public static function getDescription(): string
    {
        return 'Fixture rule with an undescribed secondary channel.';
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Occurrence;
    }

    /** @return array<string, array<string, bool>> */
    public function levelActivity(): array
    {
        return [];
    }

    public function analyze(AnalysisContext $context): array
    {
        return [];
    }

    /** @return class-string<RuleOptionsInterface> */
    public static function getOptionsClass(): string
    {
        return FixtureOptionsWithNoChannelDeclarations::class;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [
            self::NAME => ChannelDeclaration::occurrence(SymbolLevel::Project),
            'fixture.secondary.undescribed' => ChannelDeclaration::occurrence(SymbolLevel::Project),
        ];
    }
}

/**
 * @internal
 *
 * Describes the channel named after it a second time —
 * {@see ChannelDeclarationCompilerPassTest::itThrowsWhenTheChannelNamedAfterItsProducerDeclaresADescriptionToo()}.
 */
final class FixtureRuleDescribingItsOwnChannel implements RuleInterface
{
    public const string NAME = 'fixture.self-described';

    public const string DOCS_PAGE = 'rules/code-smell.md';

    public const int REMEDIATION_MINUTES = 5;

    public function getName(): string
    {
        return self::NAME;
    }

    public static function getDescription(): string
    {
        return 'Fixture rule describing its own channel twice.';
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Occurrence;
    }

    /** @return array<string, array<string, bool>> */
    public function levelActivity(): array
    {
        return [];
    }

    public function analyze(AnalysisContext $context): array
    {
        return [];
    }

    /** @return class-string<RuleOptionsInterface> */
    public static function getOptionsClass(): string
    {
        return FixtureOptionsWithNoChannelDeclarations::class;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [self::NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)->describedAs('A second text.')];
    }
}

/** @internal Shares {@see FixtureRuleForShapeAgreement}'s shape and leaves its channel undescribed. */
final class FixtureValidatorWithUndescribedChannel implements ConfigurationValidatorInterface
{
    public static function producerRuleName(): string
    {
        return FixtureRuleForShapeAgreement::NAME;
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Occurrence;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return ['fixture.undescribed-diagnostic' => ChannelDeclaration::occurrence(SymbolLevel::Project)];
    }

    public function validate(AnalysisContext $context): array
    {
        return [];
    }
}

/** @internal Contradictory reach metadata for the assembly refusal. */
final class FixtureRuleWithConflictingReach implements RuleInterface
{
    public const string NAME = 'fixture.conflicting-reach';

    public const string DOCS_PAGE = 'rules/code-smell.md';

    public const int REMEDIATION_MINUTES = 5;

    public function getName(): string
    {
        return self::NAME;
    }

    public static function getDescription(): string
    {
        return 'Fixture rule for the judged-metric half of registry assembly.';
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Magnitude;
    }

    /**
     * @return list<\Qualimetrix\Analysis\Finding\Contract\Finding>
     */
    public function analyze(AnalysisContext $context): array
    {
        return [];
    }

    /**
     * @return class-string<RuleOptionsInterface>
     */
    public static function getOptionsClass(): string
    {
        return FixtureOptionsWithNoChannelDeclarations::class;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [self::NAME => ChannelDeclaration::judging(
            WorseDirection::Higher,
            JudgedMetrics::of('size.class-count.sum'),
            SymbolLevel::Namespace_,
        )->readingRunEvidence()];
    }
}

/** @internal Shares the magnitude producer while contradicting its reach authority. */
final class FixtureValidatorWithConflictingReach implements ConfigurationValidatorInterface
{
    public static function producerRuleName(): string
    {
        return FixtureRuleJudgingAnAggregate::NAME;
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Magnitude;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return ['fixture.conflicting-diagnostic' => ChannelDeclaration::judging(
            WorseDirection::Higher,
            JudgedMetrics::of(MetricName::COMPLEXITY_CCN),
            SymbolLevel::Class_,
        )->readingRunEvidence()->describedAs('Reports conflicting evidence.')];
    }

    /** @return list<\Qualimetrix\Analysis\Finding\Contract\Finding> */
    public function validate(AnalysisContext $context): array
    {
        return [];
    }
}
