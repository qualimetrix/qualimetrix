<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Finding\Unit\RuleConfiguration;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyOptions;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyRule;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\EfferentOptions;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;
use Qualimetrix\Analysis\Finding\Contract\Rule\EnablementOptionsTrait;
use Qualimetrix\Analysis\Finding\Contract\Rule\LevelGatedOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\ModeGatedOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\RuleMetadata;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\RuleConfiguration\OptionActivityResolution;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;

#[CoversClass(OptionActivityResolution::class)]
final class OptionActivityResolutionTest extends TestCase
{
    private const string PRODUCER = CircularDependencyRule::NAME;

    #[Test]
    public function itCreditsOnlyTheLastLayerSupplyingANamespaceLimitBody(): void
    {
        $metadata = [new RuleMetadata('coupling.ce', EfferentOptions::class, '', [], true)];
        $layer = static fn(string $source, array $limits): array => [
            'source' => $source, 'values' => ['rules' => ['coupling.ce' => ['namespace' => ['selection' => 'all', 'limits' => $limits]]]],
        ];
        $pair = ['warning' => 3, 'error' => 5];
        $document = ResolvedOptionsFixture::document([
            $layer('preset', ['exact:App' => $pair]),
            $layer('config', ['exact:App' => [], 'subtree:Other' => $pair]),
            $layer('config', ['exact:App' => null, 'subtree:Other' => [], 'exact:Unused' => null]),
        ], AbsolutePath::fromString('/project'), $metadata);
        $ready = ResolvedOptionsFixture::ready(FindingConfiguration::fromDocument($document), $metadata, channels: ResolvedOptionsFixture::universe(
            $metadata,
            ['coupling.ce' => [SymbolLevel::Class_, SymbolLevel::Namespace_, SymbolLevel::Project]],
        ));
        $activity = $ready->resolvedOptions?->activityOf('coupling.ce', SymbolLevel::Project);
        self::assertNotNull($activity);
        self::assertTrue($activity->active);
        self::assertSame(1, $activity->rank());
        self::assertSame('rules.coupling.ce.namespace.limits.subtree:Other', $activity->written);
    }

    #[Test]
    public function itCreditsTheLastEffectiveRemovalDespiteALaterNoOp(): void
    {
        $metadata = [new RuleMetadata('coupling.ce', EfferentOptions::class, '', [], true)];
        $layer = static fn(array|false $pair): array => [
            'source' => 'config', 'values' => ['rules' => ['coupling.ce' => ['namespace' => ['selection' => 'all', 'limits' => ['exact:App' => $pair]]]]],
        ];
        $document = ResolvedOptionsFixture::document([
            $layer(['warning' => 3, 'error' => 5]), $layer(false), $layer(false),
        ], AbsolutePath::fromString('/project'), $metadata);
        $ready = ResolvedOptionsFixture::ready(FindingConfiguration::fromDocument($document), $metadata, channels: ResolvedOptionsFixture::universe(
            $metadata,
            ['coupling.ce' => [SymbolLevel::Class_, SymbolLevel::Namespace_, SymbolLevel::Project]],
        ));
        foreach ([SymbolLevel::Namespace_, SymbolLevel::Project] as $level) {
            $activity = $ready->resolvedOptions?->activityOf('coupling.ce', $level);
            self::assertNotNull($activity);
            self::assertFalse($activity->active);
            self::assertSame(1, $activity->rank());
            self::assertSame('rules.coupling.ce.namespace.limits.exact:App: false', $activity->written);
        }
    }

    #[Test]
    public function itRetainsTheEarlierSwitchAndItsSpellingAcrossANullWrite(): void
    {
        $metadata = self::metadata();
        $document = ResolvedOptionsFixture::document([
            ['source' => 'preset', 'values' => ['rules' => [self::PRODUCER => ['report_edges' => false]]]],
            ['source' => 'config', 'values' => ['rules' => [self::PRODUCER => ['report-edges' => null]]]],
        ], AbsolutePath::fromString('/project'), $metadata);
        $ready = self::resolve(FindingConfiguration::fromDocument($document));
        $options = $ready->resolvedOptions;
        self::assertNotNull($options);
        $activity = $options->activityOf(self::PRODUCER, SymbolLevel::Class_);
        self::assertFalse($activity->active);
        self::assertSame('rules.' . self::PRODUCER . '.report_edges: false', $activity->written);
        self::assertSame(ConfigurationSource::Preset, $activity->decidedBy?->origin->source());
        $project = $options->activityOf(self::PRODUCER, SymbolLevel::Project);
        self::assertTrue($project->active);
        self::assertNull($project->decidedBy);
        self::assertNull($project->written);
    }

    #[Test]
    public function itCreditsTheCommandLineWhenItReactivatesTheLevel(): void
    {
        $ready = self::resolve(ResolvedOptionsFixture::authoredConfiguration(
            ['rules' => [self::PRODUCER => ['report-edges' => false]]],
            self::metadata(),
            cliOptions: [self::PRODUCER => ['report-edges' => true]],
        ));
        $activity = $ready->resolvedOptions?->activityOf(self::PRODUCER, SymbolLevel::Class_);
        self::assertNotNull($activity);
        self::assertTrue($activity->active);
        self::assertSame('--rule-opt=' . self::PRODUCER . ':report-edges=true', $activity->written);
        self::assertSame(ConfigurationSource::CommandLine, $activity->decidedBy?->origin->source());
    }

    #[Test]
    public function itRefusesCompetingActivityMechanismsEvenOnAnUngatedLevel(): void
    {
        $ready = self::resolve(FindingConfiguration::none());
        $decision = $ready->enablement?->decisionFor(self::PRODUCER);
        self::assertNotNull($decision);
        $options = new class implements LevelGatedOptionsInterface, ModeGatedOptionsInterface {
            use EnablementOptionsTrait;

            public function __construct(public bool $enabled = true) {}

            public static function acceptedOptionKeys(): RuleOptionKeySet
            {
                return RuleOptionKeySet::of([]);
            }

            public function isMuted(): bool
            {
                return false;
            }

            public function levelSwitch(SymbolLevel $level): ?array
            {
                return null;
            }

            public function getSeverity(int|float $value): ?Severity
            {
                return null;
            }
        };
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('conflicting activity mechanisms');
        OptionActivityResolution::forCell($ready, $decision, $options);
    }

    /** @return list<RuleMetadata> */
    private static function metadata(): array
    {
        return [new RuleMetadata(self::PRODUCER, CircularDependencyOptions::class, '', [], true)];
    }

    private static function resolve(FindingConfiguration $configuration): FindingConfiguration
    {
        $metadata = self::metadata();
        return ResolvedOptionsFixture::ready($configuration, $metadata, channels: ResolvedOptionsFixture::universe(
            $metadata,
            [self::PRODUCER => [SymbolLevel::Project, SymbolLevel::Class_]],
        ));
    }
}
