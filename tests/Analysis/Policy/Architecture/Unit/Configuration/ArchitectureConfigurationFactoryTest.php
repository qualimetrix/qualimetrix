<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Configuration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureFactoryResult;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureConfigurationWarning;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

/**
 * Orchestration-level coverage for the factory, complementing focused validator
 * cases such as {@see \Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Configuration\LayersValidatorTest}.
 *
 * Cases retained here verify that:
 * - The factory composes its validation pipeline in the expected order.
 * - Top-level structural validation (`architecture:` key shape) is enforced.
 * - The result object carries both the {@see ViewDefinition} and
 *   its non-fatal warning values.
 */
#[CoversClass(ArchitectureConfigurationFactory::class)]
#[CoversClass(ViewDefinition::class)]
#[CoversClass(ArchitectureFactoryResult::class)]
#[CoversClass(ArchitectureConfigurationWarning::class)]
final class ArchitectureConfigurationFactoryTest extends TestCase
{
    private const array LETTERS = [
        ['name' => 'a', 'patterns' => ['App\A']],
        ['name' => 'b', 'patterns' => ['App\B']],
        ['name' => 'c', 'patterns' => ['App\C']],
    ];

    private const array A_BACK = ['target' => 'a', 'allow_cycle' => true];

    private const array TEMPLATES = [
        ['name' => 'fields', 'patterns' => ['App\Fields\**']],
        ['name' => '{bc}-admin', 'patterns' => ['App\{bc}\Admin\**']],
        ['name' => '{bc}-import-admin', 'patterns' => ['App\{bc}\Import\Admin\**']],
    ];

    private ArchitectureConfigurationFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new ArchitectureConfigurationFactory();
    }

    // -------------------------------------------------------------------------
    // Happy-path orchestration
    // -------------------------------------------------------------------------

    #[Test]
    public function itProducesAnEmptyConfigurationForEmptyInput(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::file([]));

        self::assertSame([], $result->views->all());
        self::assertSame([], $result->warnings);
    }

    #[Test]
    public function itReturnsAResultWithConfigurationAndNoWarningsForValidInput(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'controller', 'patterns' => ['App\\Controller']],
            ],
        ]));

        self::assertFalse($result->views->get('default')->isEmpty());
        self::assertSame(['controller'], $result->views->get('default')->registry()->layerNames());
        self::assertSame([], $result->warnings);
    }

    #[Test]
    public function itCarriesTheFileThatWroteTheLayersAsTheirWriters(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'controller', 'patterns' => ['App\\Controller']]],
        ]));

        self::assertSame(' Written by configuration file "/project/qmx.yaml".', $result->views->get('default')->layerWritersSentence());
    }

    #[Test]
    public function itNamesOnlyTheLayerThatReplacedTheListAsItsWriter(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::stacked(
            ['layers' => [['name' => 'old', 'patterns' => ['App\\Old']]]],
            ['layers' => [['name' => 'controller', 'patterns' => ['App\\Controller']]]],
        ));

        self::assertSame(['controller'], $result->views->get('default')->registry()->layerNames());
        self::assertSame(' Written by configuration file "/project/qmx.yaml".', $result->views->get('default')->layerWritersSentence());
    }

    #[Test]
    public function itNamesTheLayerThatWroteTheListNotTheOneThatWroteOnlyAnotherKey(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::stacked(
            ['layers' => [['name' => 'controller', 'patterns' => ['App\\Controller']]]],
            ['coverage' => 'warn'],
        ));

        self::assertSame(' Written by preset "preset-0".', $result->views->get('default')->layerWritersSentence());
    }

    #[Test]
    public function itNamesNoWriterWhenNoLayerIsDeclared(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::file(['coverage' => 'ignore']));

        self::assertSame([], $result->views->all());
    }

    #[Test]
    public function itAssemblesLayersAllowAndCoverageIntoOneConfiguration(): void
    {
        // Exercises layers + allow + coverage in one shot.
        $result = $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'controller', 'patterns' => ['App\\Controller']],
                ['name' => 'service', 'patterns' => ['App\\Service']],
            ],
            'allow' => [
                'controller' => ['service'],
                'service' => [],
            ],
            'coverage' => 'warn',
        ]));

        $config = $result->views->get('default');
        self::assertSame(['controller', 'service'], $config->registry()->layerNames());
        self::assertSame(CoverageMode::Warn, $config->coverage());
        self::assertTrue($config->policy()->isAllowed('controller', 'service'));
        self::assertFalse($config->policy()->isAllowed('service', 'controller'));

        // Registry resolves classes correctly.
        $registry = $config->registry();
        self::assertSame('controller', $registry->resolveLayer(SymbolPath::forClass('App\\Controller', 'UserController')));
        self::assertSame('service', $registry->resolveLayer(SymbolPath::forClass('App\\Service', 'UserService')));

        self::assertSame([], $result->warnings);
    }

    #[Test]
    public function itReplacesTheLayersListWholesaleWithAnOverlay(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::stacked(
            ['layers' => [
                ['name' => 'a', 'patterns' => ['App\\A']],
                ['name' => 'b', 'patterns' => ['App\\B']],
            ]],
            ['layers' => [
                ['name' => 'c', 'patterns' => ['App\\C']],
            ]],
        ));

        self::assertSame(['c'], $result->views->get('default')->registry()->layerNames());
    }

    #[Test]
    public function itKeepsTheLayersListWhenAnOverlayOmitsIt(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::stacked(
            ['layers' => [
                ['name' => 'controller', 'patterns' => ['App\\Controller']],
            ]],
            ['coverage' => 'error'],
        ));

        self::assertSame(['controller'], $result->views->get('default')->registry()->layerNames());
        self::assertSame(CoverageMode::Error, $result->views->get('default')->coverage());
    }

    #[Test]
    public function itMergesAllowMapsFromMultipleContributionsBySource(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::stacked(
            [
                'layers' => $this->mergeRegressionLayers(),
                'allow' => ['controller' => ['service']],
            ],
            ['allow' => ['service' => ['repository']]],
        ));

        self::assertTrue($result->views->get('default')->policy()->isAllowed('controller', 'service'));
        self::assertTrue($result->views->get('default')->policy()->isAllowed('service', 'repository'));
    }

    #[Test]
    public function itOverridesTheCoverageScalarWithTheLastContribution(): void
    {
        // The layers ride along because a non-ignore coverage mode is refused
        // without them; what this test measures is which of the two scalars
        // survives the merge, and that is unchanged by their presence.
        $result = $this->factory->fromResolved(ArchitectureDocument::stacked(
            ['layers' => $this->mergeRegressionLayers(), 'coverage' => 'warn'],
            ['coverage' => 'error'],
        ));

        self::assertSame(CoverageMode::Error, $result->views->get('default')->coverage());
    }

    #[Test]
    public function itReplacesAnAllowListEntryInsteadOfMergingItsTargets(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::stacked(
            [
                'layers' => $this->mergeRegressionLayers(),
                'allow' => ['controller' => ['service', 'shared']],
            ],
            ['allow' => ['controller' => ['repository']]],
        ));

        self::assertTrue($result->views->get('default')->policy()->isAllowed('controller', 'repository'));
        self::assertFalse($result->views->get('default')->policy()->isAllowed('controller', 'service'));
        self::assertFalse($result->views->get('default')->policy()->isAllowed('controller', 'shared'));
    }

    #[Test]
    public function itKeepsPresetLayersWhileMergingAllowAndCoverageAcrossContributions(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::stacked(
            ['layers' => $this->mergeRegressionLayers(), 'coverage' => 'ignore'],
            ['allow' => ['controller' => ['service']], 'coverage' => 'warn'],
            ['allow' => ['service' => ['repository']], 'coverage' => 'error'],
        ));

        self::assertSame(['controller', 'service', 'repository', 'shared'], $result->views->get('default')->registry()->layerNames());
        self::assertTrue($result->views->get('default')->policy()->isAllowed('controller', 'service'));
        self::assertTrue($result->views->get('default')->policy()->isAllowed('service', 'repository'));
        self::assertSame(CoverageMode::Error, $result->views->get('default')->coverage());
    }

    #[Test]
    public function itRejectsAnExactSelfLoopBeforeAnalysis(): void
    {
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('directed cycle');
        $this->expectExceptionMessage('service -> service');

        $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'service', 'patterns' => ['App\\Service']],
            ],
            'allow' => [
                'service' => ['service'],
            ],
        ]));
    }

    #[Test]
    public function itRejectsAnExactTwoLayerCycleBeforeAnalysis(): void
    {
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('directed cycle');
        $this->expectExceptionMessage('controller -> service -> controller');

        $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'controller', 'patterns' => ['App\\Controller']],
                ['name' => 'service', 'patterns' => ['App\\Service']],
            ],
            'allow' => [
                'controller' => ['service'],
                'service' => ['controller'],
            ],
        ]));
    }

    #[Test]
    public function itRejectsAnExactTransitiveCycleBeforeAnalysis(): void
    {
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('directed cycle');
        $this->expectExceptionMessage('application -> domain -> persistence -> application');

        $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'application', 'patterns' => ['App\\Application']],
                ['name' => 'domain', 'patterns' => ['App\\Domain']],
                ['name' => 'persistence', 'patterns' => ['App\\Persistence']],
            ],
            'allow' => [
                'application' => ['domain'],
                'domain' => ['persistence'],
                'persistence' => ['application'],
            ],
        ]));
    }

    #[Test]
    public function itAcceptsAnExactDirectedAcyclicGraph(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'application', 'patterns' => ['App\\Application']],
                ['name' => 'domain', 'patterns' => ['App\\Domain']],
                ['name' => 'persistence', 'patterns' => ['App\\Persistence']],
            ],
            'allow' => [
                'application' => ['domain', 'persistence'],
                'domain' => ['persistence'],
                'persistence' => [],
            ],
        ]));

        self::assertTrue($result->views->get('default')->policy()->isAllowed('application', 'domain'));
        self::assertTrue($result->views->get('default')->policy()->isAllowed('domain', 'persistence'));
        self::assertFalse($result->views->get('default')->policy()->isAllowed('persistence', 'application'));
    }

    #[Test]
    public function itSurfacesAWildcardSelfAllowWarningFromTheFactory(): void
    {
        // End-to-end check that WildcardSelfAllowDetector is wired into the
        // factory pipeline after AllowValidator and before result assembly.
        $view = [
            'layers' => [
                ['name' => 'domain-orders', 'patterns' => ['App\\Domain\\Orders\\**']],
            ],
            'allow' => [
                'domain-*' => ['domain-*'],
            ],
        ];

        $shorthand = $this->factory->fromResolved(ArchitectureDocument::file($view));
        self::assertCount(1, $shorthand->warnings);
        self::assertStringStartsWith('architecture.allow: wildcard-self-allow', $shorthand->warnings[0]->message);

        $explicit = $this->factory->fromResolved(ArchitectureDocument::file(['views' => ['default' => $view, 'roles' => $view]]));
        self::assertCount(2, $explicit->warnings);
        self::assertStringStartsWith('architecture.views.default.allow: wildcard-self-allow', $explicit->warnings[0]->message);
        self::assertStringStartsWith('architecture.views.roles.allow: wildcard-self-allow', $explicit->warnings[1]->message);
    }

    /** @param array<string,mixed> $policy */
    #[Test]
    #[TestWith([['allow' => ['Billing-admin' => ['fields']]]])]
    #[TestWith([['allow' => ['fields' => ['Billing-admin', ['target' => 'Sales-admin', 'relations' => ['type_reference']]]]]])]
    #[TestWith([['allow' => ['Billing-admin' => null]]])]
    #[TestWith([['forbid_reach' => [['name' => 'ban', 'from' => 'fields', 'to' => 'Billing-admin', 'via' => 'any']]]])]
    #[TestWith([['forbid_reach' => [['name' => 'ban', 'from' => 'Billing-import-admin', 'to' => 'fields', 'via' => 'any']]]])]
    public function itAcceptsTheNameOfAPossibleTemplateInstance(array $policy): void
    {
        $views = $this->factory->fromResolved(ArchitectureDocument::stacked(['layers' => self::TEMPLATES], $policy))->views;

        self::assertCount(3, $views->get('default')->entries());
    }

    /** @param array<string,mixed> $policy */
    #[Test]
    #[TestWith([['allow' => ['Billing-admn' => ['fields']]], 'Unknown name "Billing-admn" under "architecture.allow"'])]
    #[TestWith([['allow' => ['Foo-Bar-admin' => ['fields']]], 'Unknown name "Foo-Bar-admin"'])]
    #[TestWith([['allow' => ['_Billing-admin' => ['fields']]], 'Unknown name "_Billing-admin"'])]
    #[TestWith([['allow' => ['-admin' => ['fields']]], 'Unknown name "-admin"'])]
    #[TestWith([['allow' => ['fields' => ['Billing-admn']]], "architecture.allow.fields[0]: unknown layer 'Billing-admn'"])]
    #[TestWith([['forbid_reach' => [['name' => 'ban', 'from' => 'fields', 'to' => 'Billing-admn', 'via' => 'any']]], 'unknown layer "Billing-admn"'])]
    #[TestWith([['allow' => ['Billing-admin' => ['{bc}-import-admin']]], 'is an exact layer name and declares no capture variables'])]
    #[TestWith([['allow' => ['Billing-admin' => ['fields'], 'fields' => ['Billing-admin']]], 'directed cycle detected'])]
    public function itRefusesANameNoTemplateCouldProduce(array $policy, string $message): void
    {
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage($message);

        $this->factory->fromResolved(ArchitectureDocument::stacked(['layers' => self::TEMPLATES], $policy));
    }

    /** @param array<string,mixed> $allow */
    #[Test]
    #[TestWith([['a' => ['b'], 'b' => [self::A_BACK]], true], 'a pair')]
    #[TestWith([['a' => ['b'], 'b' => [['target' => 'a', 'allowCycle' => true]]], true], 'camel case')]
    #[TestWith([['a' => ['b'], 'b' => [['target' => 'a', 'allow-cycle' => true]]], true], 'kebab case')]
    #[TestWith([['a' => ['b'], 'b' => ['c'], 'c' => [self::A_BACK]], true], 'one edge of a triangle')]
    #[TestWith([['a' => ['b'], 'b' => [self::A_BACK + ['relations' => ['new']], self::A_BACK + ['relations' => ['extends']]]], true], 'two marked relations of one target')]
    #[TestWith([['a*' => ['b*'], 'b' => [self::A_BACK, 'c']], false], 'a return path through a pattern')]
    #[TestWith([['a' => [['target' => 'b', 'relations' => ['new']]], 'b' => [self::A_BACK + ['relations' => ['extends']]]], true], 'disjoint relations')]
    public function itAcceptsAMarkedReturnDirection(array $allow, bool $proven): void
    {
        $policy = $this->factory->fromResolved(ArchitectureDocument::file(['layers' => self::LETTERS, 'allow' => $allow]))->views->get('default')->policy();

        self::assertSame($proven, $policy->provenAcyclic);
        self::assertTrue($policy->isAllowed('a', 'b'));
    }

    /** @param array<string,mixed> $view */
    #[Test]
    #[TestWith([['allow' => ['a' => ['b', 'c'], 'b' => [self::A_BACK], 'c' => ['a']]], 'directed cycle detected in exact declared layer graph: a -> c -> a. Module dependencies must form a DAG; remove at least one allow edge from this cycle, or mark an intended return direction with "allow_cycle: true" on its target. Another cycle can be reported'], 'a second cycle')]
    #[TestWith([['allow' => ['a' => [self::A_BACK]]], 'a -> a. Module dependencies must form a DAG; remove at least one allow edge from this cycle. Another'], 'a layer and itself')]
    #[TestWith([['allow' => ['a' => ['b'], 'b' => [self::A_BACK, 'a']]], 'architecture.allow.b[1]: "a" is listed both with and without "allow_cycle: true"'], 'an unmarked entry after')]
    #[TestWith([['allow' => ['a' => ['b'], 'b' => [['target' => 'a', 'relations' => ['new']], self::A_BACK]]], 'architecture.allow.b[1]: "a" is listed both'], 'an unmarked entry before')]
    #[TestWith([['allow' => ['a' => ['b'], 'b' => [['target' => 'a*', 'allow_cycle' => true]]]], 'architecture.allow.b[0]: "allow_cycle" marks one direction between two layers, but "b -> a*" is a pattern'], 'a pattern target')]
    #[TestWith([['allow' => ['a' => ['b'], 'b*' => [self::A_BACK]]], '"b* -> a" is a pattern'], 'a pattern source')]
    #[TestWith([['allow' => ['a' => ['b'], 'b' => [['target' => 'a', 'allow_cycle' => 'yes']]]], "'allow_cycle' must be a boolean, got string"], 'not a boolean')]
    #[TestWith([['allow' => ['a' => ['b'], 'b' => ['c', ['target' => 'c', 'allow_cycle' => false]], 'c' => [['target' => 'b', 'allow_cycle' => true], self::A_BACK, 'missing']]], "unknown layer 'missing'"], 'an unknown name beside marks')]
    #[TestWith([['allow' => ['b' => [self::A_BACK]]], 'architecture.allow: "b -> a" is marked "allow_cycle: true", but no unmarked permission leads back from "a" to "b"'], 'no way back')]
    #[TestWith([['allow' => ['a' => [['target' => 'b', 'allow_cycle' => true]], 'b' => [self::A_BACK]]], '"a -> b" is marked "allow_cycle: true", but no unmarked'], 'both sides of a pair')]
    #[TestWith([['allow' => ['a' => ['b'], 'b' => [['target' => 'c', 'allow_cycle' => true]], 'c' => [self::A_BACK]]], '"b -> c" is marked'], 'two marks in one cycle')]
    #[TestWith([['allow' => ['c*' => ['b*'], 'b' => [self::A_BACK]]], '"b -> a" is marked'], 'a pattern that leads elsewhere')]
    #[TestWith([['views' => ['open' => ['acyclic' => false, 'layers' => self::LETTERS, 'allow' => ['a' => ['b'], 'b' => [self::A_BACK]]]]], 'architecture.views.open.allow: "allow_cycle" on "b -> a" has no effect while "architecture.views.open.acyclic" is false. Remove "acyclic: false" to check every other direction. To pause the reports for a while, set "rules.architecture.group-cycle.enabled: false" instead.'], 'a view without the check')]
    public function itRefusesAMarkedReturnDirection(array $view, string $message): void
    {
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage($message);

        $this->factory->fromResolved(ArchitectureDocument::file(isset($view['views']) ? $view : ['layers' => self::LETTERS] + $view));
    }

    #[Test]
    public function itJudgesAMarkInTheFileThatWroteItEvenWhenAnotherReplacesTheList(): void
    {
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('"b -> a*" is a pattern');

        $this->factory->fromResolved(ArchitectureDocument::stacked(
            ['layers' => self::LETTERS, 'allow' => ['b' => [['target' => 'a*', 'allow_cycle' => true]]]],
            ['allow' => ['b' => ['a']]],
        ));
    }

    #[Test]
    public function itNamesTheFileThatTookTheWayBackFromAMark(): void
    {
        try {
            $this->factory->fromResolved(ArchitectureDocument::stacked(
                ['layers' => self::LETTERS, 'allow' => ['a' => ['b'], 'b' => [self::A_BACK]]],
                ['allow' => ['a' => ['c']]],
            ));
            self::fail('The mark no longer closes a cycle.');
        } catch (ConfigurationRefusal $e) {
            self::assertSame(
                [ConfigurationSource::Preset, ConfigurationSource::ConfigFile],
                array_map(static fn(ConfigurationOrigin $origin): ConfigurationSource => $origin->source(), $e->sources()),
            );
        }
    }

    #[Test]
    public function itDoesNotJudgeWhetherAMarkIsNeededInAViewWithTemplates(): void
    {
        $views = $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => self::TEMPLATES,
            'allow' => ['fields' => [['target' => 'Billing-admin', 'allow_cycle' => true]]],
        ]))->views;

        self::assertTrue($views->get('default')->policy()->provenAcyclic);
    }

    #[Test]
    public function itRejectsAnAllowEntryNamingALayerTheLayersValidatorDidNotProduce(): void
    {
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('Unknown name "controller" under "architecture.allow"');

        $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'service', 'patterns' => ['App\\Service']]],
            'allow' => [
                'controller' => ['service'],
            ],
        ]));
    }

    // -------------------------------------------------------------------------
    // Top-level structure: judged by the configuration engine per layer
    // -------------------------------------------------------------------------

    #[Test]
    public function itRejectsASequentialTopLevelStructure(): void
    {
        try {
            $this->factory->fromResolved(ArchitectureDocument::file(['foo', 'bar']));
            self::fail('Expected ConfigurationRefusal');
        } catch (ConfigurationRefusal $e) {
            self::assertCount(1, $e->sources());
            self::assertSame(ConfigurationSource::ConfigFile, $e->sources()[0]->source());
            self::assertSame(ArchitectureDocument::FILE, $e->sources()[0]->locator());
            self::assertStringContainsString('must be a map, got a list', $e->getMessage());
        }
    }

    #[Test]
    public function itNamesTheUnknownKeyWhenATopLevelKeyIsMisspelled(): void
    {
        try {
            $this->factory->fromResolved(ArchitectureDocument::file([
                'layres' => [],
            ]));
            self::fail('Expected ConfigurationRefusal');
        } catch (ConfigurationRefusal $e) {
            self::assertCount(1, $e->sources());
            self::assertSame(ConfigurationSource::ConfigFile, $e->sources()[0]->source());
            self::assertSame(ArchitectureDocument::FILE, $e->sources()[0]->locator());
            self::assertStringContainsString('layres', $e->getMessage());
            self::assertStringContainsString('did you mean "layers"', $e->getMessage());
            self::assertSame(['architecture', 'layres'], $e->position()?->segments);
        }
    }

    #[Test]
    public function itRejectsTheUnknownTopLevelKeyImports(): void
    {
        try {
            $this->factory->fromResolved(ArchitectureDocument::file([
                'layers' => [['name' => 'a', 'patterns' => ['App\\A']]],
                'imports' => ['some.yaml'],
            ]));
            self::fail('Expected ConfigurationRefusal');
        } catch (ConfigurationRefusal $e) {
            self::assertCount(1, $e->sources());
            self::assertSame(ConfigurationSource::ConfigFile, $e->sources()[0]->source());
            self::assertSame(ArchitectureDocument::FILE, $e->sources()[0]->locator());
            self::assertStringContainsString('imports', $e->getMessage());
        }
    }

    #[Test]
    public function itRefusesAMisspeltTopLevelKeyWrittenAsTilde(): void
    {
        // `~` is "not written" for a known key; for an unknown one it is still
        // a key the author typed, and dropping it would hide the typo.
        try {
            $this->factory->fromResolved(ArchitectureDocument::file([
                'layers' => [['name' => 'a', 'patterns' => ['App\\A']]],
                'coveragep' => null,
            ]));
            self::fail('Expected ConfigurationRefusal');
        } catch (ConfigurationRefusal $e) {
            self::assertCount(1, $e->sources());
            self::assertSame(ArchitectureDocument::FILE, $e->sources()[0]->locator());
            self::assertSame('coveragep', $e->position()?->written);
            self::assertStringContainsString('Unknown key "architecture.coveragep"', $e->getMessage());
        }
    }

    // -------------------------------------------------------------------------
    // Every refusal names the configuration file that wrote the value
    // -------------------------------------------------------------------------

    #[Test]
    public function itNamesTheWritingFileWhenTheLayersValidatorThrows(): void
    {
        try {
            $this->factory->fromResolved(ArchitectureDocument::file([
                'layers' => 'not-a-list',
            ]));
            self::fail('Expected ConfigurationRefusal');
        } catch (ConfigurationRefusal $e) {
            self::assertCount(1, $e->sources());
            self::assertSame(ConfigurationSource::ConfigFile, $e->sources()[0]->source());
            self::assertSame(ArchitectureDocument::FILE, $e->sources()[0]->locator());
        }
    }

    #[Test]
    public function itNamesTheWritingFileWhenTheAllowValidatorThrows(): void
    {
        try {
            $this->factory->fromResolved(ArchitectureDocument::file([
                'layers' => [['name' => 'controller', 'patterns' => ['App\\Controller']]],
                'allow' => 'wrong',
            ]));
            self::fail('Expected ConfigurationRefusal');
        } catch (ConfigurationRefusal $e) {
            self::assertCount(1, $e->sources());
            self::assertSame(ConfigurationSource::ConfigFile, $e->sources()[0]->source());
            self::assertSame(ArchitectureDocument::FILE, $e->sources()[0]->locator());
        }
    }

    #[Test]
    public function itNamesTheWritingFileWhenTheCoverageValidatorThrows(): void
    {
        try {
            $this->factory->fromResolved(ArchitectureDocument::file([
                'layers' => [['name' => 'core', 'patterns' => ['App\\Core']]],
                'coverage' => 'verbose',
            ]));
            self::fail('Expected ConfigurationRefusal');
        } catch (ConfigurationRefusal $e) {
            self::assertCount(1, $e->sources());
            self::assertSame(ConfigurationSource::ConfigFile, $e->sources()[0]->source());
            self::assertSame(ArchitectureDocument::FILE, $e->sources()[0]->locator());
        }
    }

    // -------------------------------------------------------------------------
    // Phase 2 Step C: glob / captured selectors flow end-to-end through the factory
    // -------------------------------------------------------------------------

    #[Test]
    public function itMatchesAGlobAllowTargetAgainstConcreteLayers(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'controller', 'patterns' => ['App\\Controller']],
                ['name' => 'user-repository', 'patterns' => ['App\\User\\Repository']],
                ['name' => 'order-repository', 'patterns' => ['App\\Order\\Repository']],
            ],
            'allow' => [
                'controller' => ['*-repository'],
            ],
        ]));

        $policy = $result->views->get('default')->policy();

        self::assertTrue($policy->isAllowed('controller', 'user-repository'));
        self::assertTrue($policy->isAllowed('controller', 'order-repository'));
        // No glob match → forbidden.
        self::assertFalse($policy->isAllowed('user-repository', 'controller'));
    }

    #[Test]
    public function itMatchesAGlobAllowSourceAgainstMultipleConcreteLayers(): void
    {
        $result = $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'domain-orders', 'patterns' => ['App\\Domain\\Orders']],
                ['name' => 'domain-inventory', 'patterns' => ['App\\Domain\\Inventory']],
                ['name' => 'shared', 'patterns' => ['App\\Shared']],
            ],
            'allow' => [
                'domain-*' => ['shared'],
            ],
        ]));

        $policy = $result->views->get('default')->policy();

        self::assertTrue($policy->isAllowed('domain-orders', 'shared'));
        self::assertTrue($policy->isAllowed('domain-inventory', 'shared'));
        self::assertFalse($policy->isAllowed('shared', 'domain-orders'));
    }

    #[Test]
    public function itAcceptsAGlobAllowSelectorThatMatchesNoCurrentRegistryLayer(): void
    {
        // Glob / captured selectors are not cross-validated against registry
        // layer names — Step D template-expansion will produce more layers
        // post-config-load, so a glob with zero current registry matches is
        // still legal at config-load time. The policy will accept any concrete
        // target name that satisfies the glob.
        $result = $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'controller', 'patterns' => ['App\\Controller']],
            ],
            'allow' => [
                'controller' => ['module-*'],
            ],
        ]));

        $policy = $result->views->get('default')->policy();

        // Policy loaded without failure; glob target matches any layer whose
        // name satisfies the wildcard.
        self::assertTrue($policy->isAllowed('controller', 'module-billing'));
        self::assertFalse($policy->isAllowed('controller', 'service'));
    }

    #[Test]
    public function itRejectsAnUnbalancedBraceInAnAllowSelectorAtConfigLoad(): void
    {
        try {
            $this->factory->fromResolved(ArchitectureDocument::file([
                'layers' => [
                    ['name' => 'controller', 'patterns' => ['App\\Controller']],
                ],
                'allow' => [
                    'controller' => ['domain-{m'],
                ],
            ]));
            self::fail('Expected ConfigurationRefusal');
        } catch (ConfigurationRefusal $e) {
            self::assertCount(1, $e->sources());
            self::assertSame(ConfigurationSource::ConfigFile, $e->sources()[0]->source());
            self::assertSame(ArchitectureDocument::FILE, $e->sources()[0]->locator());
            self::assertStringContainsString('architecture.allow.controller[0]', $e->getMessage());
            self::assertStringContainsString("unbalanced '{'", $e->getMessage());
        }
    }

    #[Test]
    public function itMatchesACapturedSelectorOnlyWhenTheSubstitutionBindingAgrees(): void
    {
        // Step E binding-aware semantics: captured source binding flows into
        // captured target before matching, so same-{m} edges pass and
        // cross-instance edges are rejected.
        $result = $this->factory->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'app-orders', 'patterns' => ['App\\Orders\\App']],
                ['name' => 'domain-orders', 'patterns' => ['App\\Orders\\Domain']],
                ['name' => 'domain-inventory', 'patterns' => ['App\\Inventory\\Domain']],
            ],
            'allow' => [
                'app-{m}' => ['domain-{m}'],
            ],
        ]));

        $policy = $result->views->get('default')->policy();

        // Same-{m} → allowed.
        self::assertTrue($policy->isAllowed('app-orders', 'domain-orders'));
        // Cross-instance → rejected (binding mismatch).
        self::assertFalse($policy->isAllowed('app-orders', 'domain-inventory'));
    }

    /** @return list<array{name: string, patterns: list<string>}> */
    private function mergeRegressionLayers(): array
    {
        return [
            ['name' => 'controller', 'patterns' => ['App\\Controller']],
            ['name' => 'service', 'patterns' => ['App\\Service']],
            ['name' => 'repository', 'patterns' => ['App\\Repository']],
            ['name' => 'shared', 'patterns' => ['App\\Shared']],
        ];
    }
}
