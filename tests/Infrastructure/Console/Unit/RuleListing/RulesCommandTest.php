<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit\RuleListing;

use Closure;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;

use Qualimetrix\Analysis\Configuration\Contract\Pipeline\ConfigurationPipelineInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Configuration\ComputedMetricConfiguratorInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricReachInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricReachCatalogInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Channel\JudgedMetrics;
use Qualimetrix\Analysis\Finding\Contract\Rule\CliAliasReader;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\FrameworkOptionKeys;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleMetadata;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Rule\RuleInterface;
use Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms\RuleOptionDocumentForms;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessOptions;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationOptions;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationOptions;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;
use Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassOptions;
use Qualimetrix\Core\Observation\WorseDirection;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Infrastructure\Console\Invocation\Configuration\ConfigurationInputAdapter;
use Qualimetrix\Infrastructure\Console\RuleListing\RuleListingPresenter;
use Qualimetrix\Infrastructure\Console\RuleListing\RulesCommand;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Rule\Contract\RuleChannelSnapshotFactoryInterface;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(RulesCommand::class)]
#[CoversClass(RuleListingPresenter::class)]
final class RulesCommandTest extends TestCase
{
    #[Test]
    public function itSetsTheCommandNameAndDescription(): void
    {
        $command = $this->createCommand([]);

        self::assertSame('rules', $command->getName());
        self::assertSame('List all available analysis rules', $command->getDescription());
    }

    #[Test]
    public function itConfiguresTheGroupOption(): void
    {
        $command = $this->createCommand([]);
        $definition = $command->getDefinition();

        self::assertTrue($definition->hasOption('group'));

        $option = $definition->getOption('group');
        self::assertSame('g', $option->getShortcut());
        self::assertTrue($option->isValueRequired());
    }

    #[Test]
    public function itDisplaysNoRulesMessageWhenNoRulesAreRegistered(): void
    {
        $tester = new CommandTester($this->createCommand([]));
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('No rules found', $tester->getDisplay());
    }

    #[Test]
    public function itMarksFinalOnlyAndDisabledSelectorsFromTheDocument(): void
    {
        $tester = new CommandTester($this->createCommand(
            [
                $this->createRuleMock('complexity.ccn', 'Cyclomatic complexity'),
                $this->createRuleMock('size.class-count', 'Class count'),
            ],
            only: ['complexity.*'],
            disabled: ['size.class-count'],
        ));
        $tester->execute([]);

        self::assertStringContainsString('Only selected by configuration: complexity.*', $tester->getDisplay());
        self::assertStringContainsString('Disabled by configuration: disabled_rules[0]: size.class-count', $tester->getDisplay());
        self::assertStringContainsString('Selection source: only_rules: [complexity.*] (configuration file "/project/qmx.yaml"; layer 0)', $tester->getDisplay());
        self::assertStringContainsString('Selection source: disabled_rules[0]: size.class-count (configuration file "/project/qmx.yaml"; layer 0)', $tester->getDisplay());
    }

    #[Test]
    public function itListsBothEqualRankDisableWritersForOneProducer(): void
    {
        $tester = new CommandTester($this->createCommand(
            [$this->createRuleMock('complexity.alpha.beta', 'Nested complexity')],
            disabled: ['complexity.*', 'complexity.alpha.*'],
        ));
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString(
            'Disabled by configuration: disabled_rules[0]: complexity.*, disabled_rules[1]: complexity.alpha.*',
            $tester->getDisplay(),
        );
        self::assertStringContainsString('Selection source: disabled_rules[0]: complexity.* (configuration file "/project/qmx.yaml"; layer 0)', $tester->getDisplay());
        self::assertStringContainsString('Selection source: disabled_rules[1]: complexity.alpha.* (configuration file "/project/qmx.yaml"; layer 0)', $tester->getDisplay());
    }

    #[Test]
    public function itListsNamedComputedMetricsResolvedFromTheDocument(): void
    {
        $tester = new CommandTester($this->createCommand(
            [],
            definitions: [new ComputedMetricDefinition('computed.delivery-risk', ['class' => '1'], 'Delivery risk', [SymbolLevel::Class_])],
        ));
        $tester->execute([]);

        self::assertStringContainsString('Computed metrics: computed.delivery-risk', $tester->getDisplay());
    }

    #[Test]
    public function itResolvesAComputedChannelLevelSelectorAgainstTheListingSnapshot(): void
    {
        $snapshots = 0;
        $tester = new CommandTester($this->createCommand(
            [$this->createRuleMock('computed', 'Computed metrics')],
            only: ['computed.delivery-risk:class'],
            definitions: [new ComputedMetricDefinition('computed.delivery-risk', ['class' => '1'], 'Delivery risk', [SymbolLevel::Class_])],
            snapshotObserved: static function () use (&$snapshots): void {
                ++$snapshots;
            },
        ));
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('computed', $tester->getDisplay());
        self::assertStringContainsString('Computed metrics: computed.delivery-risk', $tester->getDisplay());
        self::assertStringContainsString('Only selected by configuration: computed.delivery-risk:class', $tester->getDisplay());
        self::assertSame(1, $snapshots);
    }

    /**
     * A group nobody has is a typo, and a typo used to be answered with an
     * empty listing and exit 0 — the same answer as "this group exists and is
     * empty", which no group is. The failure names the groups that do exist,
     * because the reader who typed it needs the list, not the refusal.
     *
     * The command has no machine format and no catch-ladder of its own: it
     * throws the refusal carrier and
     * leaves it to `Application`'s ladder to turn into exit code 3, so under
     * `CommandTester` — which runs `Command::run()` directly, with nothing
     * above it to catch — the carrier flies out of `execute()` rather than
     * being reported as a status code.
     */
    #[Test]
    public function itFailsOnAGroupNoProducerHas(): void
    {
        $rule = $this->createRuleMock('complexity.ccn', 'Cyclomatic complexity');
        $other = $this->createRuleMock('size.class-count', 'Class count');

        $tester = new CommandTester($this->createCommand([$rule, $other]));

        try {
            $tester->execute(['--group' => 'complexty']);
            self::fail('Expected a ConfigurationRefusal to be thrown.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertStringContainsString('No rule group "complexty"', $refusal->summary());
            self::assertStringContainsString('Groups: complexity, size', $refusal->summary());
        }
    }

    /**
     * The comparison stays exact: `--group` reads the very value the heading is
     * printed from, so a case-folded match here would make the option answer a
     * question the listing does not.
     */
    #[Test]
    public function itFailsOnAGroupThatDiffersOnlyInCase(): void
    {
        $rule = $this->createRuleMock('complexity.ccn', 'Cyclomatic complexity');

        $tester = new CommandTester($this->createCommand([$rule]));

        try {
            $tester->execute(['--group' => 'Complexity']);
            self::fail('Expected a ConfigurationRefusal to be thrown.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertStringContainsString('No rule group "Complexity"', $refusal->summary());
        }
    }

    #[Test]
    public function itListsRulesUnderGroupHeaders(): void
    {
        $ruleA = $this->createRuleMock('complexity.ccn', 'Cyclomatic complexity');
        $ruleB = $this->createRuleMock('size.class-count', 'Class count');

        $tester = new CommandTester($this->createCommand([$ruleA, $ruleB]));
        $tester->execute([]);

        $display = $tester->getDisplay();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('2 rules available', $display);
        self::assertStringContainsString('Complexity', $display);
        self::assertStringContainsString('complexity.ccn', $display);
        self::assertStringContainsString('Cyclomatic complexity', $display);
        self::assertStringContainsString('Size', $display);
        self::assertStringContainsString('size.class-count', $display);
    }

    #[Test]
    public function itPrintsTheDocsPointerInsideTheUsageBlock(): void
    {
        $rule = $this->createRuleMock('complexity.ccn', 'Cyclomatic complexity');

        $tester = new CommandTester($this->createCommand([$rule]));
        $tester->execute([]);

        $display = $tester->getDisplay();
        self::assertStringContainsString('Usage:', $display);
        self::assertStringContainsString('Docs: ' . ProductIdentity::docsUrl(), $display);
    }

    #[Test]
    public function itAdvertisesTheDocsAddressInItsHelp(): void
    {
        $command = $this->createCommand([]);

        self::assertStringContainsString('Docs: ' . ProductIdentity::llmsTxtUrl(), $command->getHelp());
    }

    #[Test]
    public function itFiltersRulesByGroup(): void
    {
        $ruleA = $this->createRuleMock('complexity.ccn', 'Cyclomatic complexity');
        $ruleB = $this->createRuleMock('size.class-count', 'Class count');

        $tester = new CommandTester($this->createCommand([$ruleA, $ruleB]));
        $tester->execute(['--group' => 'complexity']);

        $display = $tester->getDisplay();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('1 rules available', $display);
        self::assertStringContainsString('complexity.ccn', $display);
        self::assertStringNotContainsString('size.class-count', $display);
    }

    #[Test]
    public function itDisplaysCliAliases(): void
    {
        $rule = $this->createCyclomaticRuleWithAlias();

        $tester = new CommandTester($this->createCommand([$rule]));
        $tester->execute([]);

        $display = $tester->getDisplay();

        self::assertStringContainsString('--cyclomatic-warning', $display);
        self::assertStringContainsString('complexity.ccn:warning_threshold', $display);
    }

    #[Test]
    public function itDisplaysTheLayerViolationSeverityAlias(): void
    {
        $options = new LayerViolationOptions();
        $rule = new LayerViolationRule(
            $options,
            new LayerEvidenceCollector(static fn() => $options, static fn() => new UnassignedClassOptions(), static fn() => new LayerDeclarationOptions(), new ArchitecturePolicy(), static fn() => new InternalAccessOptions(enabled: false), static fn() => new \Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleOptions(enabled: false)),
        );

        $tester = new CommandTester($this->createCommand([$rule]));
        $tester->execute([]);

        $display = $tester->getDisplay();

        self::assertStringContainsString('--layer-violation-severity', $display);
        self::assertStringContainsString('architecture.layer-violation:severity', $display);

        // The three per-diagnostic severity aliases are gone with their
        // options: those channels report a configuration error, so there is
        // no severity left for a CLI flag to set.
        self::assertStringNotContainsString('--layer-violation-unreachable-layer-severity', $display);
        self::assertStringNotContainsString('--layer-violation-potential-shadow-severity', $display);
        self::assertStringNotContainsString('--layer-violation-empty-template-severity', $display);
    }

    #[Test]
    public function itDisplaysUsageHints(): void
    {
        $rule = $this->createRuleMock('complexity.ccn', 'Cyclomatic complexity');

        $tester = new CommandTester($this->createCommand([$rule]));
        $tester->execute([]);

        $display = $tester->getDisplay();

        self::assertStringContainsString('--disable-rule', $display);
        self::assertStringContainsString('--rule-opt', $display);
    }

    /**
     * The listing is where a reader looks a rule up, so it is where the
     * declared "this channel judges that metric" pair has to be readable: the
     * report prints channel codes and the metric catalog prints metric keys,
     * and nothing between them used to say which belonged to which.
     */
    #[Test]
    public function itPrintsTheMetricsAChannelDeclaresItJudges(): void
    {
        $rule = $this->createRuleMock('complexity.ccn', 'Cyclomatic complexity');

        $tester = new CommandTester($this->createCommand(
            [$rule],
            ['complexity.ccn' => ['complexity.ccn' => ['complexity.ccn', 'complexity.ccn.max']]],
        ));
        $tester->execute([], ['decorated' => false]);

        self::assertStringContainsString(
            'complexity.ccn judges complexity.ccn, complexity.ccn.max',
            $tester->getDisplay(),
        );
    }

    /**
     * Thirty of the fifty-two declared channels judge no catalog metric —
     * `architecture.circular-dependency` reports a cycle's member count, and
     * `coupling.class-rank` stays an occurrence by ADR 0017 — so the listing
     * must stay silent about them rather than invent a metric from the
     * channel's own spelling.
     */
    #[Test]
    public function itSaysNothingAboutAChannelThatJudgesNoMetric(): void
    {
        $rule = $this->createRuleMock('architecture.circular-dependency', 'Circular dependencies');

        // The channel is declared and produced; what it has no answer for is
        // the catalog metric. An earlier version of this case registered no
        // channel at all, so the silence it asserted came from a rule that
        // produced nothing, not from a channel that judges nothing.
        $tester = new CommandTester($this->createCommand(
            [$rule],
            ['architecture.circular-dependency' => ['architecture.circular-dependency' => []]],
        ));
        $tester->execute([], ['decorated' => false]);

        self::assertStringContainsString('architecture.circular-dependency', $tester->getDisplay());
        self::assertStringNotContainsString('judges', $tester->getDisplay());
    }

    private function createRuleMock(string $name, string $description): RuleMetadata
    {
        return new RuleMetadata($name, StubRuleOptions::class, $description, [], true);
    }

    /**
     * `StubRuleOptions` accepts nothing, which is the one shape the live
     * population has no example of: every registered rule accepts at least
     * `enabled` or a threshold. The branch still has to be right, because a
     * blank `options:` line reads as "this rule takes no options" while
     * meaning "nobody asked".
     */
    #[Test]
    public function itPrintsNoOptionsLineForARuleWhoseDeclarationAcceptsNothing(): void
    {
        $tester = new CommandTester($this->createCommand([new FixtureRuleWithCyclomaticAlias()]));
        $tester->execute([]);

        self::assertStringNotContainsString('options: ', $tester->getDisplay());
    }

    /**
     * The three framework keys are legal under every rule and declared by none,
     * so naming them per rule would add four lines to fifty-four bodies. They
     * are not in the footer because they are universal, though: `enabled` is
     * nearly universal and stays inline, because `architecture.unassigned-class`
     * does not accept it and a footer would lie about that one rule.
     */
    #[Test]
    public function itNamesTheFrameworkKeysOnceInTheFooterRatherThanInEveryRuleBody(): void
    {
        // Two rules, because on one the two implementations this test tells
        // apart — a footer, and a footer repeated in every body — both print
        // the sentence exactly once.
        $tester = new CommandTester($this->createCommand([
            new FixtureRuleWithCyclomaticAlias(),
            $this->createRuleMock('size.class-count', 'Class count'),
        ]));
        $tester->execute([]);

        $display = $tester->getDisplay();

        self::assertStringContainsString(
            'Every rule also takes: ' . implode(', ', FrameworkOptionKeys::all()),
            $display,
        );
        self::assertSame(1, substr_count($display, 'Every rule also takes:'));
    }

    /**
     * The alias fixture targets `warning_threshold`, which the stub declaration
     * does not accept. Restating it in canonical kebab would invent a spelling
     * for a key nothing has, so the authored one is printed unchanged — the
     * listing is not where a dangling alias is discovered.
     */
    #[Test]
    public function itLeavesAnAliasTargetNothingAcceptsInTheSpellingItsAuthorGave(): void
    {
        $tester = new CommandTester($this->createCommand([new FixtureRuleWithCyclomaticAlias()]));
        $tester->execute([]);

        self::assertStringContainsString('warning_threshold=...', $tester->getDisplay());
    }

    /**
     * A rule absent from `$judged` produces no channel at all; a channel
     * mapped to an empty list is declared, produced, and judges no metric.
     *
     * @param list<RuleInterface|RuleMetadata> $rules
     * @param list<ComputedMetricDefinition> $definitions
     * @param array<string, array<string, list<string>>> $judged rule name => channel code => judged metric keys
     * @param list<string> $only
     * @param list<string> $disabled
     */
    private function createCommand(array $rules, array $judged = [], array $only = [], array $disabled = [], array $definitions = [], ?Closure $snapshotObserved = null): RulesCommand
    {
        $metadata = array_map(
            static fn(RuleInterface|RuleMetadata $rule): RuleMetadata => $rule instanceof RuleMetadata ? $rule : new RuleMetadata(
                name: $rule->getName(),
                optionsClass: StubRuleOptions::class,
                description: $rule::getDescription(),
                aliases: CliAliasReader::read($rule::class),
                active: true,
            ),
            $rules,
        );
        $execution = self::createStub(RuleExecutionInterface::class);
        $execution->method('allRules')->willReturn($metadata);

        $channelsByRule = [];
        $declarationByCode = [];
        foreach ($judged as $ruleName => $byChannel) {
            foreach ($byChannel as $code => $metricKeys) {
                $channelsByRule[$ruleName][] = $code;
                $declarationByCode[$code] = $metricKeys === []
                    ? ChannelDeclaration::occurrence(SymbolLevel::Class_)
                    : ChannelDeclaration::judging(
                        WorseDirection::Higher,
                        JudgedMetrics::of(...$metricKeys),
                        SymbolLevel::Class_,
                    );
            }
        }

        $metricReach = self::createStub(MetricReachCatalogInterface::class);
        $metricReach->method('metricReach')->willThrowException(new LogicException('This fixture does not query measured-metric reach.'));
        $computedReach = self::createStub(ComputedMetricReachInterface::class);
        $computedReach->method('reachAt')->willThrowException(new LogicException('This fixture does not query computed-metric reach.'));

        $channels = new \Qualimetrix\Infrastructure\Rule\ChannelUniverse(
            $declarationByCode,
            $channelsByRule,
            array_fill_keys(array_column($metadata, 'name'), false),
            new ResolvedComputedMetricDefinitions([]),
            $metricReach,
            $computedReach,
        );
        $schema = new \Qualimetrix\Analysis\Configuration\Document\DocumentSchema([
            new \Qualimetrix\Analysis\Finding\RuleConfiguration\RulesSection($execution, 'rules'),
            new \Qualimetrix\Analysis\Finding\RuleConfiguration\RulesSection($execution, 'only_rules'),
            new \Qualimetrix\Analysis\Finding\RuleConfiguration\RulesSection($execution, 'disabled_rules'),
        ]);
        $resolved = \Qualimetrix\Analysis\Configuration\Document\DocumentComposer::compose($schema, [new \Qualimetrix\Analysis\Configuration\Document\AuthoredLayer(
            \Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin::of(\Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource::ConfigFile, '/project/qmx.yaml'),
            \Qualimetrix\Analysis\Configuration\Document\AuthoredNode::fromPlain(['only_rules' => $only, 'disabled_rules' => $disabled]),
        )]);
        $pipeline = self::createStub(ConfigurationPipelineInterface::class);
        $pipeline->method('resolve')->willReturn(new ConfigurationDocument([], AbsolutePath::fromString('/project'), $resolved));

        $computedMetrics = self::createStub(ComputedMetricConfiguratorInterface::class);
        $computedMetrics->method('resolve')->willReturn(new ResolvedComputedMetricDefinitions($definitions));

        $snapshots = $channels;
        if ($snapshotObserved !== null) {
            $snapshots = self::createStub(RuleChannelSnapshotFactoryInterface::class);
            $snapshots->method('snapshot')->willReturnCallback(static function ($definitions) use ($channels, $snapshotObserved) {
                $snapshotObserved();
                return $channels->snapshot($definitions);
            });
        }

        return new RulesCommand(
            $execution,
            $snapshots,
            \Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture::resolver(),
            new RuleListingPresenter(),
            new ConfigurationInputAdapter(new RuleOptionDocumentForms(), $pipeline, new ErrorStream(), $execution),
            $computedMetrics,
        );
    }

    private function createCyclomaticRuleWithAlias(): RuleInterface
    {
        return new FixtureRuleWithCyclomaticAlias();
    }
}

/**
 * Minimal RuleOptionsInterface stub for testing.
 *
 * @internal
 */
final readonly class StubRuleOptions implements RuleOptionsInterface
{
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
 */
#[\Qualimetrix\Analysis\Finding\Contract\Rule\Attribute\CliAlias('cyclomatic-warning', 'warning_threshold')]
final class FixtureRuleWithCyclomaticAlias implements RuleInterface
{
    public function getName(): string
    {
        return 'complexity.ccn';
    }

    public static function getDescription(): string
    {
        return 'Cyclomatic complexity';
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

    public function analyze(\Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext $context): array
    {
        return [];
    }

    public static function getOptionsClass(): string
    {
        return StubRuleOptions::class;
    }
}
