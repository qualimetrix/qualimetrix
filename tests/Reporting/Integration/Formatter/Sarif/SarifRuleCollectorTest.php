<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Integration\Formatter\Sarif;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPresentationInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Reporting\Formatter\Sarif\SarifRuleCollector;

/**
 * The old version of this test asserted the collector's `match` table
 * against finding codes the product never emitted (the code carried the level
 * then, so `complexity.ccn` named nothing), so it validated the table
 * against itself. This version drives the collector against codes the real
 * container's {@see ChannelPresentationInterface} actually resolves. The
 * integration coverage sweeps every channel of the real universe.
 */
#[CoversClass(SarifRuleCollector::class)]
final class SarifRuleCollectorTest extends TestCase
{
    private SarifRuleCollector $collector;

    protected function setUp(): void
    {
        $presentation = (new ContainerFactory())->create()->get(ChannelPresentationInterface::class);
        \assert($presentation instanceof ChannelPresentationInterface);

        $this->collector = new SarifRuleCollector($presentation);
    }

    // --- collectRules ---

    #[Test]
    public function itCollectsRulesFromEmptyFindings(): void
    {
        self::assertSame([], $this->collector->collectRules([]));
    }

    #[Test]
    public function itCollectsRulesWithCorrectStructure(): void
    {
        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 10),
            symbolPath: SymbolPath::forClass('App', 'Service'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Too complex',
            severity: Severity::Warning,
        );

        $rules = $this->collector->collectRules([$finding]);

        self::assertCount(1, $rules);
        $rule = $rules[0];

        self::assertSame('complexity.ccn', $rule['id']);
        self::assertSame('Complexity Ccn', $rule['name']);
        self::assertArrayHasKey('text', $rule['shortDescription']);
        self::assertSame('Checks cyclomatic complexity at callable and class levels', $rule['shortDescription']['text']);
        self::assertArrayHasKey('text', $rule['fullDescription']);
        self::assertSame('https://qualimetrix.dev/rules/complexity/', $rule['helpUri']);
        self::assertSame('warning', $rule['defaultConfiguration']['level']);
    }

    #[Test]
    public function itDeduplicatesRulesByCode(): void
    {
        $v1 = self::finding(
            location: new Location(RelativePath::fromString('a.php'), 1),
            symbolPath: SymbolPath::forFile(RelativePath::fromString('a.php')),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Too complex',
            severity: Severity::Warning,
        );

        $v2 = self::finding(
            location: new Location(RelativePath::fromString('b.php'), 5),
            symbolPath: SymbolPath::forFile(RelativePath::fromString('b.php')),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Also too complex',
            severity: Severity::Warning,
        );

        $rules = $this->collector->collectRules([$v1, $v2]);

        self::assertCount(1, $rules);
    }

    #[Test]
    public function itCollectsMultipleDistinctRuleCodes(): void
    {
        $v1 = self::finding(
            location: new Location(RelativePath::fromString('a.php'), 1),
            symbolPath: SymbolPath::forFile(RelativePath::fromString('a.php')),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Complex',
            severity: Severity::Warning,
        );

        $v2 = self::finding(
            location: new Location(RelativePath::fromString('b.php'), 1),
            symbolPath: SymbolPath::forFile(RelativePath::fromString('b.php')),
            ruleName: 'size.class-count',
            code: 'size.class-count',
            message: 'Too many classes',
            severity: Severity::Error,
        );

        $rules = $this->collector->collectRules([$v1, $v2]);

        self::assertCount(2, $rules);
        $ids = array_column($rules, 'id');
        self::assertContains('complexity.ccn', $ids);
        self::assertContains('size.class-count', $ids);
    }

    #[Test]
    public function itPromotesRulesToErrorSeverity(): void
    {
        $warning = self::finding(
            location: new Location(RelativePath::fromString('a.php'), 1),
            symbolPath: SymbolPath::forFile(RelativePath::fromString('a.php')),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Complex',
            severity: Severity::Warning,
        );

        $error = self::finding(
            location: new Location(RelativePath::fromString('b.php'), 1),
            symbolPath: SymbolPath::forFile(RelativePath::fromString('b.php')),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Very complex',
            severity: Severity::Error,
        );

        $rules = $this->collector->collectRules([$warning, $error]);

        self::assertCount(1, $rules);
        self::assertSame('error', $rules[0]['defaultConfiguration']['level']);
    }

    /**
     * Two channels of one producer keep distinct descriptors. The example used
     * to be `coupling.cbo`'s two levels; a level is not a channel any more, so
     * it is the layer policy's own two channels instead — the mechanism the
     * test is about (one producer, several names) is unchanged.
     */
    #[Test]
    public function itGivesTwoChannelsOfOneProducerDistinctIds(): void
    {
        $violation = self::finding(
            location: new Location(RelativePath::fromString('a.php'), 1),
            symbolPath: SymbolPath::forClass('App', 'Service'),
            ruleName: 'architecture.layer-violation',
            code: 'architecture.layer-violation',
            message: 'Forbidden dependency',
            severity: Severity::Warning,
        );

        $coverage = self::finding(
            location: new Location(RelativePath::fromString('a.php'), 1),
            symbolPath: SymbolPath::forProject(),
            ruleName: 'architecture.coverage-gap',
            code: 'architecture.coverage-gap',
            message: 'Uncovered classes',
            severity: Severity::Warning,
        );

        $rules = $this->collector->collectRules([$violation, $coverage]);

        self::assertCount(2, $rules);
        $ids = array_column($rules, 'id');
        self::assertContains('architecture.layer-violation', $ids);
        self::assertContains('architecture.coverage-gap', $ids);
    }

    /**
     * The two levels of one channel are one descriptor: the SARIF rule table
     * is keyed by the channel, and a level is a property of each result rather
     * than of the rule it was reported on.
     */
    #[Test]
    public function itGivesTheTwoLevelsOfOneChannelASingleDescriptor(): void
    {
        $namespaceLevel = self::finding(
            location: new Location(RelativePath::fromString('a.php'), 1),
            symbolPath: SymbolPath::forNamespace('App'),
            ruleName: 'coupling.cbo',
            code: 'coupling.cbo',
            message: 'Too coupled',
            severity: Severity::Warning,
        );

        $classLevel = self::finding(
            location: new Location(RelativePath::fromString('a.php'), 1),
            symbolPath: SymbolPath::forClass('App', 'Service'),
            ruleName: 'coupling.cbo',
            code: 'coupling.cbo',
            message: 'Too coupled',
            severity: Severity::Warning,
        );

        $rules = $this->collector->collectRules([$namespaceLevel, $classLevel]);

        self::assertCount(1, $rules);
        self::assertSame('coupling.cbo', $rules[0]['id']);
    }

    // --- formatRuleName ---

    #[Test]
    public function itFormatsRuleNameConvertingDotSeparated(): void
    {
        self::assertSame('Complexity Ccn', $this->collector->formatRuleName('complexity.ccn'));
    }

    #[Test]
    public function itFormatsRuleNameConvertingKebabCase(): void
    {
        self::assertSame('Code Smell Long Parameter List', $this->collector->formatRuleName('code-smell.long-parameter-list'));
    }

    #[Test]
    public function itFormatsRuleNameHandlingSingleWord(): void
    {
        self::assertSame('Custom', $this->collector->formatRuleName('custom'));
    }

    // --- getRuleDescription ---

    #[Test]
    public function itReturnsDescriptionsForKnownChannelsFromTheRealPresentation(): void
    {
        self::assertSame(
            'Checks cyclomatic complexity at callable and class levels',
            $this->collector->getRuleDescription('complexity.ccn'),
        );
        self::assertSame(
            'Detects circular dependencies between classes. For declared layer boundaries, see architecture.layer-violation.',
            $this->collector->getRuleDescription('architecture.circular-dependency'),
        );
        self::assertSame(
            'Checks dependencies between declared layers against the allow list. For class cycles, see architecture.circular-dependency.',
            $this->collector->getRuleDescription('architecture.layer-violation'),
        );
        self::assertSame(
            'Detects duplicated code blocks',
            $this->collector->getRuleDescription('duplication.clone'),
        );
        self::assertSame(
            'Checks the parameter count of constructors outside the value-object rule',
            $this->collector->getRuleDescription('code-smell.constructor-overinjection'),
        );
    }

    #[Test]
    public function itFallsBackForACodeNoChannelCarries(): void
    {
        $description = $this->collector->getRuleDescription('custom.my-rule');
        self::assertSame('Custom my rule', $description);
    }

    /**
     * Demonstrates the fallback's own discriminating power: an
     * empty `ComputedMetricDefinition::$description` resolves to `null` per
     * {@see ChannelPresentationInterface}'s own contract — indistinguishable
     * here from "no channel at all" — so the collector must fall back rather
     * than surface a blank string as if it were a legitimate answer.
     */
    #[Test]
    public function itFallsBackWhenThePresentationResolvesToNull(): void
    {
        $blank = self::createStub(ChannelPresentationInterface::class);
        $blank->method('presentationFor')->willReturn(null);

        $collector = new SarifRuleCollector($blank);

        self::assertSame('Health cohesion', $collector->getRuleDescription('health.cohesion'));
        self::assertSame(SarifRuleCollector::FALLBACK_HELP_URI, $collector->getHelpUri('health.cohesion'));
    }

    // --- getHelpUri ---

    #[Test]
    public function itReturnsHelpUriForKnownChannelsFromTheRealPresentation(): void
    {
        self::assertSame('https://qualimetrix.dev/rules/complexity/', $this->collector->getHelpUri('complexity.ccn'));
        self::assertSame('https://qualimetrix.dev/rules/coupling/', $this->collector->getHelpUri('coupling.cbo'));
        self::assertSame('https://qualimetrix.dev/rules/cohesion/', $this->collector->getHelpUri('cohesion.lcom'));
        self::assertSame('https://qualimetrix.dev/rules/code-smell/', $this->collector->getHelpUri('code-smell.empty-catch'));
        self::assertSame('https://qualimetrix.dev/rules/security/', $this->collector->getHelpUri('security.sql-injection'));
        // The historical defect this plan removes: `duplication.*` no longer
        // resolves to the `architecture/` page.
        self::assertSame('https://qualimetrix.dev/rules/duplication/', $this->collector->getHelpUri('duplication.clone'));
    }

    #[Test]
    public function itFallsBackToRepositoryUrlForHelpUri(): void
    {
        self::assertSame(SarifRuleCollector::FALLBACK_HELP_URI, $this->collector->getHelpUri('unknown.rule'));
    }

    #[Test]
    public function itFallsBackHelpUriWhenNoDot(): void
    {
        self::assertSame(SarifRuleCollector::FALLBACK_HELP_URI, $this->collector->getHelpUri('norule'));
    }

    // --- mapLevel ---

    #[Test]
    public function itMapsErrorLevel(): void
    {
        self::assertSame('error', $this->collector->mapLevel(Severity::Error));
    }

    #[Test]
    public function itMapsWarningLevel(): void
    {
        self::assertSame('warning', $this->collector->mapLevel(Severity::Warning));
    }

    /**
     * Builds a finding fixture with an explicit declaration or aggregate
     * subject, preserving the production contract without hiding it behind a
     * legacy fallback.
     *
     * @param list<\Qualimetrix\Analysis\Finding\Contract\Location> $relatedLocations
     */
    private static function finding(
        \Qualimetrix\Analysis\Finding\Contract\Location $location,
        \Qualimetrix\Core\Symbol\SymbolPath $symbolPath,
        string $ruleName,
        string $code,
        string $message,
        \Qualimetrix\Analysis\Finding\Contract\Severity $severity,
        int|float|null $metricValue = null,
        array $relatedLocations = [],
        ?string $recommendation = null,
        int|float|null $threshold = null,
        ?\Qualimetrix\Core\Symbol\SymbolPath $dependencyTarget = null,
        ?\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType $dependencyType = null,
        ?\Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel $acceptedLevel = null,
        ?\Qualimetrix\Analysis\Finding\Contract\OccurrenceKey $occurrenceKey = null,
        ?\Qualimetrix\Core\Symbol\MetricSubject $subject = null,
    ): Finding {
        $subject ??= match ($symbolPath->getType()) {
            \Qualimetrix\Core\Symbol\SymbolType::File,
            \Qualimetrix\Core\Symbol\SymbolType::Namespace_,
            \Qualimetrix\Core\Symbol\SymbolType::Project => \Qualimetrix\Core\Symbol\MetricSubject::aggregate($symbolPath),
            default => \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of($symbolPath, $location->file ?? \Qualimetrix\Core\Path\RelativePath::fromString('tests/Reporting/fixture.php'), \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0))),
        };

        return new Finding(
            location: $location,
            subject: $subject,
            symbolPath: $symbolPath,
            ruleName: $ruleName,
            code: $code,
            message: $message,
            severity: $severity,
            metricValue: $metricValue,
            relatedLocations: $relatedLocations,
            recommendation: $recommendation,
            threshold: $threshold,
            dependencyTarget: $dependencyTarget,
            dependencyType: $dependencyType,
            acceptedLevel: $acceptedLevel,
            occurrenceKey: $occurrenceKey,
        );
    }
}
