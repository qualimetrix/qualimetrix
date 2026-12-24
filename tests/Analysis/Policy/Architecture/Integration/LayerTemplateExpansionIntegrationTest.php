<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitecturePolicyConfiguratorInterface;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationValidator;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;

/**
 * End-to-end test for Phase 2 direction 2 (template layers). Loads a YAML
 * config carrying a {@code domain-&#123;module&#125;} template through the
 * real {@see ArchitectureConfigurationFactory}, runs the real
 * {@see AnalysisPipelineInterface} against a module-structured fixture, and
 * asserts the expansion behaviour:
 *
 * - Concrete layers materialise for each observed module ({@code Audit},
 *   {@code Order}, {@code Reports}) — three classes in three modules
 *   produce three concrete layers.
 * - An empty (typo'd) template emits one {@code architecture.empty-template}
 *   warning.
 * - Layer-violation messages reference the expanded names, not the template.
 * - Setting the {@code max_expanded_layers} ceiling below the observed-tuple
 *   count produces an actionable runtime error.
 */
#[Group('integration')]
final class LayerTemplateExpansionIntegrationTest extends TestCase
{
    private const string FIXTURE_PATH = __DIR__ . '/../Fixtures/TemplateSample';

    #[Test]
    public function itProducesOneConcreteLayerPerObservedModule(): void
    {
        $config = self::baseTemplateConfig();

        $analysis = $this->runPipelineWithConfig($config);

        $emptyTemplates = $this->filterByRule($analysis->findings(), LayerDeclarationValidator::EMPTY_TEMPLATE_DIAGNOSTIC_NAME);
        self::assertSame([], $emptyTemplates, 'A non-typo template should expand and not raise empty-template.');

        // Customer depends on Logger (shared) — under allow rules
        // `domain-Order -> shared` this is permitted; ensure no layer-violation
        // fires for the expanded layer pair.
        $allowedEdges = $this->filterByRule($analysis->findings(), LayerViolationRule::NAME);
        self::assertSame([], $allowedEdges, 'Allowed edge under expanded names must not produce violations.');
    }

    #[Test]
    public function itFiresAConfigurationErrorForAnEmptyTemplate(): void
    {
        $config = self::baseTemplateConfig();
        $config['layers'][] = [
            'name' => 'noop-{module}',
            // Intentional typo: `Mdule` doesn't exist in the fixture.
            'patterns' => ['Fixtures\\TemplateSample\\Mdule\\{module}\\Domain\\**'],
        ];

        $analysis = $this->runPipelineWithConfig($config);

        $emptyTemplates = $this->filterByRule($analysis->findings(), LayerDeclarationValidator::EMPTY_TEMPLATE_DIAGNOSTIC_NAME);
        self::assertCount(1, $emptyTemplates, 'A typo template must emit exactly one empty-template diagnostic.');
        self::assertSame(Severity::Error, $emptyTemplates[0]->severity);
        self::assertStringContainsString('noop-{module}', $emptyTemplates[0]->message);
    }

    #[Test]
    public function itNamesTheEarlierLayerThatLeftATemplateEmpty(): void
    {
        $config = self::baseTemplateConfig();
        $config['layers'] = [
            ['name' => 'broad', 'patterns' => ['Fixtures\\TemplateSample\\Module\\**']],
            ...$config['layers'],
            ['name' => 'own-{module}', 'patterns' => ['Fixtures\\TemplateSample\\Module\\{module}\\**'], 'exclude' => ['patterns' => ['Fixtures\\**']]],
        ];

        $findings = $this->runPipelineWithConfig($config)->findings();

        $emptyTemplates = $this->filterByRule($findings, LayerDeclarationValidator::EMPTY_TEMPLATE_DIAGNOSTIC_NAME);
        self::assertCount(2, $emptyTemplates);
        self::assertStringContainsString('earlier layers own the classes it matches: "broad" took 4 (Fixtures\\TemplateSample\\Module\\', $emptyTemplates[0]->message);
        self::assertStringContainsString('before those layers', (string) $emptyTemplates[0]->recommendation);
        self::assertStringContainsString('its own "exclude" removed every class', $emptyTemplates[1]->message);
        self::assertSame([], $this->filterByRule($findings, LayerDeclarationValidator::UNREACHABLE_LAYER_DIAGNOSTIC_NAME));
        self::assertSame([], $this->filterByRule($findings, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME));
    }

    /**
     * Accepted cost of the rule: absorbing two contexts of three looks like an
     * intended shared layer, so nothing fires until none is left. The trace is
     * `absorbedBindings` in `snapshot:views:explain`.
     */
    #[Test]
    public function itStaysSilentWhileATemplateKeepsAnyInstance(): void
    {
        $config = self::baseTemplateConfig();
        $config['layers'] = [
            ['name' => 'broad', 'patterns' => ['Fixtures\\TemplateSample\\Module\\Audit\\**', 'Fixtures\\TemplateSample\\Module\\Reports\\**']],
            ...$config['layers'],
        ];

        $findings = $this->runPipelineWithConfig($config)->findings();

        foreach ([
            LayerDeclarationValidator::EMPTY_TEMPLATE_DIAGNOSTIC_NAME,
            LayerDeclarationValidator::UNREACHABLE_LAYER_DIAGNOSTIC_NAME,
            LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME,
        ] as $channel) {
            self::assertSame([], $this->filterByRule($findings, $channel));
        }
    }

    /** One context gets the extra permission; the others keep the template's. */
    #[Test]
    public function itAppliesAPermissionToTheNamedInstanceOnly(): void
    {
        $config = self::baseTemplateConfig();
        foreach (['Order' => 0, 'Audit' => 1] as $module => $violations) {
            $config['allow'] = ['domain-{module}' => [], 'domain-' . $module => ['shared']];
            $findings = $this->runPipelineWithConfig($config)->findings();

            self::assertCount($violations, $this->filterByRule($findings, LayerViolationRule::NAME));
            self::assertSame([], $this->filterByRule($findings, LayerDeclarationValidator::EMPTY_TEMPLATE_DIAGNOSTIC_NAME));
        }
    }

    #[Test]
    public function itReportsANamedInstanceTheRunDidNotProduce(): void
    {
        $config = self::baseTemplateConfig();
        $config['layers'] = [
            ['name' => 'reports', 'patterns' => ['Fixtures\\TemplateSample\\Module\\Reports\\**']],
            ...$config['layers'],
            ['name' => 'noop-{module}', 'patterns' => ['Fixtures\\TemplateSample\\Mdule\\{module}\\**']],
        ];
        $config['allow'] = [
            'domain-Order' => ['shared'],
            'domain-Odrer' => ['shared'],
            'domain-Reports' => ['shared'],
            'domain-Unrelated' => null,
            'noop-Order' => ['shared'],
        ];
        $config['forbid_reach'] = [
            ['name' => 'typo', 'from' => 'shared', 'to' => 'domain-Odrer', 'via' => 'any'],
            ['name' => 'far', 'from' => 'shared', 'to' => 'domain-SomethingElseEntirely', 'via' => 'any'],
        ];

        $findings = $this->filterByRule($this->runPipelineWithConfig($config)->findings(), LayerDeclarationValidator::EMPTY_TEMPLATE_DIAGNOSTIC_NAME);
        $messages = array_map(static fn(Finding $finding): string => $finding->message, $findings);

        self::assertCount(4, $messages, 'The empty template speaks for its own instances: ' . implode("\n", $messages));
        self::assertStringContainsString('Template layer "noop-{module}"', $messages[0]);
        self::assertSame('"architecture.allow" and "architecture.forbid_reach" name layer "domain-Odrer", but the run produced no such instance of "domain-{module}" (did you mean "domain-Order"?).', $messages[1]);
        self::assertStringContainsString('"domain-Reports", but the run produced no such instance of "domain-{module}". Earlier layers own its classes: "reports" took 1 (', $messages[2]);
        self::assertSame('"architecture.forbid_reach" names layer "domain-SomethingElseEntirely", but the run produced no such instance of "domain-{module}".', $messages[3]);
        self::assertStringContainsString('"domain-{module}"', (string) $findings[3]->recommendation);
    }

    /** Correcting a name the template would accept is no cure for its own exclusion. */
    #[Test]
    public function itNamesTheTemplatesOwnExcludeForAMissingInstance(): void
    {
        $config = self::baseTemplateConfig();
        $config['layers'][1]['exclude'] = ['patterns' => ['Fixtures\\TemplateSample\\Module\\Audit\\**']];
        $config['allow'] = ['domain-Audit' => ['shared'], 'domain-Order' => ['shared']];

        $findings = $this->filterByRule($this->runPipelineWithConfig($config)->findings(), LayerDeclarationValidator::EMPTY_TEMPLATE_DIAGNOSTIC_NAME);

        self::assertCount(1, $findings);
        self::assertStringEndsWith('of "domain-{module}". The template\'s own "exclude" removed every class it would hold.', $findings[0]->message);
        self::assertStringNotContainsString('Correct the name', (string) $findings[0]->recommendation);
    }

    #[Test]
    public function itFailsFastWhenTheCeilingIsBelowTheObservedCount(): void
    {
        $config = self::baseTemplateConfig();
        // Fixture has 3 modules — ceiling = 1 must blow up.
        $config['max_expanded_layers'] = 1;

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('architecture.max_expanded_layers ceiling of 1');

        $this->runPipelineWithConfig($config);
    }

    #[Test]
    public function itCountsOnlyPopulatedTemplatesTowardTheCeilingInAMixedConfig(): void
    {
        // Mix three signal sources: a static layer ("shared"), a populated
        // template (`domain-{module}` → 3 layers), an empty template
        // (`noop-{module}` → 0 layers, emits a diagnostic). The ceiling is
        // documented as counting "cumulative template-produced layers" —
        // static layers and empty-template sentinels are EXCLUDED. This test
        // pins that interpretation: ceiling=3 (= populated count) must pass
        // even though the overall layer roster is larger; ceiling=2 (= one
        // below the populated count) must fail-fast.
        $config = self::baseTemplateConfig();
        $config['layers'][] = [
            'name' => 'noop-{module}',
            // Intentional typo: `Mdule` doesn't exist in the fixture.
            'patterns' => ['Fixtures\\TemplateSample\\Mdule\\{module}\\Domain\\**'],
        ];

        // Ceiling = 2 is one below the 3-tuple expansion: fail-fast on the
        // populated template, regardless of how many empty templates or
        // static layers exist alongside.
        $configTight = $config;
        $configTight['max_expanded_layers'] = 2;

        $caught = null;
        try {
            $this->runPipelineWithConfig($configTight);
        } catch (ConfigurationRefusal $exception) {
            $caught = $exception;
        }
        self::assertNotNull(
            $caught,
            'Mixed config: ceiling = 2 with a 3-tuple populated template must fail-fast.',
        );
        self::assertStringContainsString('ceiling of 2', $caught->getMessage());
        self::assertStringContainsString(
            'domain-{module}',
            $caught->getMessage(),
            'The exception must name the offending template, not the empty sibling.',
        );

        // Ceiling = 3 fits the populated count exactly: expansion succeeds
        // even though the overall roster (1 static + 3 expanded + 1 empty
        // sentinel) is larger. The empty-template diagnostic must still fire.
        $configFits = $config;
        $configFits['max_expanded_layers'] = 3;

        $analysis = $this->runPipelineWithConfig($configFits);

        $emptyTemplates = $this->filterByRule($analysis->findings(), LayerDeclarationValidator::EMPTY_TEMPLATE_DIAGNOSTIC_NAME);
        self::assertCount(
            1,
            $emptyTemplates,
            'Empty template diagnostic must still surface alongside successful expansion.',
        );
        self::assertStringContainsString('noop-{module}', $emptyTemplates[0]->message);
    }

    #[Test]
    public function itNamesTheExpandedLayerInADisallowedEdgeMessage(): void
    {
        $config = self::baseTemplateConfig();
        // Disallow `shared` from `domain-Order` by removing it from allow.
        $config['allow'] = [
            'domain-{module}' => [],
            'shared' => [],
        ];

        $analysis = $this->runPipelineWithConfig($config);

        $layerViolations = $this->filterByRule($analysis->findings(), LayerViolationRule::NAME);
        self::assertNotEmpty($layerViolations, 'Expected the Customer -> Logger edge to violate the empty allow list.');

        $messages = array_map(static fn(Finding $v): string => $v->message, $layerViolations);
        $orderFindings = array_filter(
            $messages,
            static fn(string $m): bool => str_contains($m, 'domain-Order'),
        );
        self::assertNotEmpty(
            $orderFindings,
            'Violation messages must reference the expanded layer name "domain-Order" (concrete), not the template "domain-{module}".',
        );
    }

    /**
     * @param array<string, mixed> $configArray
     */
    private function runPipelineWithConfig(array $configArray): \Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult
    {
        $root = AbsolutePath::fromString(self::FIXTURE_PATH);
        $fixture = PreparedAnalysis::start($root, [$root], ['architecture' => $configArray, 'include_generated' => true]);
        $container = $fixture->container();

        $holder = $container->get(ArchitecturePolicyConfiguratorInterface::class);
        self::assertInstanceOf(ArchitecturePolicy::class, $holder);

        $pipeline = $container->get(AnalysisPipelineInterface::class);
        self::assertInstanceOf(AnalysisPipelineInterface::class, $pipeline);

        try {
            return $pipeline->analyze($fixture->prepared()->runConfiguration);
        } finally {
            $fixture->close();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function baseTemplateConfig(): array
    {
        return [
            'layers' => [
                [
                    'name' => 'shared',
                    'patterns' => ['Fixtures\\TemplateSample\\Shared\\**'],
                ],
                [
                    'name' => 'domain-{module}',
                    'patterns' => ['Fixtures\\TemplateSample\\Module\\{module}\\Domain\\**'],
                ],
            ],
            'allow' => [
                // Step D ships expansion but not capture-aware allow-list
                // resolution (that's Step E). For Step D the allow-list
                // works with concrete expanded names. The wildcard glob
                // 'domain-*' lets every concrete domain layer depend on
                // 'shared' without listing each module by hand.
                'domain-*' => ['shared'],
                'shared' => [],
            ],
            'coverage' => 'ignore',
        ];
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    private function filterByRule(array $findings, string $ruleName): array
    {
        return array_values(array_filter(
            $findings,
            static fn(Finding $v): bool => $v->ruleName === $ruleName,
        ));
    }
}
