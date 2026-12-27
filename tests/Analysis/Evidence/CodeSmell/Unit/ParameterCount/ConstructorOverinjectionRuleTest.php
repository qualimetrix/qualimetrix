<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Unit\ParameterCount;

use InvalidArgumentException;

use PHPUnit\Framework\Attributes\CoversClass;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CodeSmell\ParameterCount\ConstructorOverinjectionOptions;
use Qualimetrix\Analysis\Evidence\CodeSmell\ParameterCount\ConstructorOverinjectionRule;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\CliAliasReader;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;

#[CoversClass(ConstructorOverinjectionRule::class)]
#[CoversClass(ConstructorOverinjectionOptions::class)]
final class ConstructorOverinjectionRuleTest extends TestCase
{
    #[Test]
    public function itCountsMeasuredZeroAndDistinguishesMissingPublication(): void
    {
        $infos = [];
        foreach (['Healthy', 'Missing'] as $name) {
            $file = \Qualimetrix\Core\Path\RelativePath::fromString('src/' . $name . '.php');
            $subject = \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of(\Qualimetrix\Core\Symbol\SymbolPath::forMethod('Population', $name, '__construct'), $file, \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0)));
            $infos[] = new \Qualimetrix\Core\Symbol\SymbolInfo($subject, $file, 1, \Qualimetrix\Core\Symbol\CallableKind::Method, \Qualimetrix\Core\Symbol\DeclarationPath::of(\Qualimetrix\Core\Symbol\SymbolPath::forClass(($subject)->toSymbolPath()->namespace ?? '', ($subject)->toSymbolPath()->type ?? ''), $file, \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0)));
        }
        $repository = self::createStub(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn($infos);
        $repository->method('getSubject')->willReturnCallback(static fn(\Qualimetrix\Core\Symbol\MetricSubject $subject): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag => $subject->toSymbolPath()->type === 'Healthy' ? (new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag())->with(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName::CODE_SMELL_PARAMETER_COUNT, 0) : new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag());
        $decisions = [];
        foreach (ConstructorOverinjectionRule::channelDeclarations() as $channel => $declaration) {
            foreach ($declaration->levels as $level) {
                $decisions[] = new \Qualimetrix\Analysis\Finding\Contract\EnablementDecision(new \Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress(ConstructorOverinjectionRule::NAME, new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel($channel), $level, \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole::Selectable), new \Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision(\Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch::On, \Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission::Direct));
            }
        }
        $session = new \Qualimetrix\Analysis\Finding\Population\PopulationSession((new \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication(new \Qualimetrix\Analysis\Finding\Contract\RuleEnablement($decisions, null)))->publishes(...));
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions());
        self::assertSame([], $rule->analyze((new \Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext($repository))->withPopulationTrace($session)));
        self::assertSame(1, $session->freeze()->judgedCount());
        self::assertSame(1, $session->freeze()->unjudgedCount());
        self::assertSame('callable', $session->freeze()->abstentions()[0]->unit);
        self::assertStringContainsString('Missing', $session->freeze()->abstentions()[0]->examples[0]);
    }

    #[Test]
    public function itLeavesAValueObjectConstructorToTheLongParameterListRule(): void
    {
        $infos = [];
        foreach (['Fields', 'Service'] as $name) {
            $file = RelativePath::fromString('src/' . $name . '.php');
            $subject = MetricSubject::declaration(DeclarationPath::of(SymbolPath::forMethod('Population', $name, '__construct'), $file, DeclarationOrdinal::fromRank(0)));
            $infos[] = new SymbolInfo($subject, $file, 1, \Qualimetrix\Core\Symbol\CallableKind::Method, DeclarationPath::of(SymbolPath::forClass('Population', $name), $file, DeclarationOrdinal::fromRank(0)));
        }
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn($infos);
        $repository->method('getSubject')->willReturnCallback(static function (MetricSubject $subject): MetricBag {
            $metrics = (new MetricBag())->with(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName::CODE_SMELL_PARAMETER_COUNT, 9);

            return $subject->toSymbolPath()->type === 'Fields'
                ? $metrics->with(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName::CODE_SMELL_IS_VO_CONSTRUCTOR, 1)
                : $metrics;
        });
        $decisions = [];
        foreach (ConstructorOverinjectionRule::channelDeclarations() as $channel => $declaration) {
            foreach ($declaration->levels as $level) {
                $decisions[] = new \Qualimetrix\Analysis\Finding\Contract\EnablementDecision(new \Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress(ConstructorOverinjectionRule::NAME, new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel($channel), $level, \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole::Selectable), new \Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision(\Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch::On, \Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission::Direct));
            }
        }
        $session = new \Qualimetrix\Analysis\Finding\Population\PopulationSession((new \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication(new \Qualimetrix\Analysis\Finding\Contract\RuleEnablement($decisions, null)))->publishes(...));
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions());

        $findings = $rule->analyze((new AnalysisContext($repository))->withPopulationTrace($session));

        self::assertCount(1, $findings);
        self::assertStringContainsString('Constructor of Service has 9 parameters', $findings[0]->message);
        $abstentions = $session->freeze()->abstentions();
        self::assertCount(1, $abstentions);
        self::assertSame('value-object-constructor', $abstentions[0]->gate);
        self::assertStringStartsWith('The constructor matches the value-object criteria; code-smell.long-parameter-list owns it.', $abstentions[0]->reason);
        self::assertStringContainsString('Fields', $abstentions[0]->examples[0]);
    }

    #[Test]
    public function itGetName(): void
    {
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions());

        self::assertSame('code-smell.constructor-overinjection', $rule->getName());
    }

    #[Test]
    public function itGetDescription(): void
    {
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions());

        self::assertSame('Checks the parameter count of constructors outside the value-object rule', $rule::getDescription());
    }

    #[Test]
    public function itGetOptionsClass(): void
    {
        self::assertSame(ConstructorOverinjectionOptions::class, ConstructorOverinjectionRule::getOptionsClass());
    }

    #[Test]
    public function itGetCliAliases(): void
    {
        self::assertSame(
            ['constructor-overinjection-warning' => 'warning', 'constructor-overinjection-error' => 'error'],
            CliAliasReader::read(ConstructorOverinjectionRule::class),
        );
    }

    #[Test]
    public function itConstructorRejectsWrongOptionsType(): void
    {
        self::expectException(InvalidArgumentException::class);

        new ConstructorOverinjectionRule(new class implements \Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface {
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
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions(enabled: false));

        $repository = $this->createMock(MetricRepositoryInterface::class);
        $repository->expects(self::never())->method('allCallables');

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itNonConstructorMethodsSkipped(): void
    {
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions(warning: 2, error: 4));

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'create');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Service/UserService.php', 10);

        $metricBag = (new MetricBag())->with('code-smell.parameter-count', 10);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itGlobalFunctionConstructSkipped(): void
    {
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions(warning: 2, error: 4));

        $symbolPath = SymbolPath::forGlobalFunction('App\Helpers', '__construct');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Helpers/functions.php', 5);

        $metricBag = (new MetricBag())->with('code-smell.parameter-count', 10);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itBelowWarningThreshold(): void
    {
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions(warning: 8, error: 12));

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', '__construct');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Service/UserService.php', 10);

        $metricBag = (new MetricBag())->with('code-smell.parameter-count', 7);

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
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions(warning: 8, error: 12));

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', '__construct');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Service/UserService.php', 10);

        $metricBag = (new MetricBag())->with('code-smell.parameter-count', 8);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame('Constructor of UserService has 8 parameters (threshold 8).', $findings[0]->message);
        self::assertSame('The count includes all parameters. Check which are collaborators and which are values.', $findings[0]->recommendation);
        self::assertSame(8, $findings[0]->metricValue);
        self::assertSame('code-smell.constructor-overinjection', $findings[0]->ruleName);
        self::assertSame('code-smell.constructor-overinjection', $findings[0]->code);
    }

    #[Test]
    public function itChecksAConstructorWhoseNameIsSpelledInAnotherCase(): void
    {
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions(warning: 8, error: 12));

        $methodInfo = $this->exactDeclarationInfo(SymbolPath::forMethod('App\Service', 'UserService', '__CONSTRUCT'), 'src/Service/UserService.php', 10);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')->willReturn((new MetricBag())->with('code-smell.parameter-count', 9));

        $findings = $rule->analyze(new AnalysisContext($repository));

        self::assertCount(1, $findings);
        self::assertSame(9, $findings[0]->metricValue);
    }

    #[Test]
    public function itAtErrorThreshold(): void
    {
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions(warning: 8, error: 12));

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', '__construct');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Service/UserService.php', 10);

        $metricBag = (new MetricBag())->with('code-smell.parameter-count', 12);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
        self::assertSame('Constructor of UserService has 12 parameters (threshold 12).', $findings[0]->message);
    }

    #[Test]
    public function itAboveErrorThreshold(): void
    {
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions(warning: 8, error: 12));

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', '__construct');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Service/UserService.php', 10);

        $metricBag = (new MetricBag())->with('code-smell.parameter-count', 15);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
        self::assertSame(15, $findings[0]->metricValue);
    }

    #[DataProvider('thresholdDataProvider')]
    #[Test]
    public function itThresholdBoundaries(
        int $parameterCount,
        int $warning,
        int $error,
        ?Severity $expectedSeverity,
    ): void {
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions(warning: $warning, error: $error));

        $symbolPath = SymbolPath::forMethod('App\Test', 'TestClass', '__construct');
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
        yield 'below warning' => [7, 8, 12, null];
        yield 'at warning' => [8, 8, 12, Severity::Warning];
        yield 'above warning, below error' => [10, 8, 12, Severity::Warning];
        yield 'at error' => [12, 8, 12, Severity::Error];
        yield 'above error' => [15, 8, 12, Severity::Error];
    }

    #[Test]
    public function itNullParameterCountSkipped(): void
    {
        $rule = new ConstructorOverinjectionRule(new ConstructorOverinjectionOptions(warning: 8, error: 12));

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', '__construct');
        $methodInfo = $this->exactDeclarationInfo($symbolPath, 'src/Service/UserService.php', 10);

        $metricBag = new MetricBag();

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itOptionsFromArrayDefaults(): void
    {
        $options = ConstructorOverinjectionOptions::fromResolved(ResolvedOptionsFixture::values(ConstructorOverinjectionOptions::class, ['enabled' => true]));

        self::assertTrue($options->isEnabled());
        self::assertSame(8, $options->warning);
        self::assertSame(12, $options->error);
    }

    #[Test]
    public function itOptionsFromArrayCustomValues(): void
    {
        $options = ConstructorOverinjectionOptions::fromResolved(ResolvedOptionsFixture::values(ConstructorOverinjectionOptions::class, [
            'enabled' => true,
            'warning' => 6,
            'error' => 10,
        ]));

        self::assertTrue($options->isEnabled());
        self::assertSame(6, $options->warning);
        self::assertSame(10, $options->error);
    }

    #[Test]
    public function itUsesConstructorDefaultsForAnEmptyBodyAndHonoursExplicitDisablement(): void
    {
        self::assertEquals(new ConstructorOverinjectionOptions(), ConstructorOverinjectionOptions::fromResolved(ResolvedOptionsFixture::values(ConstructorOverinjectionOptions::class, [])));
        self::assertFalse(ConstructorOverinjectionOptions::fromResolved(ResolvedOptionsFixture::values(ConstructorOverinjectionOptions::class, ['enabled' => false]))->isEnabled());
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
