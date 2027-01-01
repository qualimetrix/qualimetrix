<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\ExpansionWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionResult;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerInstantiator;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TemplateEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TupleExtractor;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerLifecycle;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;

#[CoversClass(LayerExpansionStage::class)]
#[CoversClass(ExpansionWork::class)]
#[CoversClass(LayerExpansionResult::class)]
#[CoversClass(ConfigurationRefusal::class)]
#[CoversClass(TupleExtractor::class)]
#[CoversClass(LayerInstantiator::class)]
final class LayerExpansionStageTest extends TestCase
{
    private LayerExpansionStage $stage;

    protected function setUp(): void
    {
        $this->stage = new LayerExpansionStage();
    }

    /** @param list<LayerDefinition|TemplateLayerDefinition> $entries */
    private function expandDefault(array $entries, ClassSet $classes, int $limit): LayerExpansionResult
    {
        return $this->stage->expand(['default' => ['entries' => $entries, 'path' => 'architecture.layers']], $classes, $limit)['default'];
    }

    #[Test]
    #[TestWith(['collision', 'collides with static layer "sales"'])]
    #[TestWith(['missing', 'incomplete binding tuple {m=sales}'])]
    #[TestWith(['invalid', 'invalid concrete layer name "_sales"'])]
    public function itOnlyFormatsExpansionDiagnosticsForOrdinaryBindings(string $case, string $message): void
    {
        $entries = match ($case) {
            'collision' => [new LayerDefinition('sales', new MembershipSpec(['Other']))],
            default => [],
        };
        $entries[] = $case === 'missing'
            ? new TemplateLayerDefinition('{m}-{n}', new MembershipSpec(['App\{m}\**', 'Other\{n}\**'], mode: MatchMode::Any))
            : new TemplateLayerDefinition('{m}', new MembershipSpec(['App\{m}\**']));
        $paths = [SymbolPath::fromClassFqn($case === 'invalid' ? 'App\_sales\X' : 'App\sales\X')];
        try {
            $this->expandDefault($entries, new ClassSet($paths, new ClassContextFactory()), 2);
            self::fail('Expected the ordinary expansion diagnostic.');
        } catch (ConfigurationRefusal $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
        $classes = new ClassSet($paths, new ClassContextFactory(new AssignmentWork(10000, 30000)));
        try {
            $this->expandDefault($entries, $classes, 2);
            self::fail('Expected the additional binding to decline.');
        } catch (AssignmentLimit $error) {
            self::assertSame('', $error->getMessage());
            self::assertNull($error->getPrevious());
            self::assertTrue($error->expansionOnly);
        }
        $total = 0;
        $reason = LayerExpansionStage::replay('default', ['entries' => $entries, 'path' => 'architecture.layers'], $classes, 2, $total);
        self::assertSame($case === 'collision' ? 'Template expansion produced a duplicate layer name.' : 'Template instance could not be constructed.', $reason);
    }

    #[Test]
    public function itChargesCollidingInstancesWithoutDiscardingTheRemainingReplayAllowance(): void
    {
        $classes = new ClassSet([SymbolPath::fromClassFqn('App\sales\X')], new ClassContextFactory(new AssignmentWork(100000, 300000)));
        $template = new TemplateLayerDefinition('{m}', new MembershipSpec(['App\{m}\**']));
        $input = ['entries' => [new LayerDefinition('sales', new MembershipSpec(['Other'])), $template], 'path' => 'architecture.layers'];
        $total = 0;
        self::assertSame('Template expansion produced a duplicate layer name.', LayerExpansionStage::replay('collision', $input, $classes, 2, $total));
        self::assertSame(1, $total);
        $input['entries'] = [$template];
        self::assertInstanceOf(LayerExpansionResult::class, LayerExpansionStage::replay('fits', $input, $classes, 2, $total));
        self::assertSame(2, $total);
        self::assertSame('Template expansion exceeded architecture.max_expanded_layers (2).', LayerExpansionStage::replay('excess', $input, $classes, 2, $total));
        $input['entries'] = [new TemplateLayerDefinition('{m}', new MembershipSpec(['Absent\{m}\**']))];
        self::assertInstanceOf(LayerExpansionResult::class, LayerExpansionStage::replay('empty', $input, $classes, 2, $total));
    }

    #[Test]
    public function itReservesTheConditionalOwnerNameAndIndexGrowthBeforeRecordingIt(): void
    {
        $template = 'region-{m}-{m}';
        $class = 'App\\Sales\\Target';
        $nameBound = \strlen($template) + 2 * \strlen($class);
        $cost = 3 * $nameBound + \strlen($class);
        $peak = 0;
        $work = new AssignmentWork(1, $cost, static function (int $upcoming) use (&$peak): void {
            $peak = $upcoming;
        });
        (new ExpansionWork($work))->conditional($template, $class, 8);
        self::assertGreaterThanOrEqual(AssignmentWork::growth(8) + $nameBound, $peak);
        $this->expectException(AssignmentLimit::class);
        (new ExpansionWork(new AssignmentWork(1, $cost - 1)))->conditional($template, $class, 8);
    }

    #[Test]
    public function itPrepaysOneValidationMessageForTheExpandedNameOnly(): void
    {
        $pattern = 'App\{m}\{n}\**';
        $name = 'module-{m}-{n}';
        $template = new TemplateLayerDefinition($name, new MembershipSpec([$pattern]));
        $tuple = ['m' => 'sales', 'n' => 'api'];
        $nameBound = \strlen($name) + 2 * 5;
        $patternBound = \strlen($pattern) + 2 * 5;
        // Raw criterion, tuple key, then substitution and compilation of name and pattern.
        $cost = 13 * \strlen($pattern) + 32 + 2 * ((1 + 5 + 2) + (1 + 3 + 2))
            + 13 * ($nameBound + $patternBound) + 2 * 32
            + $nameBound + 256;
        (new ExpansionWork(new AssignmentWork(100, $cost)))->tuple($template, $tuple);
        $this->expectException(AssignmentLimit::class);
        (new ExpansionWork(new AssignmentWork(100, $cost - 1)))->tuple($template, $tuple);
    }

    #[Test]
    public function itChargesOnlyGeneratedInstancesAcrossViewsAndReportsTheStoppingPoint(): void
    {
        $template = new TemplateLayerDefinition('domain-{module}', new MembershipSpec(['App\{module}\Domain\**']));
        $classes = self::classSet(['App\Orders\Domain\Order']);
        $entries = [new LayerDefinition('shared', new MembershipSpec(['Shared'])), $template];
        $views = [];
        foreach (['contexts', 'roles', 'subjects'] as $name) {
            $views[$name] = ['entries' => $entries, 'path' => "architecture.views.$name.layers"];
        }
        $results = $this->stage->expand($views, $classes, 3);
        foreach ($results as $result) {
            self::assertSame('domain-Orders', $result->expandedLayers[1]->name());
        }

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('contexts=1, roles=1, subjects=unprocessed');
        $this->stage->expand($views, $classes, 1);
    }

    // -------------------------------------------------------------------------
    // Basic expansion: single-variable template + non-template entries
    // -------------------------------------------------------------------------

    #[Test]
    public function itDiscoversTuplesOnlyFromMembershipAndBindsExposurePerInstance(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(['App\\{module}\\Domain\\**']),
            exposedPatterns: ['App\\{module}\\**\\Api'],
        );
        $classes = self::classSet([
            'App\\Audit\\Domain\\Service',
            'App\\Order\\Domain\\Api',
            'App\\Other\\Support\\Api',
        ]);

        $layers = $this->expandDefault([$template], $classes, 2)->expandedLayers;

        self::assertCount(2, $layers);
        self::assertSame('domain-Audit', $layers[0]->name());
        self::assertFalse($layers[0]->exposesClass('App\\Order\\Domain\\Api'));
        self::assertTrue($layers[1]->exposesClass('App\\Order\\Domain\\Api'));
    }

    #[Test]
    public function itProducesOneLayerPerObservedModuleForASingleVariableTemplate(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: ['App\\Module\\{module}\\Domain\\**']),
        );

        $classes = self::classSet([
            'App\\Module\\Order\\Domain\\Customer',
            'App\\Module\\Order\\Domain\\Order',
            'App\\Module\\Audit\\Domain\\AuditTrail',
            'App\\Service\\Other',
        ]);

        $result = $this->expandDefault([$template], $classes, 500);

        self::assertSame([], $result->emptyTemplateNames());
        self::assertCount(2, $result->expandedLayers);
        self::assertSame('domain-Audit', $result->expandedLayers[0]->name(), 'lex-sorted first');
        self::assertSame('domain-Order', $result->expandedLayers[1]->name());

        // The expanded layer for Order should carry the substituted pattern.
        self::assertSame(
            ['App\\Module\\Order\\Domain\\**'],
            $result->expandedLayers[1]->membership()->patterns,
        );
    }

    #[Test]
    public function itDeduplicatesObservedTuplesForASingleVariableTemplate(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: ['App\\Module\\{module}\\Domain\\**']),
        );

        $classes = self::classSet([
            'App\\Module\\Order\\Domain\\A',
            'App\\Module\\Order\\Domain\\B',
            'App\\Module\\Order\\Domain\\C',
        ]);

        $result = $this->expandDefault([$template], $classes, 500);

        self::assertCount(1, $result->expandedLayers);
        self::assertSame('domain-Order', $result->expandedLayers[0]->name());
    }

    // -------------------------------------------------------------------------
    // Multi-variable templates expand by observed tuples (not cartesian)
    // -------------------------------------------------------------------------

    #[Test]
    public function itDoesNotProduceACartesianProductForAMultiVariableTemplate(): void
    {
        $template = new TemplateLayerDefinition(
            'cluster-{tenant}-{module}',
            new MembershipSpec(patterns: ['App\\{tenant}\\Module\\{module}\\Domain\\**']),
        );

        $classes = self::classSet([
            'App\\AcmeCorp\\Module\\Order\\Domain\\A',
            'App\\AcmeCorp\\Module\\Audit\\Domain\\B',
            'App\\WidgetsLtd\\Module\\Reports\\Domain\\C',
        ]);

        $result = $this->expandDefault([$template], $classes, 500);

        $names = array_map(static fn(LayerDefinition $l): string => $l->name(), $result->expandedLayers);

        // 3 observed tuples — NOT 6 (2 tenants × 3 modules cartesian would be 6).
        // Sorted lex by (module, tenant) — variables sorted alphabetically.
        self::assertSame(
            [
                'cluster-AcmeCorp-Audit',
                'cluster-AcmeCorp-Order',
                'cluster-WidgetsLtd-Reports',
            ],
            $names,
        );
    }

    // -------------------------------------------------------------------------
    // Static layers + templates interleaved
    // -------------------------------------------------------------------------

    #[Test]
    public function itInterleavesStaticAndTemplateEntriesInDeclarationOrder(): void
    {
        $staticBefore = new LayerDefinition('infra', new MembershipSpec(patterns: ['App\\Infra\\**']));
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: ['App\\Module\\{module}\\Domain\\**']),
        );
        $staticAfter = new LayerDefinition('shared', new MembershipSpec(patterns: ['App\\Shared\\**']));

        $classes = self::classSet([
            'App\\Module\\Order\\Domain\\A',
            'App\\Module\\Audit\\Domain\\B',
        ]);

        $result = $this->expandDefault([$staticBefore, $template, $staticAfter], $classes, 500);

        $names = array_map(static fn(LayerDefinition $l): string => $l->name(), $result->expandedLayers);
        self::assertSame(['infra', 'domain-Audit', 'domain-Order', 'shared'], $names);
    }

    // -------------------------------------------------------------------------
    // Empty-template signal
    // -------------------------------------------------------------------------

    #[Test]
    public function itAddsATemplateThatMatchesNoClassToTheEmptyList(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: ['App\\Mdule\\{module}\\Domain\\**']),
        );

        $classes = self::classSet([
            'App\\Module\\Order\\Domain\\Customer',
        ]);

        $result = $this->expandDefault([$template], $classes, 500);

        self::assertSame([], $result->expandedLayers);
        self::assertSame(['domain-{module}'], $result->emptyTemplateNames());
        self::assertFalse($result->hasProvisionalTuples);
    }

    // -------------------------------------------------------------------------
    // Ceiling
    // -------------------------------------------------------------------------

    #[Test]
    public function itStopsReadingContextsAtTheFirstDistinctBindingOverBudget(): void
    {
        $source = new class implements ExternalSupertypeSourceInterface {
            /** @var list<string> */
            private array $asked = [];

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                $this->asked[] = $fqcn;

                return ExternalSupertypes::notPlaced();
            }

            /** @return list<string> */
            public function requests(): array
            {
                return $this->asked;
            }
        };
        $factory = new ClassContextFactory();
        $factory->bindExternalSupertypeSource($source);
        $factory->bindGraph(AdjacencyGraphBuilder::empty(), []);
        $names = ['App\First\A', 'App\First\B', 'App\Over\A', 'App\Sentinel\C'];
        $classes = new ClassSet(array_map(SymbolPath::fromClassFqn(...), $names), $factory);
        $template = new TemplateLayerDefinition('domain-{module}', new MembershipSpec(['App\{module}\**']));
        self::assertSame([], $source->requests());
        try {
            $this->expandDefault([$template], $classes, 1);
            self::fail('The second distinct binding exceeded the ceiling.');
        } catch (ConfigurationRefusal $error) {
            self::assertSame(['App\First\A', 'App\First\B', 'App\Over\A'], $source->requests());
            self::assertStringContainsString('reached distinct binding 2 (cumulative 2', $error->getMessage());
        }

        self::assertCount(3, $this->expandDefault([$template], $classes, 3)->expandedLayers);
        self::assertSame($names, $source->requests());
    }

    #[Test]
    public function itReportsOnlyTheObservedPrefixAcrossViewsWithWarmContexts(): void
    {
        $first = new TemplateLayerDefinition('first-{module}', new MembershipSpec(['App\{module}\First\**']));
        $second = new TemplateLayerDefinition('second-{module}', new MembershipSpec(['App\{module}\Second\**']));
        $classes = self::classSet(['App\A\First\X', 'App\A\Second\X', 'App\B\Second\X', 'App\C\Second\X']);
        $views = [
            'one' => ['entries' => [$first], 'path' => 'architecture.views.one.layers'],
            'two' => ['entries' => [$first, $second], 'path' => 'architecture.views.two.layers'],
            'three' => ['entries' => [$first], 'path' => 'architecture.views.three.layers'],
        ];
        try {
            $this->stage->expand($views, $classes, 3);
            self::fail('The fourth binding exceeded the cumulative ceiling.');
        } catch (ConfigurationRefusal $error) {
            self::assertStringContainsString('"second-{module}" reached distinct binding 2 (cumulative 4', $error->getMessage());
            self::assertStringContainsString('one=1, two=3, three=unprocessed', $error->getMessage());
        }
    }

    #[Test]
    public function itFailsWithAnActionableMessageOnCartesianBlowupPastTheCeiling(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: ['App\\Module\\{module}\\Domain\\**']),
        );

        $classes = self::classSet([
            'App\\Module\\Order\\Domain\\A',
            'App\\Module\\Audit\\Domain\\B',
            'App\\Module\\Reports\\Domain\\C',
        ]);

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('architecture.max_expanded_layers ceiling of 2');

        $this->expandDefault([$template], $classes, 2);
    }

    #[Test]
    public function itReportsBothTheContributionAndTheCumulativeCountOnCeilingOverflow(): void
    {
        // First template produces 2 layers; second produces 2 more. Cumulative
        // 4 > ceiling 3 → fail. Message must name the second template's
        // own contribution AND the cumulative count.
        $first = new TemplateLayerDefinition(
            'first-{module}',
            new MembershipSpec(patterns: ['App\\First\\{module}\\**']),
        );
        $second = new TemplateLayerDefinition(
            'second-{module}',
            new MembershipSpec(patterns: ['App\\Second\\{module}\\**']),
        );

        $classes = self::classSet([
            'App\\First\\Order\\Foo',
            'App\\First\\Audit\\Bar',
            'App\\Second\\Reports\\Baz',
            'App\\Second\\Billing\\Qux',
        ]);

        try {
            $this->expandDefault([$first, $second], $classes, 3);
            self::fail('Expected ConfigurationRefusal due to cumulative ceiling overflow.');
        } catch (ConfigurationRefusal $e) {
            $message = $e->getMessage();
            self::assertStringContainsString('"second-{module}"', $message);
            self::assertStringContainsString('reached distinct binding 2', $message);
            self::assertStringContainsString('cumulative 4', $message);
            self::assertStringContainsString('ceiling of 3', $message);
        }
    }

    #[Test]
    public function itRejectsAnInvalidMaxExpansionCeiling(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: ['App\\Module\\{module}\\Domain\\**']),
        );

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('max-expansion ceiling must be >= 1');

        $this->expandDefault([$template], self::classSet([]), 0);
    }

    // -------------------------------------------------------------------------
    // Collisions
    // -------------------------------------------------------------------------

    #[Test]
    public function itRejectsAStaticAndATemplateLayerProducingTheSameName(): void
    {
        $static = new LayerDefinition(
            'domain-order',
            new MembershipSpec(patterns: ['App\\OrdersLegacy\\**']),
        );
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: ['App\\Module\\{module}\\Domain\\**']),
        );

        $classes = self::classSet([
            'App\\Module\\order\\Domain\\A',
        ]);

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('"domain-order"');
        $this->expectExceptionMessage('static layer');

        $this->expandDefault([$static, $template], $classes, 500);
    }

    #[Test]
    public function itRejectsTwoTemplatesProducingTheSameName(): void
    {
        $first = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: ['App\\Module\\{module}\\Domain\\**']),
        );
        $second = new TemplateLayerDefinition(
            'domain-{name}',
            new MembershipSpec(patterns: ['App\\OtherModules\\{name}\\Domain\\**']),
        );

        $classes = self::classSet([
            'App\\Module\\Order\\Domain\\A',
            'App\\OtherModules\\Order\\Domain\\B',
        ]);

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('"domain-Order"');

        $this->expandDefault([$first, $second], $classes, 500);
    }

    // -------------------------------------------------------------------------
    // Invalid concrete names produced by substitution
    // -------------------------------------------------------------------------

    #[Test]
    public function itProducesAnActionableErrorWhenTheSubstitutedNameStartsWithANonLetter(): void
    {
        // Variable is the leading segment of the name template; a binding
        // starting with a digit produces a concrete name that fails the
        // relaxed regex (must start with a letter).
        $template = new TemplateLayerDefinition(
            '{module}-domain',
            new MembershipSpec(patterns: ['App\\Module\\{module}\\Domain\\**']),
        );

        $classes = self::classSet([
            'App\\Module\\1Numeric\\Domain\\X',
        ]);

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('invalid concrete layer name');
        $this->expectExceptionMessage('Binding values must consist of');

        $this->expandDefault([$template], $classes, 500);
    }

    // -------------------------------------------------------------------------
    // M2 Path B — non-pattern criteria are mode-aware (Phase 5.2)
    //
    // Non-capturing PATTERNS continue to act as a pure AND-filter regardless
    // of mode (they describe "where the layer lives"), see the
    // expand_d7CarveOut_* tests below.
    // -------------------------------------------------------------------------

    #[Test]
    public function itDoesNotNarrowTheTupleSetByANonCaptureSuffixUnderMatchAny(): void
    {
        // Path B (Phase 5.2 / M2): under `match: any`, non-pattern criteria
        // (suffix here) widen membership alongside the capture pattern rather
        // than acting as an AND filter. A class that binds via the capture
        // pattern produces a tuple even if its short name does not end in any
        // declared suffix. This matches the D2 runtime semantics in
        // LayerDefinition::matches() — "any declared kind matches".
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(
                patterns: ['App\\Module\\{module}\\Domain\\**'],
                suffix: ['Aggregate'],
                mode: MatchMode::Any,
            ),
        );

        $classes = self::classSet([
            'App\\Module\\Order\\Domain\\OrderAggregate',
            'App\\Module\\Audit\\Domain\\AuditService',   // pattern matches; suffix does not
        ]);

        $result = $this->expandDefault([$template], $classes, 500);

        $names = array_map(static fn(LayerDefinition $l): string => $l->name(), $result->expandedLayers);
        self::assertSame(['domain-Audit', 'domain-Order'], $names);
    }

    #[Test]
    public function itFiltersTheTupleSetByANonPatternSuffixUnderMatchAll(): void
    {
        // Regression pin: under `match: all`, every declared non-pattern
        // criterion must match (the pre-M2 behavior). Only the class ending
        // in `Aggregate` should contribute a tuple.
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(
                patterns: ['App\\Module\\{module}\\Domain\\**'],
                suffix: ['Aggregate'],
                mode: MatchMode::All,
            ),
        );

        $classes = self::classSet([
            'App\\Module\\Order\\Domain\\OrderAggregate', // matches both
            'App\\Module\\Audit\\Domain\\AuditService',   // pattern only — suffix fails
        ]);

        $result = $this->expandDefault([$template], $classes, 500);

        $names = array_map(static fn(LayerDefinition $l): string => $l->name(), $result->expandedLayers);
        self::assertSame(['domain-Order'], $names);
    }

    #[Test]
    public function itTriggersCeilingOverflowFromLiberalNonPatternCriteriaUnderMatchAny(): void
    {
        // Ceiling guard for M2 Path B: under `match: any`, a liberal config
        // (capture pattern with no narrowing non-pattern filter) can produce
        // more tuples than pre-remediation. The `architecture.max_expanded_layers`
        // ceiling catches the explosion with an actionable error so users
        // who hit migration surprise see the lever to fix it.
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(
                patterns: ['App\\Module\\{module}\\Domain\\**'],
                suffix: ['Aggregate'],  // pre-M2 narrowed to 1 tuple; post-M2 narrows to 0
                mode: MatchMode::Any,
            ),
        );

        $classes = self::classSet([
            'App\\Module\\Order\\Domain\\X',
            'App\\Module\\Audit\\Domain\\Y',
            'App\\Module\\Billing\\Domain\\Z',
        ]);

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('architecture.max_expanded_layers ceiling of 2');

        // 3 observed tuples post-M2 (suffix no longer narrows); ceiling is 2 → fail.
        $this->expandDefault([$template], $classes, 2);
    }

    #[Test]
    public function itAppliesANonCapturePatternAsAnAndFilter(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: [
                'App\\Domain\\**',                          // non-capture filter (AND)
                'App\\Domain\\{module}\\Entity\\**',        // capture-producing
            ]),
        );

        $classes = self::classSet([
            'App\\Domain\\Order\\Entity\\Customer',  // both match
            'App\\Domain\\Other\\Service\\X',         // only filter matches, no capture match
            'App\\Outside\\Order\\Entity\\Y',         // filter fails
        ]);

        $result = $this->expandDefault([$template], $classes, 500);

        $names = array_map(static fn(LayerDefinition $l): string => $l->name(), $result->expandedLayers);
        self::assertSame(['domain-Order'], $names);
    }

    #[Test]
    public function itAppliesAPhase1PrefixSemanticToANonGlobNonCaptureFilter(): void
    {
        // Filter pattern 'App\Domain' (no glob, no capture) must behave like
        // a Phase-1 namespace prefix — match the namespace itself AND any
        // class beneath it. The original Step D implementation routed this
        // through CapturePattern, which exact-matches non-glob residues and
        // silently rejected matching classes (causing empty-template false
        // positives). Regression: keep this pinned.
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: [
                'App\\Domain',                              // non-glob non-capture filter — PREFIX semantics
                'App\\Domain\\{module}\\Entity\\**',
            ]),
        );

        $classes = self::classSet([
            'App\\Domain\\Order\\Entity\\Customer',
            'App\\Domain\\Audit\\Entity\\Trail',
            'App\\Other\\Order\\Entity\\X',
        ]);

        $result = $this->expandDefault([$template], $classes, 500);

        $names = array_map(static fn(LayerDefinition $l): string => $l->name(), $result->expandedLayers);
        self::assertSame(['domain-Audit', 'domain-Order'], $names);
    }

    // -------------------------------------------------------------------------
    // Partial bindings under match: any with multi-variable templates
    // -------------------------------------------------------------------------

    #[Test]
    public function itFailsWithAnActionableMessageOnDisjointBindingPatternsUnderMatchAny(): void
    {
        // Template references both {tenant} and {module}. Each pattern binds
        // only one of them. Under match: any the first matching pattern wins,
        // leaving the other variable unbound — explicit error expected.
        $template = new TemplateLayerDefinition(
            'cluster-{tenant}-{module}',
            new MembershipSpec(
                patterns: [
                    'App\\Tenant\\{tenant}\\**',  // binds tenant, not module
                    'App\\Mod\\{module}\\**',     // binds module, not tenant
                ],
                mode: MatchMode::Any,
            ),
        );

        $classes = self::classSet([
            'App\\Tenant\\AcmeCorp\\Service',
        ]);

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('incomplete binding tuple');
        $this->expectExceptionMessage('module');
        $this->expectExceptionMessage('match: all');

        $this->expandDefault([$template], $classes, 500);
    }

    // -------------------------------------------------------------------------
    // Match modes (Any vs All) for capture-producing patterns
    // -------------------------------------------------------------------------

    #[Test]
    public function itRequiresAllCaptureProducingPatternsToAgreeUnderMatchAll(): void
    {
        $template = new TemplateLayerDefinition(
            'mod-{module}',
            new MembershipSpec(
                patterns: [
                    'App\\Mirror\\{module}\\**',
                    'App\\Origin\\{module}\\**',
                ],
                mode: MatchMode::All,
            ),
        );

        $classes = self::classSet([
            // Class only matches one of the two patterns — under `all` it's excluded.
            'App\\Mirror\\Order\\Foo',
            // Pseudo-double-match impossible for single FQN, so `all` with two
            // capture-producing patterns naturally yields zero tuples — empty template.
        ]);

        $result = $this->expandDefault([$template], $classes, 500);

        self::assertSame([], $result->expandedLayers);
        self::assertSame(['mod-{module}'], $result->emptyTemplateNames());
    }

    // -------------------------------------------------------------------------
    // Static-only entries (no templates) — passthrough
    // -------------------------------------------------------------------------

    #[Test]
    public function itReturnsStaticLayersUnchangedWhenThereAreNoTemplates(): void
    {
        $layers = [
            new LayerDefinition('infra', new MembershipSpec(patterns: ['App\\Infra\\**'])),
            new LayerDefinition('domain', new MembershipSpec(patterns: ['App\\Domain\\**'])),
        ];

        $result = $this->expandDefault($layers, self::classSet([]), 500);

        self::assertSame($layers, $result->expandedLayers);
        self::assertSame([], $result->emptyTemplateNames());
        self::assertFalse($result->hasProvisionalTuples);
    }

    #[Test]
    public function itRejectsADuplicateStaticLayerName(): void
    {
        $first = new LayerDefinition('infra', new MembershipSpec(patterns: ['App\\Infra\\**']));
        $second = new LayerDefinition('infra', new MembershipSpec(patterns: ['App\\Other\\**']));

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('"infra"');

        $this->expandDefault([$first, $second], self::classSet([]), 500);
    }

    // -------------------------------------------------------------------------
    // Classes of earlier layers
    // -------------------------------------------------------------------------

    #[Test]
    public function itCreatesNoInstanceWhoseEveryClassAnEarlierLayerOwns(): void
    {
        $shared = new LayerDefinition('shared', new MembershipSpec(['App\Shared\**']), LayerLifecycle::Pending);
        $template = new TemplateLayerDefinition('{module}-domain', new MembershipSpec(['App\{module}\Domain\**']));
        $fqns = ['App\Shared\Domain\Money', 'App\Billing\Domain\Tariff', 'App\Shared\Domain\Clock'];

        foreach ([$fqns, array_reverse($fqns)] as $order) {
            // One instance fits the ceiling: an absorbed binding is not counted.
            $result = $this->expandDefault([$shared, $template], self::classSet($order), 1);
            self::assertSame(['shared', 'Billing-domain'], self::names($result));
            self::assertSame([], $result->emptyTemplateNames());
            self::assertSame(
                ['{module}-domain' => ['Shared-domain' => ['shared' => ['App\Shared\Domain\Clock', 'App\Shared\Domain\Money']]]],
                $result->templates->absorbed,
            );
        }

        $views = $this->stage->expand([
            'first' => ['entries' => [$shared, $template], 'path' => 'architecture.views.first.layers'],
            'last' => ['entries' => [$template, $shared], 'path' => 'architecture.views.last.layers'],
        ], self::classSet($fqns), 10);
        self::assertSame(['shared', 'Billing-domain'], self::names($views['first']));
        self::assertSame(['Billing-domain', 'Shared-domain', 'shared'], self::names($views['last']));
        self::assertSame([], $views['last']->templates->absorbed);
    }

    #[Test]
    public function itKeepsAnInstanceThatOwnsAtLeastOneClass(): void
    {
        $exceptions = new LayerDefinition('exceptions', new MembershipSpec(suffix: ['Exception']));
        $template = new TemplateLayerDefinition('{module}-domain', new MembershipSpec(['App\{module}\Domain\**']));

        $result = $this->expandDefault([$exceptions, $template], self::classSet([
            'App\Billing\Domain\TariffException', 'App\Billing\Domain\Tariff', 'App\Sales\Domain\SaleException',
        ]), 10);

        self::assertSame(['exceptions', 'Billing-domain'], self::names($result));
        self::assertSame(
            [['name' => 'Sales-domain', 'template' => '{module}-domain', 'takenBy' => ['exceptions']]],
            $result->templates->absorbedBindings(),
        );
    }

    #[Test]
    public function itLetsAnEarlierTemplateTakeClassesButNeverASiblingInstance(): void
    {
        $import = new TemplateLayerDefinition('{module}-import', new MembershipSpec(['App\{module}\Import\**']));
        $rest = new TemplateLayerDefinition('{module}-rest', new MembershipSpec(['App\{module}\**']));
        $result = $this->expandDefault([$import, $rest], self::classSet(['App\Billing\Import\Row', 'App\Sales\Order']), 10);
        self::assertSame(['Billing-import', 'Sales-rest'], self::names($result));

        // Both instances match both classes; only the template author can untangle that.
        $overlapping = new TemplateLayerDefinition('any-{module}', new MembershipSpec(['App\{module}\**', '**\{module}']));
        $result = $this->expandDefault([$overlapping], self::classSet(['App\Billing\Sales', 'App\Sales\Billing']), 10);
        self::assertSame(['any-Billing', 'any-Sales'], self::names($result));
    }

    #[Test]
    public function itAsksNothingAboutTheNameOfAnAbsorbedBinding(): void
    {
        $taken = new LayerDefinition('order-domain', new MembershipSpec(['App\order\**', 'App\_Legacy\**']));
        $template = new TemplateLayerDefinition('{module}-domain', new MembershipSpec(['App\{module}\Domain\**']));
        $classes = self::classSet(['App\order\Domain\Item', 'App\_Legacy\Domain\Item', 'App\Billing\Domain\Item']);

        self::assertSame(['order-domain', 'Billing-domain'], self::names($this->expandDefault([$taken, $template], $classes, 10)));

        $this->expectException(ConfigurationRefusal::class);
        $this->expandDefault([$template, $taken], $classes, 10);
    }

    /**
     * The shared suffix must not make unlike contexts look close.
     *
     * @param list<string> $layers
     */
    #[Test]
    #[TestWith(['{bc}-admin', 'Order-admin', ['User-admin', 'Bank-admin'], null])]
    #[TestWith(['{bc}-infrastructure', 'Geo-infrastructure', ['Tax-infrastructure'], null])]
    #[TestWith(['{bc}-admin', 'Odrer-admin', ['User-admin', 'Order-admin', 'Order-api'], 'Order-admin'])]
    #[TestWith(['{bc}-admin', 'billing-admin', ['Billings-admin', 'Billing-admin'], 'Billing-admin'])]
    #[TestWith(['{a}-{b}', 'Billing-Admin', ['Billing-Orders', 'Billing-Admins'], 'Billing-Admins'])]
    public function itSuggestsAnInstanceByItsCapturedParts(string $template, string $name, array $layers, ?string $expected): void
    {
        self::assertSame($expected, (new TemplateEvidence())->closest($template, $name, $layers));
    }

    /** @return list<string> */
    private static function names(LayerExpansionResult $result): array
    {
        return array_map(static fn(LayerDefinition $layer): string => $layer->name(), $result->expandedLayers);
    }

    // -------------------------------------------------------------------------
    // LayerExpansionResult helper
    // -------------------------------------------------------------------------

    #[Test]
    public function itProducesAnEmptyStateFromTheEmptyResultFactory(): void
    {
        $result = LayerExpansionResult::empty();

        self::assertSame([], $result->expandedLayers());
        self::assertSame([], $result->emptyTemplateNames());
        self::assertFalse($result->hasProvisionalTuples);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * @param list<string> $fqns
     */
    private static function classSet(array $fqns): ClassSet
    {
        $classes = [];
        foreach ($fqns as $fqn) {
            $position = strrpos($fqn, '\\');
            if ($position === false) {
                $classes[] = SymbolPath::forClass('', $fqn);

                continue;
            }
            $namespace = substr($fqn, 0, $position);
            $shortName = substr($fqn, $position + 1);
            $classes[] = SymbolPath::forClass($namespace, $shortName);
        }

        // Bound to an empty graph, not left unbound: an unbound factory reports
        // every class as having no parents, interfaces or attributes, and a
        // case written here that declares one of those criteria would be green
        // for that reason alone.
        $factory = new ClassContextFactory();
        $factory->bindGraph(AdjacencyGraphBuilder::empty());

        return new ClassSet($classes, $factory);
    }
}
