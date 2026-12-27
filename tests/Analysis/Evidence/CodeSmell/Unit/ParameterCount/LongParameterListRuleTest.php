<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Unit\ParameterCount;

use InvalidArgumentException;

use LogicException;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\CodeSmell\ParameterCount\LongParameterListOptions;
use Qualimetrix\Analysis\Evidence\CodeSmell\ParameterCount\LongParameterListRule;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Control\ControlScope;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\CliAliasReader;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;

/**
 * The VO cases here drive the rule from a hand-built MetricBag, so they say
 * nothing about whether the collector ever sets the flag. That half is
 * ParameterCountCollectorTest's, and the seam between them is
 * LongParameterListVoPropagationTest's.
 */
#[CoversClass(LongParameterListRule::class)]
#[CoversClass(LongParameterListOptions::class)]
final class LongParameterListRuleTest extends TestCase
{
    #[Test]
    public function itCountsMeasuredZeroAndDistinguishesMissingPublication(): void
    {
        $infos = [];
        foreach (['Healthy', 'Missing'] as $name) {
            $file = \Qualimetrix\Core\Path\RelativePath::fromString('src/' . $name . '.php');
            $subject = \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of(\Qualimetrix\Core\Symbol\SymbolPath::forMethod('Population', $name, 'run'), $file, \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0)));
            $infos[] = new \Qualimetrix\Core\Symbol\SymbolInfo($subject, $file, 1, \Qualimetrix\Core\Symbol\CallableKind::Method, \Qualimetrix\Core\Symbol\DeclarationPath::of(\Qualimetrix\Core\Symbol\SymbolPath::forClass(($subject)->toSymbolPath()->namespace ?? '', ($subject)->toSymbolPath()->type ?? ''), $file, \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0)));
        }
        $repository = self::createStub(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn($infos);
        $repository->method('getSubject')->willReturnCallback(static fn(\Qualimetrix\Core\Symbol\MetricSubject $subject): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag => $subject->toSymbolPath()->type === 'Healthy' ? (new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag())->with(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName::CODE_SMELL_PARAMETER_COUNT, 0) : new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag());
        $decisions = [];
        foreach (LongParameterListRule::channelDeclarations() as $channel => $declaration) {
            foreach ($declaration->levels as $level) {
                $decisions[] = new \Qualimetrix\Analysis\Finding\Contract\EnablementDecision(new \Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress(LongParameterListRule::NAME, new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel($channel), $level, \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole::Selectable), new \Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision(\Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch::On, \Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission::Direct));
            }
        }
        $session = new \Qualimetrix\Analysis\Finding\Population\PopulationSession((new \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication(new \Qualimetrix\Analysis\Finding\Contract\RuleEnablement($decisions, null)))->publishes(...));
        $rule = new LongParameterListRule(new LongParameterListOptions());
        self::assertSame([], $rule->analyze((new \Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext($repository))->withPopulationTrace($session)));
        self::assertSame(1, $session->freeze()->judgedCount());
        self::assertSame(1, $session->freeze()->unjudgedCount());
        self::assertSame('callable', $session->freeze()->abstentions()[0]->unit);
        self::assertStringContainsString('Missing', $session->freeze()->abstentions()[0]->examples[0]);
    }

    #[Test]
    public function itGetName(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions());

        self::assertSame('code-smell.long-parameter-list', $rule->getName());
    }

    #[Test]
    public function itGetDescription(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions());

        self::assertSame('Checks number of parameters per method', $rule::getDescription());
    }

    #[Test]
    public function itGetOptionsClass(): void
    {
        self::assertSame(LongParameterListOptions::class, LongParameterListRule::getOptionsClass());
    }

    #[Test]
    public function itGetCliAliases(): void
    {
        self::assertSame(
            [
                'long-parameter-list-warning' => 'warning',
                'long-parameter-list-error' => 'error',
                'long-parameter-list-vo-warning' => 'vo-warning',
                'long-parameter-list-vo-error' => 'vo-error',
            ],
            CliAliasReader::read(LongParameterListRule::class),
        );
    }

    #[Test]
    public function itConstructorRejectsWrongOptionsType(): void
    {
        self::expectException(InvalidArgumentException::class);

        new LongParameterListRule(new class implements \Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface {
            public static function fromResolved(ResolvedRuleOptionValues $config): static
            {
                return new static();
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
        });
    }

    #[Test]
    public function itAnalyzeDisabledReturnsEmpty(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions(enabled: false));

        $repository = $this->createMock(MetricRepositoryInterface::class);
        $repository->expects(self::never())->method('allCallables');

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itBelowWarningThreshold(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions(warning: 4, error: 6));

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'create');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Service/UserService.php', 10);

        $metricBag = (new MetricBag())->with('code-smell.parameter-count', 3);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itAtWarningThreshold(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions(warning: 4, error: 6));

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'create');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Service/UserService.php', 10);

        $metricBag = (new MetricBag())->with('code-smell.parameter-count', 4);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame('Method has 4 parameters, reaches threshold of 4.', $findings[0]->message);
        self::assertSame('Check whether callers pass the same arguments together before grouping them.', $findings[0]->recommendation);
        self::assertSame(4, $findings[0]->metricValue);
        self::assertSame('code-smell.long-parameter-list', $findings[0]->ruleName);
        self::assertSame('code-smell.long-parameter-list', $findings[0]->code);
    }

    #[Test]
    public function itAtErrorThreshold(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions(warning: 4, error: 6));

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'create');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Service/UserService.php', 10);

        $metricBag = (new MetricBag())->with('code-smell.parameter-count', 6);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
        self::assertSame('Method has 6 parameters, reaches threshold of 6.', $findings[0]->message);
    }

    #[Test]
    public function itAboveErrorThreshold(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions(warning: 4, error: 6));

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'create');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Service/UserService.php', 10);

        $metricBag = (new MetricBag())->with('code-smell.parameter-count', 8);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
        self::assertSame(8, $findings[0]->metricValue);
    }

    #[DataProvider('thresholdDataProvider')]
    #[Test]
    public function itThresholdBoundaries(
        int $parameterCount,
        int $warning,
        int $error,
        ?Severity $expectedSeverity,
    ): void {
        $rule = new LongParameterListRule(new LongParameterListOptions(warning: $warning, error: $error));

        $symbolPath = SymbolPath::forMethod('App\Test', 'TestClass', 'testMethod');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'test.php', 10);

        $metricBag = (new MetricBag())->with('code-smell.parameter-count', $parameterCount);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        if ($expectedSeverity === null) {
            self::assertCount(0, $findings);
        } else {
            self::assertCount(1, $findings);
            self::assertSame($expectedSeverity, $findings[0]->severity);
        }
    }

    /**
     * @return iterable<string, array{int, int, int, ?Severity}>
     */
    public static function thresholdDataProvider(): iterable
    {
        yield 'below warning' => [3, 4, 6, null];
        yield 'at warning' => [4, 4, 6, Severity::Warning];
        yield 'above warning, below error' => [5, 4, 6, Severity::Warning];
        yield 'at error' => [6, 4, 6, Severity::Error];
        yield 'above error' => [8, 4, 6, Severity::Error];
    }

    #[Test]
    public function itOptionsFromArrayDefaults(): void
    {
        $options = LongParameterListOptions::fromResolved(ResolvedOptionsFixture::values(LongParameterListOptions::class, ['enabled' => true]));

        self::assertTrue($options->isEnabled());
        self::assertSame(4, $options->warning);
        self::assertSame(6, $options->error);
    }

    #[Test]
    public function itOptionsFromArrayCustomValues(): void
    {
        $options = LongParameterListOptions::fromResolved(ResolvedOptionsFixture::values(LongParameterListOptions::class, [
            'enabled' => true,
            'warning' => 3,
            'error' => 5,
        ]));

        self::assertTrue($options->isEnabled());
        self::assertSame(3, $options->warning);
        self::assertSame(5, $options->error);
    }

    #[Test]
    public function itUsesConstructorDefaultsForAnEmptyBodyAndHonoursExplicitDisablement(): void
    {
        self::assertEquals(new LongParameterListOptions(), LongParameterListOptions::fromResolved(ResolvedOptionsFixture::values(LongParameterListOptions::class, [])));
        self::assertFalse(LongParameterListOptions::fromResolved(ResolvedOptionsFixture::values(LongParameterListOptions::class, ['enabled' => false]))->isEnabled());
    }

    // -- VO Constructor Tests ------------------------------------------------

    #[Test]
    public function itOptionsDefaultVoThresholds(): void
    {
        $options = new LongParameterListOptions();

        self::assertSame(8, $options->voWarning);
        self::assertSame(12, $options->voError);
    }

    #[Test]
    public function itOptionsFromArrayVoThresholds(): void
    {
        $options = LongParameterListOptions::fromResolved(ResolvedOptionsFixture::values(LongParameterListOptions::class, [
            'warning' => 4,
            'error' => 6,
            'vo-warning' => 10,
            'vo-error' => 15,
        ]));

        self::assertSame(10, $options->voWarning);
        self::assertSame(15, $options->voError);
    }

    #[Test]
    public function itOptionsFromArrayVoDefaultsWhenNotSpecified(): void
    {
        $options = LongParameterListOptions::fromResolved(ResolvedOptionsFixture::values(LongParameterListOptions::class, [
            'warning' => 3,
            'error' => 5,
        ]));

        self::assertSame(8, $options->voWarning);
        self::assertSame(12, $options->voError);
    }

    #[Test]
    public function itGetVoSeverityBelowWarning(): void
    {
        $options = new LongParameterListOptions(voWarning: 8, voError: 12);

        self::assertNull($options->forValueObjectConstructor()->getSeverity(7));
    }

    #[Test]
    public function itGetVoSeverityAtWarning(): void
    {
        $options = new LongParameterListOptions(voWarning: 8, voError: 12);

        self::assertSame(Severity::Warning, $options->forValueObjectConstructor()->getSeverity(8));
    }

    #[Test]
    public function itGetVoSeverityBetweenWarningAndError(): void
    {
        $options = new LongParameterListOptions(voWarning: 8, voError: 12);

        self::assertSame(Severity::Warning, $options->forValueObjectConstructor()->getSeverity(10));
    }

    #[Test]
    public function itGetVoSeverityAtError(): void
    {
        $options = new LongParameterListOptions(voWarning: 8, voError: 12);

        self::assertSame(Severity::Error, $options->forValueObjectConstructor()->getSeverity(12));
    }

    #[Test]
    public function itVoConstructorBelowVoThresholdNoFinding(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions(
            warning: 4,
            error: 6,
            voWarning: 8,
            voError: 12,
        ));

        $symbolPath = SymbolPath::forMethod('App\Dto', 'UserDto', '__construct');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Dto/UserDto.php', 10);

        // 7 params in VO constructor — below vo-warning=8, but above regular warning=4
        $metricBag = (new MetricBag())
            ->with('code-smell.parameter-count', 7)
            ->with('code-smell.is-vo-constructor', 1);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itVoConstructorAtVoWarningThreshold(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions(
            warning: 4,
            error: 6,
            voWarning: 8,
            voError: 12,
        ));

        $symbolPath = SymbolPath::forMethod('App\Dto', 'UserDto', '__construct');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Dto/UserDto.php', 10);

        $metricBag = (new MetricBag())
            ->with('code-smell.parameter-count', 8)
            ->with('code-smell.is-vo-constructor', 1);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertStringContainsString('VO constructor', $findings[0]->message);
        self::assertStringContainsString('promoted parameters', $findings[0]->message);
        self::assertSame(8, $findings[0]->metricValue);
        self::assertSame(8, $findings[0]->threshold);
    }

    #[Test]
    public function itVoConstructorAtVoErrorThreshold(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions(
            warning: 4,
            error: 6,
            voWarning: 8,
            voError: 12,
        ));

        $symbolPath = SymbolPath::forMethod('App\Dto', 'UserDto', '__construct');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Dto/UserDto.php', 10);

        $metricBag = (new MetricBag())
            ->with('code-smell.parameter-count', 13)
            ->with('code-smell.is-vo-constructor', 1);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
        self::assertStringContainsString('VO constructor', $findings[0]->message);
        self::assertSame(13, $findings[0]->metricValue);
        self::assertSame(12, $findings[0]->threshold);
    }

    #[Test]
    public function itLeavesAnInjectionConstructorToConstructorOverinjection(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions(warning: 4, error: 6, voWarning: 8, voError: 12));
        $constructor = $this->exactDeclarationInfo(SymbolPath::forMethod('App\Service', 'UserService', '__construct'), 'src/Service/UserService.php', 10);
        $method = $this->exactDeclarationInfo(SymbolPath::forMethod('App\Service', 'UserService', 'run'), 'src/Service/UserService.php', 20);
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$constructor, $method]);
        $repository->method('getSubject')->willReturnCallback(static function (MetricSubject $subject): MetricBag {
            $metrics = (new MetricBag())->with('code-smell.parameter-count', 7);

            return $subject->toSymbolPath()->member === '__construct'
                ? $metrics->with('code-smell.is-injection-constructor', 1)
                : $metrics;
        });
        $session = $this->populationSession();

        $findings = $rule->analyze((new AnalysisContext($repository))->withPopulationTrace($session));

        self::assertCount(1, $findings);
        self::assertSame($method->subject, $findings[0]->subject);
        self::assertStringContainsString('Method has 7 parameters', $findings[0]->message);
        $abstentions = $session->freeze()->abstentions();
        self::assertCount(1, $abstentions);
        self::assertSame('injection-constructor', $abstentions[0]->gate);
        self::assertStringStartsWith('The constructor is owned by code-smell.constructor-overinjection.', $abstentions[0]->reason);
        self::assertStringContainsString('UserService', $abstentions[0]->examples[0]);
    }

    #[Test]
    public function itKeepsJudgingAValueObjectConstructorBesideTheInjectionGate(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions(warning: 4, error: 6, voWarning: 8, voError: 12));
        $info = $this->exactDeclarationInfo(SymbolPath::forMethod('App\Dto', 'Fields', '__construct'), 'src/Dto/Fields.php', 10);
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$info]);
        $repository->method('getSubject')->willReturn((new MetricBag())->with('code-smell.parameter-count', 9)->with('code-smell.is-vo-constructor', 1));

        $findings = $rule->analyze((new AnalysisContext($repository))->withPopulationTrace($this->populationSession()));

        self::assertCount(1, $findings);
        self::assertStringContainsString('VO constructor has 9 promoted parameters', $findings[0]->message);
    }

    #[Test]
    public function itJudgesAConstructorWithoutTheInjectionFlagByTheStandardThresholds(): void
    {
        $rule = new LongParameterListRule(new LongParameterListOptions(
            warning: 4,
            error: 6,
            voWarning: 8,
            voError: 12,
        ));

        // A global function named __construct has no class context, so the collector publishes no flag for it.
        $symbolPath = SymbolPath::forGlobalFunction('App', '__construct');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/functions.php', 10);

        $metricBag = (new MetricBag())
            ->with('code-smell.parameter-count', 5);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertStringContainsString('Function has 5 parameters', $findings[0]->message);
        self::assertSame(4, $findings[0]->threshold);
    }

    #[Test]
    public function itGetCliAliasesIncludesVoOptions(): void
    {
        $aliases = CliAliasReader::read(LongParameterListRule::class);

        self::assertArrayHasKey('long-parameter-list-vo-warning', $aliases);
        self::assertArrayHasKey('long-parameter-list-vo-error', $aliases);
        self::assertSame('vo-warning', $aliases['long-parameter-list-vo-warning']);
        self::assertSame('vo-error', $aliases['long-parameter-list-vo-error']);
    }

    #[DataProvider('voThresholdDataProvider')]
    #[Test]
    public function itVoThresholdBoundaries(
        int $parameterCount,
        int $voWarning,
        int $voError,
        ?Severity $expectedSeverity,
    ): void {
        $rule = new LongParameterListRule(new LongParameterListOptions(
            warning: 4,
            error: 6,
            voWarning: $voWarning,
            voError: $voError,
        ));

        $symbolPath = SymbolPath::forMethod('App\Dto', 'TestDto', '__construct');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'test.php', 10);

        $metricBag = (new MetricBag())
            ->with('code-smell.parameter-count', $parameterCount)
            ->with('code-smell.is-vo-constructor', 1);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        if ($expectedSeverity === null) {
            self::assertCount(0, $findings);
        } else {
            self::assertCount(1, $findings);
            self::assertSame($expectedSeverity, $findings[0]->severity);
        }
    }

    /**
     * @return iterable<string, array{int, int, int, ?Severity}>
     */
    public static function voThresholdDataProvider(): iterable
    {
        yield 'vo below warning' => [7, 8, 12, null];
        yield 'vo at warning' => [8, 8, 12, Severity::Warning];
        yield 'vo above warning, below error' => [10, 8, 12, Severity::Warning];
        yield 'vo at error' => [12, 8, 12, Severity::Error];
        yield 'vo above error' => [15, 8, 12, Severity::Error];
    }

    // -- Threshold shorthand tests (regression for VO reuse bug) ----------------

    #[Test]
    public function itThresholdShorthandKeepsVoDefaults(): void
    {
        $options = LongParameterListOptions::fromResolved(ResolvedOptionsFixture::values(LongParameterListOptions::class, [
            'threshold' => 5,
        ]));

        self::assertTrue($options->isEnabled());
        self::assertSame(5, $options->warning);
        self::assertSame(5, $options->error);
        // VO thresholds must remain at defaults, not be overwritten by 'threshold'
        self::assertSame(8, $options->voWarning);
        self::assertSame(12, $options->voError);
    }

    #[Test]
    public function itThresholdShorthandWithExplicitVoWarning(): void
    {
        $options = LongParameterListOptions::fromResolved(ResolvedOptionsFixture::values(LongParameterListOptions::class, [
            'threshold' => 5,
            'vo-warning' => 10,
        ]));

        self::assertSame(5, $options->warning);
        self::assertSame(5, $options->error);
        self::assertSame(10, $options->voWarning);
        self::assertSame(12, $options->voError);
    }

    #[Test]
    public function itVoThresholdShorthand(): void
    {
        $options = LongParameterListOptions::fromResolved(ResolvedOptionsFixture::values(LongParameterListOptions::class, [
            'threshold' => 5,
            'vo-threshold' => 10,
        ]));

        self::assertSame(5, $options->warning);
        self::assertSame(5, $options->error);
        self::assertSame(10, $options->voWarning);
        self::assertSame(10, $options->voError);
    }

    #[Test]
    public function itThresholdShorthandCannotMixWithVoWarningAndVoThreshold(): void
    {
        self::expectException(ConfigurationRefusal::class);

        LongParameterListOptions::fromResolved(ResolvedOptionsFixture::values(LongParameterListOptions::class, [
            'vo-threshold' => 10,
            'vo-warning' => 8,
        ]));
    }

    /**
     * Regression: `RuleOptionsFactory` (config-file keys) and
     * `RuleOptionsParser` (`--rule-opt` keys) both normalize kebab-case
     * option names to camelCase before they reach fromArray(). The
     * `vo-warning`/`vo-error`/`vo-threshold` options must therefore also be
     * recognized in their camelCase form, not just the kebab-case primary
     * spelling already covered by {@see itOptionsFromArrayVoThresholds()} and
     * {@see itVoThresholdShorthand()}.
     */
    #[Test]
    public function itAcceptsCamelCaseVoWarningAndVoError(): void
    {
        $options = LongParameterListOptions::fromResolved(ResolvedOptionsFixture::values(LongParameterListOptions::class, [
            'warning' => 4,
            'error' => 6,
            'voWarning' => 10,
            'voError' => 15,
        ]));

        self::assertSame(10, $options->voWarning);
        self::assertSame(15, $options->voError);
    }

    #[Test]
    public function itAcceptsCamelCaseVoThresholdShorthand(): void
    {
        $options = LongParameterListOptions::fromResolved(ResolvedOptionsFixture::values(LongParameterListOptions::class, [
            'threshold' => 5,
            'voThreshold' => 10,
        ]));

        self::assertSame(5, $options->warning);
        self::assertSame(5, $options->error);
        self::assertSame(10, $options->voWarning);
        self::assertSame(10, $options->voError);
    }

    #[DataProvider('voLocalThresholdOverrideCases')]
    #[Test]
    public function itAppliesLocalThresholdOverridesToVoConstructorThresholds(
        int $parameterCount,
        ?Severity $expectedSeverity,
        ?int $expectedThreshold,
    ): void {
        $file = RelativePath::fromString('src/Dto/UserDto.php');
        $symbolInfo = $this->exactDeclarationInfo(SymbolPath::forMethod('App\\Dto', 'UserDto', '__construct'), $file->value(), 10);
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$symbolInfo]);
        $repository->method('getSubject')->willReturn(
            (new MetricBag())
                ->with('code-smell.parameter-count', $parameterCount)
                ->with('code-smell.is-vo-constructor', 1),
        );
        $context = new AnalysisContext(
            metrics: $repository,
            thresholdOverrides: [
                $file->value() => [
                    new ThresholdOverride(
                        'code-smell.long-parameter-list',
                        5,
                        7,
                        1,
                        $symbolInfo->subject ?? throw new LogicException('Exact subject is required'),
                        ControlScope::Callable,
                        20,
                    ),
                ],
            ],
        );

        $findings = (new LongParameterListRule(
            new LongParameterListOptions(warning: 3, error: 4, voWarning: 8, voError: 12),
        ))->analyze($context);

        if ($expectedSeverity === null) {
            self::assertSame([], $findings);

            return;
        }

        self::assertCount(1, $findings);
        self::assertSame($expectedSeverity, $findings[0]->severity);
        self::assertSame($expectedThreshold, $findings[0]->threshold);
    }

    /**
     * @return iterable<string, array{int, ?Severity, ?int}>
     */
    public static function voLocalThresholdOverrideCases(): iterable
    {
        yield 'below local warning' => [4, null, null];
        yield 'at local warning' => [5, Severity::Warning, 5];
        yield 'at local error' => [7, Severity::Error, 7];
    }

    #[Test]
    public function itKeepsRegularThresholdOverridesOnTheRegularBranch(): void
    {
        $file = RelativePath::fromString('src/Service/UserService.php');
        $symbolInfo = $this->exactDeclarationInfo(SymbolPath::forMethod('App\\Service', 'UserService', 'create'), $file->value(), 10);
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$symbolInfo]);
        $repository->method('getSubject')->willReturn((new MetricBag())->with('code-smell.parameter-count', 5));
        $context = new AnalysisContext(
            metrics: $repository,
            thresholdOverrides: [
                $file->value() => [
                    new ThresholdOverride(
                        'code-smell.long-parameter-list',
                        5,
                        7,
                        1,
                        $symbolInfo->subject ?? throw new LogicException('Exact subject is required'),
                        ControlScope::Callable,
                        20,
                    ),
                ],
            ],
        );

        $findings = (new LongParameterListRule(
            new LongParameterListOptions(warning: 3, error: 4, voWarning: 8, voError: 12),
        ))->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame(5, $findings[0]->threshold);
        self::assertStringStartsWith('Method has 5 parameters', $findings[0]->message);
    }

    #[Test]
    public function itBindsTheFindingAndThresholdControlToTheExactCallableDeclaration(): void
    {
        $file = RelativePath::fromString('src/Service/UserService.php');
        $logical = SymbolPath::forMethod('App\\Service', 'UserService', 'create');
        $controlled = new SymbolInfo(
            MetricSubject::declaration(DeclarationPath::of($logical, $file, DeclarationOrdinal::fromRank(0))),
            $file,
            10,
        );
        $uncontrolled = new SymbolInfo(
            MetricSubject::declaration(DeclarationPath::of($logical, $file, DeclarationOrdinal::fromRank(1))),
            $file,
            20,
        );

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$controlled, $uncontrolled]);
        $repository->method('getSubject')->willReturn((new MetricBag())->with('code-smell.parameter-count', 5));
        $context = new AnalysisContext(
            metrics: $repository,
            thresholdOverrides: [
                $file->value() => [
                    new ThresholdOverride(
                        'code-smell.long-parameter-list',
                        6,
                        7,
                        1,
                        $controlled->subject ?? throw new LogicException('Exact subject is required'),
                        ControlScope::Callable,
                        20,
                    ),
                ],
            ],
        );

        $findings = (new LongParameterListRule(
            new LongParameterListOptions(warning: 4, error: 6),
        ))->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(
            $uncontrolled->subject?->toCanonical(),
            $findings[0]->subject->toCanonical(),
        );
    }

    #[Test]
    public function itPreservesCallableOrderAcrossRegularAndVoProjections(): void
    {
        $regular = $this->exactDeclarationInfo(
            SymbolPath::forMethod('App\\Service', 'UserService', 'create'),
            'src/Service/UserService.php',
            10,
        );
        $vo = $this->exactDeclarationInfo(
            SymbolPath::forMethod('App\\Dto', 'UserDto', '__construct'),
            'src/Dto/UserDto.php',
            20,
        );
        $regularSubject = $regular->subject ?? throw new LogicException('Exact regular subject is required');
        $voSubject = $vo->subject ?? throw new LogicException('Exact VO subject is required');

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$regular, $vo]);
        $repository->method('getSubject')->willReturnCallback(
            static fn(MetricSubject $subject): MetricBag => $subject->toCanonical() === $regularSubject->toCanonical()
                ? (new MetricBag())->with('code-smell.parameter-count', 4)
                : (new MetricBag())->with('code-smell.parameter-count', 8)->with('code-smell.is-vo-constructor', 1),
        );

        $findings = (new LongParameterListRule(new LongParameterListOptions()))
            ->analyze(new AnalysisContext($repository));

        self::assertCount(2, $findings);
        self::assertSame($regularSubject->toCanonical(), $findings[0]->subject->toCanonical());
        self::assertSame('Method has 4 parameters, reaches threshold of 4.', $findings[0]->message);
        self::assertSame(4, $findings[0]->threshold);
        self::assertSame($voSubject->toCanonical(), $findings[1]->subject->toCanonical());
        self::assertSame('VO constructor has 8 promoted parameters, reaches threshold of 8.', $findings[1]->message);
        self::assertSame('Each promoted parameter declares a property. Check whether these fields describe one value.', $findings[1]->recommendation);
        self::assertSame(8, $findings[1]->threshold);
    }

    private function populationSession(): \Qualimetrix\Analysis\Finding\Population\PopulationSession
    {
        $decisions = [];
        foreach (LongParameterListRule::channelDeclarations() as $channel => $declaration) {
            foreach ($declaration->levels as $level) {
                $decisions[] = new \Qualimetrix\Analysis\Finding\Contract\EnablementDecision(new \Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress(LongParameterListRule::NAME, new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel($channel), $level, \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole::Selectable), new \Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision(\Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch::On, \Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission::Direct));
            }
        }

        return new \Qualimetrix\Analysis\Finding\Population\PopulationSession((new \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication(new \Qualimetrix\Analysis\Finding\Contract\RuleEnablement($decisions, null)))->publishes(...));
    }

    private function exactDeclarationInfo(SymbolPath $symbolPath, string $file, int $line): SymbolInfo
    {
        $relativePath = RelativePath::fromString($file);

        return new SymbolInfo(
            MetricSubject::declaration(DeclarationPath::of($symbolPath, $relativePath, DeclarationOrdinal::fromRank(0))),
            $relativePath,
            $line,
        );
    }
}
