<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Complexity\Unit\Cyclomatic;

use LogicException;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\ClassComplexityOptions;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\ComplexityOptions;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\ComplexityRule;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\MethodComplexityOptions;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\CliAliasReader;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;

#[CoversClass(ComplexityRule::class)]
#[CoversClass(ComplexityOptions::class)]
#[CoversClass(MethodComplexityOptions::class)]
#[CoversClass(ClassComplexityOptions::class)]
final class ComplexityRuleTest extends TestCase
{
    #[Test]
    public function itCountsMeasuredZeroBeforeSeverityAndDistinguishesMissingPublication(): void
    {
        $rule = new ComplexityRule(new ComplexityOptions());
        $repository = new \Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository([new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName::COMPLEXITY_CCN . '.max', \Qualimetrix\Core\Symbol\SymbolLevel::Class_)]);
        foreach (['Healthy' => (new MetricBag())->with(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName::COMPLEXITY_CCN . '.max', 0), 'Missing' => new MetricBag()] as $name => $bag) {
            $info = self::subjectInfo(SymbolPath::forClass('Population', $name), RelativePath::fromString('src/' . $name . '.php'), 1);
            $repository->addSubject($info->subject ?? throw new LogicException('Exact fixture subject is required.'), $bag, $info->file, 1);
        }
        $decisions = [];
        foreach (ComplexityRule::channelDeclarations() as $channel => $declaration) {
            foreach ($declaration->levels as $level) {
                $decisions[] = new \Qualimetrix\Analysis\Finding\Contract\EnablementDecision(
                    new \Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress(ComplexityRule::NAME, new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel($channel), $level, \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole::Selectable),
                    new \Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision(\Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch::On, \Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission::Direct),
                );
            }
        }
        $session = new \Qualimetrix\Analysis\Finding\Population\PopulationSession((new \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication(new \Qualimetrix\Analysis\Finding\Contract\RuleEnablement($decisions, null)))->publishes(...));
        $context = (new AnalysisContext($repository))->withPopulationTrace($session);
        self::assertSame([], $rule->analyzeLevel(\Qualimetrix\Core\Symbol\SymbolLevel::Class_, $context));
        self::assertSame(1, $session->freeze()->judgedCount());
        self::assertSame(1, $session->freeze()->unjudgedCount());
        self::assertSame('declaration', $session->freeze()->abstentions()[0]->unit);
        self::assertStringContainsString('Missing', $session->freeze()->abstentions()[0]->examples[0]);
    }

    #[Test]
    public function itGetName(): void
    {
        $rule = new ComplexityRule(new ComplexityOptions());

        self::assertSame('complexity.ccn', $rule->getName());
    }

    #[Test]
    public function itGetDescription(): void
    {
        $rule = new ComplexityRule(new ComplexityOptions());

        self::assertSame(
            'Checks cyclomatic complexity at callable and class levels',
            $rule::getDescription(),
        );
    }

    #[Test]
    public function itGetOptionsClass(): void
    {
        self::assertSame(
            ComplexityOptions::class,
            ComplexityRule::getOptionsClass(),
        );
    }

    #[Test]
    public function itGetSupportedLevels(): void
    {
        $rule = new ComplexityRule(new ComplexityOptions());

        self::assertSame([SymbolLevel::Callable, SymbolLevel::Class_], $rule->getSupportedLevels());
    }

    #[Test]
    public function itGetsCliAliases(): void
    {
        $aliases = CliAliasReader::read(ComplexityRule::class);

        self::assertArrayHasKey('cyclomatic-warning', $aliases);
        self::assertArrayHasKey('cyclomatic-error', $aliases);
        self::assertArrayHasKey('cyclomatic-class-warning', $aliases);
        self::assertArrayHasKey('cyclomatic-class-error', $aliases);
        self::assertSame('callable.warning', $aliases['cyclomatic-warning']);
        self::assertSame('callable.error', $aliases['cyclomatic-error']);
        self::assertSame('class.max_warning', $aliases['cyclomatic-class-warning']);
        self::assertSame('class.max_error', $aliases['cyclomatic-class-error']);
    }

    // Method-level tests

    #[Test]
    public function itAnalyzeLevelMethodReturnsEmptyWhenDisabled(): void
    {
        $rule = new ComplexityRule(
            new ComplexityOptions(
                callable: new MethodComplexityOptions(enabled: false),
            ),
        );

        $repository = $this->createMock(MetricRepositoryInterface::class);
        $repository->expects(self::never())->method('all');

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyzeLevel(SymbolLevel::Callable, $context));
    }

    #[Test]
    public function itAnalyzeLevelMethodReturnsEmptyWhenNoMethods(): void
    {
        $rule = new ComplexityRule(new ComplexityOptions());

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')
            ->willReturn([]);
        $repository->method('allClassDeclarations')
            ->willReturn([]);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyzeLevel(SymbolLevel::Callable, $context));
    }

    #[Test]
    public function itAnalyzeLevelMethodGeneratesWarning(): void
    {
        $rule = new ComplexityRule(new ComplexityOptions());

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'calculate');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())->with('complexity.ccn', 15)->with('complexity.cognitive', 20);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')
            ->willReturn([$methodInfo]);
        $repository->method('allClassDeclarations')
            ->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Callable, $context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame('Cyclomatic complexity is 15, exceeds threshold of 10. Cognitive: 20.', $findings[0]->message);
        self::assertSame(15, $findings[0]->metricValue);
        self::assertSame('complexity.ccn', $findings[0]->ruleName);
        self::assertNull($findings[0]->recommendation);
    }

    #[Test]
    #[DataProvider('evidenceProvider')]
    public function itReportsOnlyMeasuredContributionsAndSiblingValues(int $ccn, MetricBag $bag, ?string $expected, bool $suggestInspection = false): void
    {
        $rule = new ComplexityRule(new ComplexityOptions(callable: new MethodComplexityOptions(warning: 1)));

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'handleStatus');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('getSubject')->willReturn($bag->with('complexity.ccn', $ccn));

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Callable, $context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame(1, $findings[0]->threshold);
        $crossing = $ccn === 1 ? 'reaches' : 'exceeds';
        self::assertSame("Cyclomatic complexity is $ccn, $crossing threshold of 1." . ($expected === null ? '' : " $expected"), $findings[0]->message);
        if ($suggestInspection) {
            self::assertStringContainsString('branch bodies', $findings[0]->recommendation ?? '');
        } else {
            self::assertNull($findings[0]->recommendation);
        }
    }

    /** @return iterable<string, array{int, MetricBag, ?string, 3?: bool}> */
    public static function evidenceProvider(): iterable
    {
        $zero = (new MetricBag())->withEntry('cyclomatic-complexity.decisions', ['switch' => 0, 'match' => 0]);
        yield 'base only' => [1, $zero->with('complexity.cognitive', 0), 'Switch cases: +0; match conditions: +0. Cognitive: 0.'];
        yield 'one decision' => [2, (new MetricBag())->withEntry('cyclomatic-complexity.decisions', ['switch' => 0, 'match' => 1]), 'Switch cases: +0; match conditions: +1.'];
        yield 'one of each' => [3, (new MetricBag())->withEntry('cyclomatic-complexity.decisions', ['switch' => 1, 'match' => 1]), 'Switch cases: +1; match conditions: +1.'];
        yield 'mixed' => [15, (new MetricBag())->withEntry('cyclomatic-complexity.decisions', ['switch' => 3, 'match' => 8])->with('complexity.cognitive', 5)->with('complexity.npath', 1_000_000), 'Switch cases: +3; match conditions: +8. Cognitive: 5. NPath: 1000000.', true];
        yield 'independent' => [15, $zero->with('complexity.cognitive', 5), 'Switch cases: +0; match conditions: +0. Cognitive: 5.'];
        yield 'cap' => [15, (new MetricBag())->with('complexity.npath', 1_000_000_000)->withEntry('npath-complexity.cap', ['value' => 1_000_000_000]), 'NPath: 1000000000 (cap).'];
        yield 'partial' => [15, (new MetricBag())->withEntry('cyclomatic-complexity.decisions', ['match' => 1]), null];
    }

    #[Test]
    public function itOmitsMissingContext(): void
    {
        $rule = new ComplexityRule(new ComplexityOptions());

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'calculate');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // No cognitive metric available
        $metricBag = (new MetricBag())->with('complexity.ccn', 15);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')
            ->willReturn([$methodInfo]);
        $repository->method('allClassDeclarations')
            ->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Callable, $context);

        self::assertCount(1, $findings);
        self::assertNull($findings[0]->recommendation);
    }

    #[Test]
    public function itAnalyzeLevelMethodCognitiveAtThresholdNoSpecialRecommendation(): void
    {
        $rule = new ComplexityRule(new ComplexityOptions());

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'calculate');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())->with('complexity.ccn', 15)->with('complexity.cognitive', 15);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')
            ->willReturn([$methodInfo]);
        $repository->method('allClassDeclarations')
            ->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Callable, $context);

        self::assertCount(1, $findings);
        self::assertStringEndsWith('Cognitive: 15.', $findings[0]->message);
    }

    #[Test]
    public function itAnalyzeLevelMethodGeneratesError(): void
    {
        $rule = new ComplexityRule(new ComplexityOptions());

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'calculate');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())->with('complexity.ccn', 25)->with('complexity.cognitive', 30);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')
            ->willReturn([$methodInfo]);
        $repository->method('allClassDeclarations')
            ->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Callable, $context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
        self::assertSame(25, $findings[0]->metricValue);
    }

    // Class-level tests

    #[Test]
    public function itAnalyzeLevelClassReturnsEmptyWhenDisabled(): void
    {
        $rule = new ComplexityRule(
            new ComplexityOptions(
                class: new ClassComplexityOptions(enabled: false),
            ),
        );

        $repository = $this->createMock(MetricRepositoryInterface::class);
        $repository->expects(self::never())->method('all');

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyzeLevel(SymbolLevel::Class_, $context));
    }

    #[Test]
    public function itAnalyzeLevelClassGeneratesWarning(): void
    {
        $rule = new ComplexityRule(new ComplexityOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 5);

        $metricBag = (new MetricBag())->with('complexity.ccn.max', 30)
            ->with('complexity.cognitive.max', 22)->with('complexity.npath.max', 128);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')
            ->willReturn([$classInfo]);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame('Maximum cyclomatic complexity among methods and property hooks is 30, reaches threshold of 30.', $findings[0]->message);
        self::assertNull($findings[0]->recommendation);
        self::assertSame(30, $findings[0]->metricValue);
    }

    #[Test]
    public function itAnalyzeLevelClassGeneratesError(): void
    {
        $rule = new ComplexityRule(new ComplexityOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 5);

        $metricBag = (new MetricBag())->with('complexity.ccn.max', 55); // Above error (50)

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')
            ->willReturn([$classInfo]);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Class_, $context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
        self::assertSame(55, $findings[0]->metricValue);
    }

    // Legacy analyze() tests

    #[Test]
    public function itAnalyzeCallsBothLevels(): void
    {
        $rule = new ComplexityRule(new ComplexityOptions());

        $methodPath = SymbolPath::forMethod('App\Service', 'UserService', 'calculate');
        $methodInfo = self::subjectInfo($methodPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $classPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($classPath, RelativePath::fromString('src/Service/UserService.php'), 5);

        $methodBag = (new MetricBag())->with('complexity.ccn', 15)->with('complexity.cognitive', 20); // Warning
        $classBag = (new MetricBag())->with('complexity.ccn.max', 35); // Warning

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$methodInfo]);
        $repository->method('allClassDeclarations')->willReturn([$classInfo]);
        $repository->method('all')
            ->willReturnCallback(fn(SymbolLevel $level) => $level === SymbolLevel::Class_ ? [$classInfo] : []);
        $repository->method('getSubject')
            ->willReturnCallback(fn($subject) => match ($subject->toSymbolPath()->toCanonical()) {
                $methodPath->toCanonical() => $methodBag,
                $classPath->toCanonical() => $classBag,
                default => new MetricBag(),
            });

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(2, $findings);
    }

    // Options tests

    #[Test]
    public function itMethodOptionsFromArray(): void
    {
        $options = MethodComplexityOptions::fromResolved(ResolvedOptionsFixture::values(MethodComplexityOptions::class, [
            'enabled' => false,
            'warning' => 15,
            'error' => 30,
        ]));

        self::assertFalse($options->enabled);
        self::assertSame(15, $options->warning);
        self::assertSame(30, $options->error);
    }

    #[Test]
    public function itMethodOptionsFromEmptyArray(): void
    {
        $options = MethodComplexityOptions::fromResolved(ResolvedOptionsFixture::values(MethodComplexityOptions::class, []));

        self::assertTrue($options->enabled);
        self::assertSame(10, $options->warning);
        self::assertSame(20, $options->error);
    }

    #[Test]
    public function itClassOptionsFromArray(): void
    {
        $options = ClassComplexityOptions::fromResolved(ResolvedOptionsFixture::values(ClassComplexityOptions::class, [
            'enabled' => false,
            'max_warning' => 40,
            'max_error' => 60,
        ]));

        self::assertFalse($options->enabled);
        self::assertSame(40, $options->maxWarning);
        self::assertSame(60, $options->maxError);
    }

    #[Test]
    public function itComplexityOptionsFromHierarchicalArray(): void
    {
        $options = ComplexityOptions::fromResolved(ResolvedOptionsFixture::values(ComplexityOptions::class, [
            'callable' => [
                'warning' => 15,
                'error' => 25,
            ],
            'class' => [
                'max_warning' => 40,
                'max_error' => 60,
            ],
        ]));

        self::assertTrue($options->isEnabled());
        self::assertTrue($options->callable->isEnabled());
        self::assertSame(15, $options->callable->warning);
        self::assertTrue($options->class->isEnabled());
        self::assertSame(40, $options->class->maxWarning);
    }

    #[Test]
    public function itComplexityOptionsFromFlatThresholdShorthand(): void
    {
        $options = ComplexityOptions::fromResolved(ResolvedOptionsFixture::values(ComplexityOptions::class, [
            'enabled' => true,
            'threshold' => 12,
        ]));

        self::assertTrue($options->isEnabled());
        self::assertTrue($options->callable->isEnabled());
        self::assertSame(12, $options->callable->warning);
        self::assertSame(12, $options->callable->error);
        self::assertTrue($options->class->isEnabled());
        self::assertSame(30, $options->class->maxWarning);
        self::assertSame(50, $options->class->maxError);
    }

    #[Test]
    public function itComplexityOptionsForLevel(): void
    {
        $options = new ComplexityOptions();

        self::assertSame($options->callable, $options->forLevel(SymbolLevel::Callable));
        self::assertSame($options->class, $options->forLevel(SymbolLevel::Class_));
    }

    #[Test]
    public function itComplexityOptionsIsLevelEnabled(): void
    {
        $options = new ComplexityOptions(
            callable: new MethodComplexityOptions(enabled: true),
            class: new ClassComplexityOptions(enabled: false),
        );

        self::assertTrue($options->isLevelEnabled(SymbolLevel::Callable));
        self::assertFalse($options->isLevelEnabled(SymbolLevel::Class_));
    }

    #[DataProvider('methodThresholdDataProvider')]
    #[Test]
    public function itMethodThresholdBoundaries(
        int $ccn,
        int $warning,
        int $error,
        ?Severity $expectedSeverity,
    ): void {
        $rule = new ComplexityRule(
            new ComplexityOptions(
                callable: new MethodComplexityOptions(
                    warning: $warning,
                    error: $error,
                ),
            ),
        );

        $symbolPath = SymbolPath::forMethod('App', 'Test', 'method');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('test.php'), 1);

        $metricBag = (new MetricBag())->with('complexity.ccn', $ccn);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')
            ->willReturn([$methodInfo]);
        $repository->method('allClassDeclarations')
            ->willReturn([$methodInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyzeLevel(SymbolLevel::Callable, $context);

        if ($expectedSeverity === null) {
            self::assertCount(0, $findings);
        } else {
            self::assertCount(1, $findings);
            self::assertSame($expectedSeverity, $findings[0]->severity);
            $selectedThreshold = $expectedSeverity === Severity::Error ? $error : $warning;
            self::assertStringContainsString(($ccn === $selectedThreshold ? 'reaches' : 'exceeds') . ' threshold of', $findings[0]->message);
        }
    }

    /**
     * @return iterable<string, array{int, int, int, ?Severity}>
     */
    public static function methodThresholdDataProvider(): iterable
    {
        yield 'below warning threshold' => [9, 10, 20, null];
        yield 'at warning threshold' => [10, 10, 20, Severity::Warning];
        yield 'above warning, below error' => [15, 10, 20, Severity::Warning];
        yield 'at error threshold' => [20, 10, 20, Severity::Error];
        yield 'above error threshold' => [30, 10, 20, Severity::Error];
    }
    #[Test]
    public function itProjectsDuplicateLogicalClassScoresToIndependentExactDeclarations(): void
    {
        $class = SymbolPath::forClass('App\\Service', 'Twin');
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')->willReturn([
            self::subjectInfo($class, RelativePath::fromString('src/A.php'), 100),
            self::subjectInfo($class, RelativePath::fromString('src/B.php'), 200),
        ]);
        $repository->method('getSubject')->willReturn((new MetricBag())->with('complexity.ccn.max', 35));

        $findings = (new ComplexityRule(new ComplexityOptions()))
            ->analyzeLevel(SymbolLevel::Class_, new AnalysisContext($repository));

        self::assertCount(2, $findings);
        $subjects = array_map(static fn($finding): string => $finding->subject->toCanonical(), $findings);
        sort($subjects);
        self::assertSame([
            'declaration:class:App\\Service\\Twin@src/A.php',
            'declaration:class:App\\Service\\Twin@src/B.php',
        ], $subjects);
    }

    #[Test]
    public function itProjectsDuplicateLogicalCallableScoresToIndependentExactDeclarations(): void
    {
        $method = SymbolPath::forMethod('App\\Service', 'Twin', 'run');
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([
            self::subjectInfo($method, RelativePath::fromString('src/A.php'), 100),
            self::subjectInfo($method, RelativePath::fromString('src/B.php'), 200),
        ]);
        $repository->method('getSubject')->willReturn(
            (new MetricBag())->with('complexity.ccn', 15)->with('complexity.cognitive', 3),
            (new MetricBag())->with('complexity.ccn', 15)->with('complexity.npath', 16),
        );

        $findings = (new ComplexityRule(new ComplexityOptions()))
            ->analyzeLevel(SymbolLevel::Callable, new AnalysisContext($repository));

        self::assertCount(2, $findings);
        self::assertStringEndsWith('Cognitive: 3.', $findings[0]->message);
        self::assertStringEndsWith('NPath: 16.', $findings[1]->message);
        $subjects = array_map(static fn($finding): string => $finding->subject->toCanonical(), $findings);
        sort($subjects);
        self::assertSame([
            'declaration:callable:App\\Service\\Twin::run@src/A.php',
            'declaration:callable:App\\Service\\Twin::run@src/B.php',
        ], $subjects);
    }

    #[Test]
    public function itAccountsHealthyZeroAndMissingCallablePublicationsSeparately(): void
    {
        $file = RelativePath::fromString('src/Service.php');
        $zero = self::subjectInfo(SymbolPath::forMethod('App', 'Service', 'zero'), $file, 1);
        $missing = self::subjectInfo(SymbolPath::forMethod('App', 'Service', 'missing'), $file, 2);
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$zero, $missing]);
        $zeroSubject = $zero->subject ?? throw new LogicException('Fixture requires an exact callable.');
        $repository->method('getSubject')->willReturnCallback(static fn($subject): MetricBag =>
            $subject->toCanonical() === $zeroSubject->toCanonical() ? MetricBag::fromArray(['complexity.ccn' => 0]) : new MetricBag());
        $channel = new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel('complexity.ccn');
        $publication = new \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication(new \Qualimetrix\Analysis\Finding\Contract\RuleEnablement([
            new \Qualimetrix\Analysis\Finding\Contract\EnablementDecision(
                new \Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress('complexity.ccn', $channel, SymbolLevel::Callable, \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole::Selectable),
                new \Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision(\Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch::On, \Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission::Direct),
            ),
        ], null));
        $session = new \Qualimetrix\Analysis\Finding\Population\PopulationSession(($publication)->publishes(...));
        $context = (new AnalysisContext($repository))->withPopulationTrace($session);
        self::assertSame([], (new ComplexityRule(new ComplexityOptions()))->analyzeLevel(SymbolLevel::Callable, $context));
        $population = $session->freeze();
        self::assertSame(1, $population->judgedCount());
        self::assertSame(1, $population->unjudgedCount());
        self::assertSame('callable', $population->abstentions()[0]->unit);
        self::assertStringContainsString('missing', $population->abstentions()[0]->examples[0]);
    }

    private static function subjectInfo(\Qualimetrix\Core\Symbol\SymbolPath $symbolPath, ?\Qualimetrix\Core\Path\RelativePath $file, ?int $line): \Qualimetrix\Core\Symbol\SymbolInfo
    {
        $type = $symbolPath->getType();
        if (\in_array($type, [\Qualimetrix\Core\Symbol\SymbolType::File, \Qualimetrix\Core\Symbol\SymbolType::Namespace_, \Qualimetrix\Core\Symbol\SymbolType::Project], true)) {
            return new \Qualimetrix\Core\Symbol\SymbolInfo(\Qualimetrix\Core\Symbol\MetricSubject::aggregate($symbolPath), $file, $line);
        }

        \assert($file !== null);
        $kind = $type === \Qualimetrix\Core\Symbol\SymbolType::Class_ ? null : ($type === \Qualimetrix\Core\Symbol\SymbolType::Function_ ? \Qualimetrix\Core\Symbol\CallableKind::Function : \Qualimetrix\Core\Symbol\CallableKind::Method);

        return new \Qualimetrix\Core\Symbol\SymbolInfo(
            \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of($symbolPath, $file, \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0))),
            $file,
            $line,
            $kind,
            $kind === \Qualimetrix\Core\Symbol\CallableKind::Method ? \Qualimetrix\Core\Symbol\DeclarationPath::of(\Qualimetrix\Core\Symbol\SymbolPath::forClass($symbolPath->namespace ?? '', $symbolPath->type ?? ''), $file, \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0)) : null,
        );
    }
}
