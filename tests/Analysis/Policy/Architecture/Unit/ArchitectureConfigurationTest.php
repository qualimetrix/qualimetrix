<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Document\ConfiguredValueWriters;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TemplateEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDeclarations;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\AllowListBuilder;

#[CoversClass(ViewDefinition::class)]
final class ArchitectureConfigurationTest extends TestCase
{
    #[Test]
    public function itExposesTheConstructorArgumentsThroughItsGetters(): void
    {
        $registry = new LayerRegistry([new LayerDefinition('core', new MembershipSpec(['App\\Core']))]);
        $policy = AllowListBuilder::policyFromExactMap(['core' => []]);
        $coverage = CoverageMode::Warn;

        $config = new ViewDefinition($registry, $policy, $coverage);

        self::assertSame($registry, $config->registry());
        self::assertSame($policy, $config->policy());
        self::assertSame($coverage, $config->coverage());
    }

    #[Test]
    public function itIsEmptyWhenNoLayerIsDeclared(): void
    {
        $config = new ViewDefinition(
            new LayerRegistry([]),
            new LayerPolicy([]),
            CoverageMode::Ignore,
        );

        self::assertTrue($config->isEmpty());
    }

    #[Test]
    public function itIsNotEmptyWhenAtLeastOneLayerIsDeclared(): void
    {
        $config = new ViewDefinition(
            new LayerRegistry([new LayerDefinition('core', new MembershipSpec(['App\\Core']))]),
            new LayerPolicy([]),
            CoverageMode::Ignore,
        );

        self::assertFalse($config->isEmpty());
    }

    #[Test]
    public function itNamesNoWriterByDefault(): void
    {
        $config = new ViewDefinition(new LayerRegistry([]), new LayerPolicy([]), CoverageMode::Ignore);

        self::assertNull($config->declarations->layerWriters);
        self::assertSame('', $config->layerWritersSentence());
    }

    #[Test]
    public function itKeepsTheNamedViewAndLayerWritersThroughExpansion(): void
    {
        $writers = new ConfiguredValueWriters([ConfigurationOrigin::of(ConfigurationSource::ConfigFile, '/project/qmx.yaml')]);
        $config = new ViewDefinition(
            new LayerRegistry([]),
            new LayerPolicy([]),
            CoverageMode::Ignore,
            declarations: new ViewDeclarations(layerWriters: $writers),
            named: new NamedView('default', acyclic: false, refines: 'parent'),
        );

        $expanded = $config->withExpansion([], new TemplateEvidence(['module-{module}']), $config->registry()->contextFactory);

        self::assertSame($writers, $expanded->declarations->layerWriters);
        self::assertSame('default', $expanded->name());
        self::assertSame('architecture.views.default.layers', $expanded->sectionPath('layers'));
        self::assertFalse($expanded->acyclic());
        self::assertSame('parent', $expanded->refines());
        self::assertSame(' Written by configuration file "/project/qmx.yaml".', $expanded->layerWritersSentence());
        self::assertSame(['module-{module}'], $expanded->emptyTemplateNames());
    }
}
