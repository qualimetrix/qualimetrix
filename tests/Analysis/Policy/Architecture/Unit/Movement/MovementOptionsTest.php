<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Movement;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;
use Qualimetrix\Analysis\Finding\Contract\RuleMetadata;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MembershipChangeOptions;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MembershipChangeRule;
use Qualimetrix\Analysis\Policy\Architecture\Movement\NewDeclarationOptions;
use Qualimetrix\Analysis\Policy\Architecture\Movement\NewDeclarationRule;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;

#[CoversClass(MembershipChangeOptions::class)]
#[CoversClass(NewDeclarationOptions::class)]
final class MovementOptionsTest extends TestCase
{
    private const string MOVES = MembershipChangeRule::NAME;
    private const string ADDED = NewDeclarationRule::NAME;

    #[Test]
    public function itDeclaresIndependentClassEventsWithoutDebtOrNumericalBoundaries(): void
    {
        foreach ([MembershipChangeRule::class, NewDeclarationRule::class] as $rule) {
            self::assertSame(0, \Qualimetrix\Analysis\Finding\Contract\Rule\RuleRemediationMinutesReader::read($rule));
            self::assertSame(ChannelShape::Occurrence, $rule::shape());
            $declarations = $rule::channelDeclarations();
            self::assertSame([$rule::NAME], array_keys($declarations));
            $event = $declarations[$rule::NAME];
            self::assertTrue($event->isChangeEvent());
            self::assertTrue($event->readsRunEvidence);
            self::assertFalse($event->usesProducerWarningBoundary);
            self::assertNull($event->direction);
            self::assertNull($event->judges);
            self::assertSame([SymbolLevel::Class_], $event->levels);
        }
    }

    #[Test]
    public function itRequiresAnExplicitBooleanOptInApartFromProducerEnablement(): void
    {
        foreach ([[], ['report-new' => null], ['report-new' => false], ['enabled' => true]] as $values) {
            $options = NewDeclarationOptions::fromResolved(ResolvedOptionsFixture::values(NewDeclarationOptions::class, $values));
            self::assertTrue($options->isEnabled());
            self::assertSame(['key' => 'report-new', 'enabled' => false], $options->levelSwitch(SymbolLevel::Class_));
            self::assertNull($options->levelSwitch(SymbolLevel::Project));
            self::assertNull($options->getSeverity(1));
        }
        $values = ResolvedOptionsFixture::values(NewDeclarationOptions::class, ['report-new' => true]);
        self::assertSame(Severity::Info, NewDeclarationOptions::fromResolved($values)->getSeverity(1));
        self::assertNull(NewDeclarationOptions::fromResolved($values->withEnabled(false))->getSeverity(1));
        self::assertSame(Severity::Warning, (new MembershipChangeOptions())->getSeverity(1));
        self::assertNull((new MembershipChangeOptions(false))->getSeverity(1));

        self::expectException(ConfigurationRefusal::class);
        self::expectExceptionMessage('rules.fixture.report-new');
        ResolvedOptionsFixture::values(NewDeclarationOptions::class, ['report-new' => 'yes']);
    }

    #[Test]
    public function itKeepsTheActiveSiblingUnderFamilySelectionAndRefusesAnInactiveOnlyRequest(): void
    {
        $metadata = self::metadata();
        $family = self::resolve(ResolvedOptionsFixture::authoredConfiguration([], $metadata, only: ['architecture.*']));
        self::assertTrue($family->enablement?->runs(self::MOVES));
        self::assertFalse($family->enablement->runs(self::ADDED));

        self::expectException(ConfigurationRefusal::class);
        self::expectExceptionMessage('Rule selection is empty');
        self::resolve(ResolvedOptionsFixture::authoredConfiguration([], $metadata, only: [self::ADDED . ':class']));
    }

    #[Test]
    public function itPreservesAnEarlierFalseThroughNullAndCreditsALaterCliOptIn(): void
    {
        $metadata = self::metadata();
        $document = ResolvedOptionsFixture::document([
            ['source' => 'preset', 'values' => ['rules' => [self::ADDED => ['report_new' => false]]]],
            ['source' => 'config', 'values' => ['rules' => [self::ADDED => ['report-new' => null]]]],
        ], AbsolutePath::fromString('/project'), $metadata);
        $ready = self::resolve(FindingConfiguration::fromDocument($document));
        $activity = $ready->resolvedOptions?->activityOf(self::ADDED, SymbolLevel::Class_);
        self::assertNotNull($activity);
        self::assertFalse($activity->active);
        self::assertSame('rules.' . self::ADDED . '.report_new: false', $activity->written);
        self::assertSame(ConfigurationSource::Preset, $activity->decidedBy?->origin->source());

        $ready = self::resolve(ResolvedOptionsFixture::authoredConfiguration(
            ['rules' => [self::ADDED => ['report-new' => false]]],
            $metadata,
            disabled: [self::MOVES],
            cliOptions: [self::ADDED => ['report-new' => true]],
        ));
        self::assertTrue($ready->enablement?->runs(self::ADDED));
        self::assertFalse($ready->enablement->runs(self::MOVES));
        $activity = $ready->resolvedOptions?->activityOf(self::ADDED, SymbolLevel::Class_);
        self::assertNotNull($activity);
        self::assertSame('--rule-opt=' . self::ADDED . ':report-new=true', $activity->written);
        self::assertSame(ConfigurationSource::CommandLine, $activity->decidedBy?->origin->source());
    }

    /** @return list<RuleMetadata> */
    private static function metadata(): array
    {
        return [
            new RuleMetadata(self::MOVES, MembershipChangeOptions::class, '', [], true),
            new RuleMetadata(self::ADDED, NewDeclarationOptions::class, '', [], true),
        ];
    }

    private static function resolve(FindingConfiguration $configuration): FindingConfiguration
    {
        $metadata = self::metadata();
        return ResolvedOptionsFixture::ready($configuration, $metadata, channels: ResolvedOptionsFixture::universe(
            $metadata,
            [self::MOVES => [SymbolLevel::Class_], self::ADDED => [SymbolLevel::Class_]],
        ));
    }
}
