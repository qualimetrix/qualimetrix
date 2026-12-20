<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerInstantiator;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\NamedType;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;

/**
 * Pins the behavior of {@see LayerInstantiator} extracted from
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage} during
 * Phase 4.1 of the remediation (ADR 0008). The end-to-end stage test still
 * covers orchestration; this test focuses on the instantiation helper in
 * isolation, including its actionable error messages.
 */
#[CoversClass(LayerInstantiator::class)]
final class LayerInstantiatorTest extends TestCase
{
    private LayerInstantiator $instantiator;

    protected function setUp(): void
    {
        $this->instantiator = new LayerInstantiator();
    }

    #[Test]
    public function itSubstitutesNameAndPatternForASingleVariable(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: ['App\\Module\\{module}\\Domain\\**']),
        );

        $layer = $this->instantiator->instantiate($template, ['module' => 'Order']);

        self::assertSame('domain-Order', $layer->name());
        self::assertNull($layer->exposes());
        self::assertSame(['App\\Module\\Order\\Domain\\**'], $layer->membership()->patterns);
    }

    #[Test]
    public function itPreservesAnExplicitlyEmptyExposure(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(['App\\{module}\\**']),
            exposedPatterns: [],
        );

        $layer = $this->instantiator->instantiate($template, ['module' => 'Order']);

        self::assertSame([], $layer->exposes());
        self::assertFalse($layer->exposesClass('App\\Order\\Api'));
    }

    #[Test]
    public function itSubstitutesBindingsFromMembershipEvenWhenAbsentFromTheName(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(['App\\{module}\\{path:**}\\**']),
            exposedPatterns: ['App\\{module}\\{path}\\Api'],
        );

        $layer = $this->instantiator->instantiate($template, ['module' => 'Order', 'path' => 'One\\Two']);

        self::assertTrue($layer->exposesClass('App\\Order\\One\\Two\\Api\\Service'));
        self::assertFalse($layer->exposesClass('App\\Order\\Other\\Api\\Service'));
    }

    #[Test]
    public function itSubstitutesTheVariableInExcludePatterns(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(
                patterns: ['App\\Module\\{module}\\Domain\\**'],
                exclude: new ExcludeSpec(
                    patterns: ['App\\Module\\{module}\\Domain\\Legacy\\**'],
                ),
            ),
        );

        $layer = $this->instantiator->instantiate($template, ['module' => 'Order']);

        self::assertNotNull($layer->membership()->exclude);
        self::assertSame(
            ['App\\Module\\Order\\Domain\\Legacy\\**'],
            $layer->membership()->exclude->patterns,
        );
    }

    #[Test]
    public function itPreservesNonPatternCriteriaVerbatim(): void
    {
        // Suffix / implements / extends do not currently support captures —
        // they must pass through unchanged.
        $memberAttribute = self::namedType('App\\MemberMarker', ['architecture', 'layers', '0', 'member_attributes', '0']);
        $excludedType = self::namedType('App\\ExcludedMarker', ['architecture', 'layers', '0', 'exclude', 'member_attributes', '0']);
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(
                patterns: ['App\\Module\\{module}\\Domain\\**'],
                suffix: ['Service'],
                attributes: ['App\\Marker'],
                implements: ['App\\Contract\\Iface'],
                extends: ['App\\Base'],
                exclude: new ExcludeSpec(
                    memberAttributes: [$excludedType->fqn],
                    namedTypes: [$excludedType],
                ),
                memberAttributes: [$memberAttribute->fqn],
                namedTypes: [$memberAttribute],
            ),
        );

        $layer = $this->instantiator->instantiate($template, ['module' => 'Order']);

        self::assertSame(['Service'], $layer->membership()->suffix);
        self::assertSame(['App\\Marker'], $layer->membership()->attributes);
        self::assertSame(['App\\Contract\\Iface'], $layer->membership()->implements);
        self::assertSame(['App\\Base'], $layer->membership()->extends);
        self::assertSame(['App\\MemberMarker'], $layer->membership()->memberAttributes);
        self::assertSame([$memberAttribute], $layer->membership()->namedTypes);
        self::assertNotNull($layer->membership()->exclude);
        self::assertSame(['App\\ExcludedMarker'], $layer->membership()->exclude->memberAttributes);
        self::assertSame([$excludedType], $layer->membership()->exclude->namedTypes);
    }

    #[Test]
    public function itThrowsAnActionableErrorForAnIncompleteBindingTuple(): void
    {
        $template = new TemplateLayerDefinition(
            'cluster-{tenant}-{module}',
            new MembershipSpec(patterns: ['App\\{tenant}\\Module\\{module}\\Domain\\**']),
        );

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessageMatches('/incomplete binding tuple .* "module"/');

        $this->instantiator->instantiate($template, ['tenant' => 'AcmeCorp']);
    }

    #[Test]
    public function itThrowsAnActionableErrorForAnInvalidNameAfterSubstitution(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: ['App\\Module\\{module}\\**']),
        );

        // A binding value containing a backslash is rejected by the relaxed
        // expansion-mode regex.
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessageMatches('/invalid concrete layer name/');

        $this->instantiator->instantiate($template, ['module' => 'Order\\Foo']);
    }

    /** @param non-empty-list<string> $path */
    private static function namedType(string $fqn, array $path): NamedType
    {
        return new NamedType(
            $fqn,
            new Provenance(
                ConfigurationOrigin::of(ConfigurationSource::ConfigFile, '/project/qmx.yaml'),
                $path,
                0,
            ),
        );
    }
}
