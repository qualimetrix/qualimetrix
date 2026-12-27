<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Complexity\Unit\Npath;

use LogicException;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Complexity\Npath\ClassNpathComplexityOptions;
use Qualimetrix\Analysis\Evidence\Complexity\Npath\MethodNpathComplexityOptions;
use Qualimetrix\Analysis\Evidence\Complexity\Npath\NpathComplexityOptions;
use Qualimetrix\Analysis\Evidence\Complexity\Npath\NpathComplexityRule;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;

#[CoversClass(NpathComplexityRule::class)]
#[CoversClass(NpathComplexityOptions::class)]
#[CoversClass(MethodNpathComplexityOptions::class)]
#[CoversClass(ClassNpathComplexityOptions::class)]
final class NpathComplexityRuleTest extends TestCase
{
    #[Test]
    public function itCountsMeasuredZeroBeforeSeverityAndDistinguishesMissingPublication(): void
    {
        $rule = new NpathComplexityRule(new NpathComplexityOptions(class: new ClassNpathComplexityOptions(enabled: true)));
        $repository = new \Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository([new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName::COMPLEXITY_NPATH . '.max', \Qualimetrix\Core\Symbol\SymbolLevel::Class_)]);
        foreach (['Healthy' => (new MetricBag())->with(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName::COMPLEXITY_NPATH . '.max', 0), 'Missing' => new MetricBag()] as $name => $bag) {
            $info = self::subjectInfo(SymbolPath::forClass('Population', $name), RelativePath::fromString('src/' . $name . '.php'), 1);
            $repository->addSubject($info->subject ?? throw new LogicException('Exact fixture subject is required.'), $bag, $info->file, 1);
        }
        $decisions = [];
        foreach (NpathComplexityRule::channelDeclarations() as $channel => $declaration) {
            foreach ($declaration->levels as $level) {
                $decisions[] = new \Qualimetrix\Analysis\Finding\Contract\EnablementDecision(
                    new \Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress(NpathComplexityRule::NAME, new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel($channel), $level, \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole::Selectable),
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
        $rule = new NpathComplexityRule(new NpathComplexityOptions());

        self::assertSame('complexity.npath', $rule->getName());
    }

    #[Test]
    public function itGetDescription(): void
    {
        $rule = new NpathComplexityRule(new NpathComplexityOptions());

        self::assertSame(
            'Checks NPath complexity at callable and class levels',
            $rule::getDescription(),
        );
    }

    #[Test]
    public function itGetOptionsClass(): void
    {
        self::assertSame(
            NpathComplexityOptions::class,
            NpathComplexityRule::getOptionsClass(),
        );
    }

    #[Test]
    public function itGetSupportedLevels(): void
    {
        $rule = new NpathComplexityRule(new NpathComplexityOptions());

        self::assertSame([SymbolLevel::Callable, SymbolLevel::Class_], $rule->getSupportedLevels());
    }

    // Method-level tests

    #[Test]
    public function itAnalyzeLevelMethodReturnsEmptyWhenDisabled(): void
    {
        $rule = new NpathComplexityRule(
            new NpathComplexityOptions(
                callable: new MethodNpathComplexityOptions(enabled: false),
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
        $rule = new NpathComplexityRule(new NpathComplexityOptions());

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
        $rule = new NpathComplexityRule(new NpathComplexityOptions());

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'calculate');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())->with('complexity.npath', 250); // Above warning (200), below error (1000)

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
        self::assertSame('NPath complexity is 250 (moderate), exceeds threshold of 200.', $findings[0]->message);
        self::assertSame(250, $findings[0]->metricValue);
        self::assertSame('complexity.npath', $findings[0]->ruleName);
    }

    #[Test]
    public function itAnalyzeLevelMethodGeneratesError(): void
    {
        $rule = new NpathComplexityRule(new NpathComplexityOptions());

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'calculate');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())->with('complexity.npath', 1200); // Above error (1000)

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
        self::assertSame(1200, $findings[0]->metricValue);
    }

    // Class-level tests

    #[Test]
    public function itAnalyzeLevelClassReturnsEmptyWhenDisabled(): void
    {
        $rule = new NpathComplexityRule(
            new NpathComplexityOptions(
                class: new ClassNpathComplexityOptions(enabled: false),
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
        $rule = new NpathComplexityRule(
            new NpathComplexityOptions(
                class: new ClassNpathComplexityOptions(enabled: true),
            ),
        );

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 5);

        $metricBag = (new MetricBag())->with('complexity.npath.max', 500); // At warning (500), below error (1000)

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
        self::assertStringContainsString('Maximum NPath complexity among methods and property hooks is 500 (moderate), reaches threshold of 500', $findings[0]->message);
        self::assertSame(500, $findings[0]->metricValue);
    }

    #[Test]
    public function itAnalyzeLevelClassGeneratesError(): void
    {
        $rule = new NpathComplexityRule(
            new NpathComplexityOptions(
                class: new ClassNpathComplexityOptions(enabled: true),
            ),
        );

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 5);

        $metricBag = (new MetricBag())->with('complexity.npath.max', 1200); // Above error (1000)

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
        self::assertSame(1200, $findings[0]->metricValue);
    }

    // Legacy analyze() tests

    #[Test]
    public function itAnalyzeCallsBothLevels(): void
    {
        $rule = new NpathComplexityRule(
            new NpathComplexityOptions(
                callable: new MethodNpathComplexityOptions(enabled: true),
                class: new ClassNpathComplexityOptions(enabled: true),
            ),
        );

        $methodPath = SymbolPath::forMethod('App\Service', 'UserService', 'calculate');
        $methodInfo = self::subjectInfo($methodPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $classPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($classPath, RelativePath::fromString('src/Service/UserService.php'), 5);

        $methodBag = (new MetricBag())->with('complexity.npath', 250); // Warning
        $classBag = (new MetricBag())->with('complexity.npath.max', 600); // Warning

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

    // Large NPath display format test

    #[Test]
    public function itLargeNpathDisplayFormat(): void
    {
        $rule = new NpathComplexityRule(new NpathComplexityOptions());

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'calculate');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())->with('complexity.npath', 2_500_000); // > 1M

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
        self::assertSame('NPath complexity is 2500000 (extreme), exceeds threshold of 1000.', $findings[0]->message);
        self::assertSame(2_500_000, $findings[0]->metricValue);
    }

    // Options tests

    #[Test]
    public function itMethodOptionsFromArray(): void
    {
        $options = MethodNpathComplexityOptions::fromResolved(ResolvedOptionsFixture::values(MethodNpathComplexityOptions::class, [
            'enabled' => false,
            'warning' => 150,
            'error' => 300,
        ]));

        self::assertFalse($options->enabled);
        self::assertSame(150, $options->warning);
        self::assertSame(300, $options->error);
    }

    #[Test]
    public function itMethodOptionsFromEmptyArray(): void
    {
        $options = MethodNpathComplexityOptions::fromResolved(ResolvedOptionsFixture::values(MethodNpathComplexityOptions::class, []));

        self::assertTrue($options->enabled); // Default is true for method level
        self::assertSame(200, $options->warning);
        self::assertSame(1000, $options->error);
    }

    #[Test]
    public function itClassOptionsFromArray(): void
    {
        $options = ClassNpathComplexityOptions::fromResolved(ResolvedOptionsFixture::values(ClassNpathComplexityOptions::class, [
            'enabled' => true,
            'max_warning' => 400,
            'max_error' => 800,
        ]));

        self::assertTrue($options->enabled);
        self::assertSame(400, $options->maxWarning);
        self::assertSame(800, $options->maxError);
    }

    #[Test]
    public function itClassOptionsFromEmptyArray(): void
    {
        $options = ClassNpathComplexityOptions::fromResolved(ResolvedOptionsFixture::values(ClassNpathComplexityOptions::class, []));

        self::assertFalse($options->enabled); // Default is false for class level
        self::assertSame(500, $options->maxWarning);
        self::assertSame(1000, $options->maxError);
    }

    #[Test]
    public function itNpathComplexityOptionsFromHierarchicalArray(): void
    {
        $options = NpathComplexityOptions::fromResolved(ResolvedOptionsFixture::values(NpathComplexityOptions::class, [
            'callable' => [
                'warning' => 150,
                'error' => 400,
            ],
            'class' => [
                'enabled' => true,
                'max_warning' => 300,
                'max_error' => 600,
            ],
        ]));

        self::assertTrue($options->isEnabled());
        self::assertTrue($options->callable->isEnabled());
        self::assertSame(150, $options->callable->warning);
        self::assertTrue($options->class->isEnabled());
        self::assertSame(300, $options->class->maxWarning);
    }

    #[Test]
    public function itNpathComplexityOptionsFromFlatThresholdShorthand(): void
    {
        $options = NpathComplexityOptions::fromResolved(ResolvedOptionsFixture::values(NpathComplexityOptions::class, [
            'enabled' => true,
            'threshold' => 180,
        ]));

        self::assertTrue($options->isEnabled());
        self::assertTrue($options->callable->isEnabled());
        self::assertSame(180, $options->callable->warning);
        self::assertSame(180, $options->callable->error);
        // Flat shorthand disables class level
        self::assertFalse($options->class->isEnabled());
    }

    #[Test]
    public function itNpathComplexityOptionsForLevel(): void
    {
        $options = new NpathComplexityOptions();

        self::assertSame($options->callable, $options->forLevel(SymbolLevel::Callable));
        self::assertSame($options->class, $options->forLevel(SymbolLevel::Class_));
    }

    #[Test]
    public function itNpathComplexityOptionsIsLevelEnabled(): void
    {
        $options = new NpathComplexityOptions(
            callable: new MethodNpathComplexityOptions(enabled: true),
            class: new ClassNpathComplexityOptions(enabled: false),
        );

        self::assertTrue($options->isLevelEnabled(SymbolLevel::Callable));
        self::assertFalse($options->isLevelEnabled(SymbolLevel::Class_));
    }

    #[DataProvider('methodThresholdDataProvider')]
    #[Test]
    public function itMethodThresholdBoundaries(
        int $npath,
        int $warning,
        int $error,
        ?Severity $expectedSeverity,
    ): void {
        $rule = new NpathComplexityRule(
            new NpathComplexityOptions(
                callable: new MethodNpathComplexityOptions(
                    warning: $warning,
                    error: $error,
                ),
            ),
        );

        $symbolPath = SymbolPath::forMethod('App', 'Test', 'method');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('test.php'), 1);

        $metricBag = (new MetricBag())->with('complexity.npath', $npath);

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
            self::assertStringContainsString(($npath === $selectedThreshold ? 'reaches' : 'exceeds') . ' threshold of', $findings[0]->message);
        }
    }

    /**
     * @return iterable<string, array{int, int, int, ?Severity}>
     */
    public static function methodThresholdDataProvider(): iterable
    {
        yield 'below warning threshold' => [199, 200, 500, null];
        yield 'at warning threshold' => [200, 200, 500, Severity::Warning];
        yield 'above warning, below error' => [350, 200, 500, Severity::Warning];
        yield 'at error threshold' => [500, 200, 500, Severity::Error];
        yield 'above error threshold' => [750, 200, 500, Severity::Error];
    }

    #[Test]
    public function itClassOptionsFromArrayWithCamelCase(): void
    {
        $options = ClassNpathComplexityOptions::fromResolved(ResolvedOptionsFixture::values(ClassNpathComplexityOptions::class, [
            'enabled' => true,
            'maxWarning' => 400,
            'maxError' => 800,
        ]));

        self::assertTrue($options->enabled);
        self::assertSame(400, $options->maxWarning);
        self::assertSame(800, $options->maxError);
    }

    // Severity category label tests

    #[DataProvider('categoryLabelDataProvider')]
    #[Test]
    public function itMethodFindingCategoryLabel(int $npath, string $expectedCategory): void
    {
        $rule = new NpathComplexityRule(
            new NpathComplexityOptions(
                callable: new MethodNpathComplexityOptions(
                    warning: 1,
                    error: 2,
                ),
            ),
        );

        $symbolPath = SymbolPath::forMethod('App', 'Test', 'method');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('test.php'), 1);

        $metricBag = (new MetricBag())->with('complexity.npath', $npath);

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
        self::assertStringContainsString(\sprintf('is %d (%s)', $npath, $expectedCategory), $findings[0]->message);
    }

    #[DataProvider('categoryLabelDataProvider')]
    #[Test]
    public function itClassFindingCategoryLabel(int $npath, string $expectedCategory): void
    {
        $rule = new NpathComplexityRule(
            new NpathComplexityOptions(
                class: new ClassNpathComplexityOptions(
                    enabled: true,
                    maxWarning: 1,
                    maxError: 2,
                ),
            ),
        );

        $symbolPath = SymbolPath::forClass('App', 'Test');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('test.php'), 1);

        $metricBag = (new MetricBag())->with('complexity.npath.max', $npath);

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
        self::assertStringContainsString(\sprintf('is %d (%s)', $npath, $expectedCategory), $findings[0]->message);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function categoryLabelDataProvider(): iterable
    {
        // Boundary: 1000 → moderate (<=1000)
        yield 'at 1000 boundary → moderate' => [1000, 'moderate'];
        // Boundary: 1001 → high (>1000)
        yield 'at 1001 boundary → high' => [1001, 'high'];
        // Mid-range high
        yield 'at 5000 → high' => [5000, 'high'];
        // Boundary: 10000 → high (<=10000)
        yield 'at 10000 boundary → high' => [10000, 'high'];
        // Boundary: 10001 → very high (>10000)
        yield 'at 10001 boundary → very high' => [10001, 'very high'];
        // Mid-range very high
        yield 'at 500000 → very high' => [500_000, 'very high'];
        // Boundary: 1000000 → very high (<=1000000)
        yield 'at 1000000 boundary → very high' => [1_000_000, 'very high'];
        // Boundary: 1000001 → extreme (>1000000)
        yield 'at 1000001 boundary → extreme' => [1_000_001, 'extreme'];
        // Well above extreme
        yield 'at 5000000 → extreme' => [5_000_000, 'extreme'];
        // Low values
        yield 'at 100 → moderate' => [100, 'moderate'];
        yield 'short circuit can also score one' => [1, 'model minimum'];
        yield 'at the calculation cap' => [1_000_000_000, 'capped'];
    }

    #[Test]
    public function itClassLevelLargeNpathDisplayFormat(): void
    {
        $rule = new NpathComplexityRule(
            new NpathComplexityOptions(
                class: new ClassNpathComplexityOptions(
                    enabled: true,
                    maxWarning: 500,
                    maxError: 1000,
                ),
            ),
        );

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 5);

        $metricBag = (new MetricBag())->with('complexity.npath.max', 2_500_000); // > 1M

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
        self::assertSame(
            'Maximum NPath complexity among methods and property hooks is 2500000 (extreme), exceeds threshold of 1000.',
            $findings[0]->message,
        );
        self::assertSame(2_500_000, $findings[0]->metricValue);
    }

    #[Test]
    public function itDoesNotInferReachabilityWithoutFactors(): void
    {
        $rule = new NpathComplexityRule(
            new NpathComplexityOptions(
                callable: new MethodNpathComplexityOptions(
                    warning: 200,
                    error: 1000,
                ),
            ),
        );

        $symbolPath = SymbolPath::forMethod('App', 'Test', 'method');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('test.php'), 1);

        $metricBag = (new MetricBag())->with('complexity.npath', 1_500_000);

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
        self::assertSame('NPath does not establish which paths are feasible.', $findings[0]->recommendation);
    }

    #[Test]
    public function itDistinguishesTheClassMaximumFromTotalPaths(): void
    {
        $rule = new NpathComplexityRule(
            new NpathComplexityOptions(
                class: new ClassNpathComplexityOptions(
                    enabled: true,
                    maxWarning: 500,
                    maxError: 1000,
                ),
            ),
        );

        $symbolPath = SymbolPath::forClass('App', 'Test');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('test.php'), 1);

        $metricBag = (new MetricBag())->with('complexity.npath.max', 1_500_000);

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
        self::assertSame('Check the callable with this NPath before drawing conclusions about the class.', $findings[0]->recommendation);
    }

    #[Test]
    public function itClassOptionsDefaultMaxWarningIs500(): void
    {
        $options = new ClassNpathComplexityOptions();

        self::assertSame(500, $options->maxWarning);
        self::assertSame(1000, $options->maxError);
    }

    #[Test]
    public function itMethodFindingIncludesChainWhenEntriesPresent(): void
    {
        $rule = new NpathComplexityRule(new NpathComplexityOptions());

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'calculate');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())
            ->with('complexity.npath', 1296)
            ->withEntry('npath-complexity.factors', ['type' => 'if/else', 'line' => 25, 'factor' => 6])
            ->withEntry('npath-complexity.factors', ['type' => 'match', 'line' => 31, 'factor' => 4])
            ->withEntry('npath-complexity.factors', ['type' => 'switch', 'line' => 20, 'factor' => 3]);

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
        // Top 3 by factor: ×6 if/else, ×4 match, ×3 switch
        self::assertStringContainsString('Top factors: ×6 if/else L25, ×4 match L31, ×3 switch L20.', $findings[0]->message);
        self::assertSame('Check which combinations of these branches can occur together.', $findings[0]->recommendation);
    }

    #[Test]
    public function itMethodFindingNoChainWhenNoEntries(): void
    {
        $rule = new NpathComplexityRule(new NpathComplexityOptions());

        $symbolPath = SymbolPath::forMethod('App\Service', 'UserService', 'calculate');
        $methodInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())->with('complexity.npath', 1200);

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
        self::assertStringNotContainsString('Top factors:', $findings[0]->message);
    }

    #[Test]
    public function itDistinguishesARecordedStatementFromAnIncompleteFactorList(): void
    {
        $rule = new NpathComplexityRule(new NpathComplexityOptions());
        $method = self::subjectInfo(SymbolPath::forMethod('App', 'Test', 'run'), RelativePath::fromString('test.php'), 1);
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allCallables')->willReturn([$method]);
        $bags = [];
        foreach ([1_000_000, 1_000_000_000] as $value) {
            $bags[] = (new MetricBag())->with('complexity.npath', $value)
                ->withEntry('npath-complexity.factors', ['type' => 'if', 'line' => 4, 'factor' => $value]);
        }
        $repository->method('getSubject')->willReturn(...$bags);
        [$single] = $rule->analyzeLevel(SymbolLevel::Callable, new AnalysisContext($repository));
        self::assertStringContainsString('×1000000 if L4', $single->message);
        self::assertSame('Inspect the branches inside the recorded statement.', $single->recommendation);
        [$capped] = $rule->analyzeLevel(SymbolLevel::Callable, new AnalysisContext($repository));
        self::assertStringContainsString('×1000000000 if L4', $capped->message);
        self::assertStringContainsString('Recorded factors (later statements may be missing):', $capped->message);
        self::assertStringNotContainsString('Top factors:', $capped->message);
        self::assertSame('The capped value is a lower bound.', $capped->recommendation);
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
        $repository->method('getSubject')->willReturn((new MetricBag())->with('complexity.npath.max', 600));
        $rule = new NpathComplexityRule(new NpathComplexityOptions(
            class: new ClassNpathComplexityOptions(enabled: true),
        ));

        $findings = $rule->analyzeLevel(SymbolLevel::Class_, new AnalysisContext($repository));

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
        $repository->method('getSubject')->willReturn((new MetricBag())->with('complexity.npath', 300));

        $findings = (new NpathComplexityRule(new NpathComplexityOptions()))
            ->analyzeLevel(SymbolLevel::Callable, new AnalysisContext($repository));

        self::assertCount(2, $findings);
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
            $subject->toCanonical() === $zeroSubject->toCanonical() ? MetricBag::fromArray(['complexity.npath' => 0]) : new MetricBag());
        $channel = new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel('complexity.npath');
        $publication = new \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication(new \Qualimetrix\Analysis\Finding\Contract\RuleEnablement([
            new \Qualimetrix\Analysis\Finding\Contract\EnablementDecision(
                new \Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress('complexity.npath', $channel, SymbolLevel::Callable, \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole::Selectable),
                new \Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision(\Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch::On, \Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission::Direct),
            ),
        ], null));
        $session = new \Qualimetrix\Analysis\Finding\Population\PopulationSession(($publication)->publishes(...));
        $context = (new AnalysisContext($repository))->withPopulationTrace($session);
        self::assertSame([], (new NpathComplexityRule(new NpathComplexityOptions()))->analyzeLevel(SymbolLevel::Callable, $context));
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
