<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Design\Unit\GodClass;

use PHPUnit\Framework\Attributes\CoversClass;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Design\GodClass\GodClassOptions;
use Qualimetrix\Analysis\Evidence\Design\GodClass\GodClassRule;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\EnablementDecision;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\CliAliasReader;
use Qualimetrix\Analysis\Finding\Contract\RuleEnablement;
use Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision;
use Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission;
use Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch;
use Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Population\PopulationSession;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;

#[CoversClass(GodClassRule::class)]
#[CoversClass(GodClassOptions::class)]
final class GodClassRuleTest extends TestCase
{
    #[Test]
    public function itAccountsForWrongLogicalKindsBeforeReadingClassMetrics(): void
    {
        $info = self::subjectInfo(SymbolPath::forMethod('App', 'Service', 'run'), RelativePath::fromString('service.php'), 1);
        $repository = $this->createMock(MetricRepositoryInterface::class);
        $repository->expects(self::once())->method('allClassDeclarations')->willReturn([$info]);
        $repository->expects(self::never())->method('getSubject');
        $session = self::populationSession(GodClassRule::NAME);
        self::assertSame([], (new GodClassRule(new GodClassOptions()))->analyze((new AnalysisContext($repository))->withPopulationTrace($session)));
        self::assertSame(0, $session->freeze()->judgedCount());
        self::assertSame(1, $session->freeze()->unjudgedCount());
        self::assertSame('logical-class-kind', $session->freeze()->abstentions()[0]->gate);
    }

    #[Test]
    public function itSeparatesTooFewEvaluableCriteriaFromEnoughUnmatchedCriteria(): void
    {
        $info = self::subjectInfo(SymbolPath::fromClassFqn('App\\Service'), RelativePath::fromString('service.php'), 1);
        foreach ([false, true] as $enoughCriteria) {
            $metrics = MetricBag::fromArray(['size.method-count' => 3, 'complexity.wmc' => 0]);
            if ($enoughCriteria) {
                $metrics = $metrics->with('cohesion.tcc', 1.0)->with('size.class-loc', 10);
            }
            $repository = self::createStub(MetricRepositoryInterface::class);
            $repository->method('allClassDeclarations')->willReturn([$info]);
            $repository->method('getSubject')->willReturn($metrics);
            $session = self::populationSession(GodClassRule::NAME);
            self::assertSame([], (new GodClassRule(new GodClassOptions()))->analyze((new AnalysisContext($repository))->withPopulationTrace($session)));
            self::assertSame($enoughCriteria ? 1 : 0, $session->freeze()->judgedCount());
            self::assertSame($enoughCriteria ? 0 : 1, $session->freeze()->unjudgedCount());
            if (!$enoughCriteria) {
                self::assertSame('evaluable-criteria', $session->freeze()->abstentions()[0]->gate);
            }
        }
    }

    #[Test]
    public function itStopsBeforeLaterPopulationInputsAfterReadonlyExclusion(): void
    {
        $info = self::subjectInfo(SymbolPath::fromClassFqn('App\\ReadonlyData'), RelativePath::fromString('readonly.php'), 1);
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')->willReturn([$info]);
        $repository->method('getSubject')->willReturn(MetricBag::fromArray(['design.is-readonly' => 1, 'size.method-count' => \NAN]));
        $session = self::populationSession(GodClassRule::NAME);
        self::assertSame([], (new GodClassRule(new GodClassOptions()))->analyze((new AnalysisContext($repository))->withPopulationTrace($session)));
        self::assertSame('readonly-class', $session->freeze()->abstentions()[0]->gate);
    }

    #[Test]
    public function itGetsName(): void
    {
        $rule = new GodClassRule(new GodClassOptions());

        self::assertSame('design.god-class', $rule->getName());
    }

    #[Test]
    public function itGetsDescription(): void
    {
        $rule = new GodClassRule(new GodClassOptions());

        self::assertSame('Checks God Class criteria for WMC, LCOM4, TCC and class LOC', $rule::getDescription());
    }

    #[Test]
    public function itGetsOptionsClass(): void
    {
        self::assertSame(GodClassOptions::class, GodClassRule::getOptionsClass());
    }

    #[Test]
    public function itGetsCliAliases(): void
    {
        self::assertSame(
            [
                'god-class-wmc-threshold' => 'wmcThreshold',
                'god-class-lcom-threshold' => 'lcomThreshold',
                'god-class-tcc-threshold' => 'tccThreshold',
                'god-class-class-loc-threshold' => 'classLocThreshold',
                'god-class-min-criteria' => 'minCriteria',
                'god-class-min-methods' => 'minMethods',
                'god-class-exclude-readonly' => 'excludeReadonly',
            ],
            CliAliasReader::read(GodClassRule::class),
        );
    }

    #[Test]
    public function itAnalyzeDisabledReturnsEmpty(): void
    {
        $rule = new GodClassRule(new GodClassOptions(enabled: false));

        $repository = $this->createMock(MetricRepositoryInterface::class);
        $repository->expects(self::never())->method('allClassDeclarations');

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itSkipsReadonlyClassesWhenExcluded(): void
    {
        $rule = new GodClassRule(new GodClassOptions(excludeReadonly: true));

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())
            ->with('complexity.wmc', 50)
            ->with('cohesion.lcom', 4)
            ->with('cohesion.tcc', 0.1)
            ->with('size.class-loc', 350)
            ->with('size.method-count', 10)
            ->with('design.is-readonly', 1);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itFiltersOnMinMethods(): void
    {
        $rule = new GodClassRule(new GodClassOptions(minMethods: 3));

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())
            ->with('complexity.wmc', 50)
            ->with('cohesion.lcom', 4)
            ->with('cohesion.tcc', 0.1)
            ->with('size.class-loc', 350)
            ->with('size.method-count', 2)
            ->with('design.is-readonly', 0);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itDetectsWhenAllFourCriteriaMet(): void
    {
        $rule = new GodClassRule(new GodClassOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())
            ->with('complexity.wmc', 50)
            ->with('cohesion.lcom', 4)
            ->with('cohesion.tcc', 0.1)
            ->with('size.class-loc', 350)
            ->with('size.method-count', 10)
            ->with('design.is-readonly', 0);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
        self::assertSame(4, $findings[0]->metricValue);
        self::assertSame('design.god-class', $findings[0]->ruleName);
        self::assertSame('design.god-class', $findings[0]->code);
    }

    #[Test]
    public function itDetectsWhenThreeOfFourCriteriaMet(): void
    {
        $rule = new GodClassRule(new GodClassOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // TCC = 0.2 < 0.33, so TCC criterion matched; LCOM not vetoed (TCC < 0.5)
        // WMC matched, LCOM matched, TCC matched, LOC not matched → 3/4
        $metricBag = (new MetricBag())
            ->with('complexity.wmc', 50)
            ->with('cohesion.lcom', 4)
            ->with('cohesion.tcc', 0.2)
            ->with('size.class-loc', 100)
            ->with('size.method-count', 10)
            ->with('design.is-readonly', 0);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame(3, $findings[0]->metricValue);
        self::assertSame('God Class: 3/4 evaluable criteria matched: WMC 50 >= 47, LCOM4 4 >= 3, TCC 0.2 < 0.33.', $findings[0]->message);
        self::assertSame('Unmatched: class LOC 100 < 300.', $findings[0]->recommendation);
    }

    #[Test]
    public function itDoesNotFlagWhenOnlyTwoOfFourCriteriaMet(): void
    {
        $rule = new GodClassRule(new GodClassOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // TCC = 0.5 (not matched + vetoes LCOM), classLoc = 100 (not matched) → only WMC matched
        $metricBag = (new MetricBag())
            ->with('complexity.wmc', 50)
            ->with('cohesion.lcom', 4)
            ->with('cohesion.tcc', 0.5)
            ->with('size.class-loc', 100)
            ->with('size.method-count', 10)
            ->with('design.is-readonly', 0);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itVetoesLcomCriterionWhenTccIsHigh(): void
    {
        $rule = new GodClassRule(new GodClassOptions());

        $symbolPath = SymbolPath::forClass('App\Printer', 'Standard');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Printer/Standard.php'), 10);

        // WMC=400 (matched), LCOM=100 (vetoed — excluded from evaluable), TCC=0.8 (not matched), LOC=1500 (matched)
        // evaluableCount=3 (WMC + TCC + LOC), matchedCount=2 (WMC + LOC) → not a god class
        $metricBag = (new MetricBag())
            ->with('complexity.wmc', 400)
            ->with('cohesion.lcom', 100)
            ->with('cohesion.tcc', 0.8)
            ->with('size.class-loc', 1500)
            ->with('size.method-count', 50)
            ->with('design.is-readonly', 0);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itVetoesLcomWhenTccIsExactlyHalf(): void
    {
        $rule = new GodClassRule(new GodClassOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // TCC = 0.5 exactly → vetoes LCOM (excluded from evaluable)
        // evaluableCount=3 (WMC + TCC + LOC), matchedCount=2 (WMC + LOC) → 2/3
        $metricBag = (new MetricBag())
            ->with('complexity.wmc', 50)
            ->with('cohesion.lcom', 4)
            ->with('cohesion.tcc', 0.5)
            ->with('size.class-loc', 350)
            ->with('size.method-count', 10)
            ->with('design.is-readonly', 0);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
        $findings = (new GodClassRule(new GodClassOptions(minCriteria: 2)))->analyze($context);
        self::assertSame('God Class: 2/3 evaluable criteria matched: WMC 50 >= 47, class LOC 350 >= 300.', $findings[0]->message);
        self::assertSame('LCOM4 excluded by TCC >= 0.5. Unmatched: TCC 0.5 >= 0.33.', $findings[0]->recommendation);
    }

    #[Test]
    public function itDoesNotVetoLcomWhenTccIsBelowVetoThreshold(): void
    {
        $rule = new GodClassRule(new GodClassOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // TCC = 0.49 < 0.5 → does NOT veto LCOM
        // WMC matched, LCOM matched, TCC not matched (0.49 >= 0.33), LOC matched → 3/4
        $metricBag = (new MetricBag())
            ->with('complexity.wmc', 50)
            ->with('cohesion.lcom', 4)
            ->with('cohesion.tcc', 0.49)
            ->with('size.class-loc', 350)
            ->with('size.method-count', 10)
            ->with('design.is-readonly', 0);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame(3, $findings[0]->metricValue);
    }

    #[Test]
    public function itReportsNoMatchesWithoutAnEmptyListAtTheZeroBoundary(): void
    {
        $info = self::subjectInfo(SymbolPath::forClass('App', 'Small'), RelativePath::fromString('Small.php'), 1);
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')->willReturn([$info]);
        $repository->method('getSubject')->willReturn((new MetricBag())->with('size.method-count', 3)->with('complexity.wmc', 0));
        $rule = new GodClassRule(new GodClassOptions(minCriteria: 0));

        $finding = $rule->analyze(new AnalysisContext($repository))[0];
        self::assertSame('God Class: 0/1 evaluable criteria matched.', $finding->message);
        self::assertSame('LCOM4 unavailable. TCC unavailable. Class LOC unavailable. Unmatched: WMC 0 < 47.', $finding->recommendation);
    }

    #[Test]
    public function itAdjustsEvaluableCountWhenTccIsMissing(): void
    {
        $rule = new GodClassRule(new GodClassOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // No TCC metric — 3 evaluable, all 3 matched → Error
        $metricBag = (new MetricBag())
            ->with('complexity.wmc', 50)
            ->with('cohesion.lcom', 4)
            ->with('size.class-loc', 350)
            ->with('size.method-count', 10)
            ->with('design.is-readonly', 0);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
        self::assertSame(3, $findings[0]->metricValue);
        self::assertSame('God Class: 3/3 evaluable criteria matched: WMC 50 >= 47, LCOM4 4 >= 3, class LOC 350 >= 300.', $findings[0]->message);
        self::assertSame('TCC unavailable.', $findings[0]->recommendation);
    }

    #[Test]
    public function itDoesNotFlagWhenTccAndLcomAreMissing(): void
    {
        $rule = new GodClassRule(new GodClassOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        // Only WMC and classLoc — 2 evaluable, minCriteria=3 → no finding
        $metricBag = (new MetricBag())
            ->with('complexity.wmc', 50)
            ->with('size.class-loc', 350)
            ->with('size.method-count', 10)
            ->with('design.is-readonly', 0);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itRespectsCustomThresholds(): void
    {
        $rule = new GodClassRule(new GodClassOptions(
            wmcThreshold: 20,
            lcomThreshold: 2,
            tccThreshold: 0.5,
            classLocThreshold: 100,
        ));

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())
            ->with('complexity.wmc', 25)
            ->with('cohesion.lcom', 3)
            ->with('cohesion.tcc', 0.2)
            ->with('size.class-loc', 150)
            ->with('size.method-count', 5)
            ->with('design.is-readonly', 0);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(Severity::Error, $findings[0]->severity);
    }

    #[Test]
    public function itListsMatchedCriteriaInMessage(): void
    {
        $rule = new GodClassRule(new GodClassOptions());

        $symbolPath = SymbolPath::forClass('App\Service', 'UserService');
        $classInfo = self::subjectInfo($symbolPath, RelativePath::fromString('src/Service/UserService.php'), 10);

        $metricBag = (new MetricBag())
            ->with('complexity.wmc', 50)
            ->with('cohesion.lcom', 4)
            ->with('cohesion.tcc', 0.329)
            ->with('size.class-loc', 350)
            ->with('size.method-count', 10)
            ->with('design.is-readonly', 0);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')
            ->willReturn([$classInfo]);
        $repository->method('getSubject')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame('God Class: 4/4 evaluable criteria matched: WMC 50 >= 47, LCOM4 4 >= 3, TCC 0.329 < 0.33, class LOC 350 >= 300.', $findings[0]->message);
        self::assertNull($findings[0]->recommendation);
    }

    #[Test]
    public function itHasOptionsDefaults(): void
    {
        $options = GodClassOptions::fromResolved(ResolvedOptionsFixture::values(GodClassOptions::class, ['enabled' => true]));

        self::assertTrue($options->isEnabled());
        self::assertSame(47, $options->wmcThreshold);
        self::assertSame(3, $options->lcomThreshold);
        self::assertSame(0.33, $options->tccThreshold);
        self::assertSame(300, $options->classLocThreshold);
        self::assertSame(3, $options->minCriteria);
        self::assertSame(3, $options->minMethods);
        self::assertTrue($options->excludeReadonly);
    }

    #[Test]
    public function itLoadsOptionsFromArrayWithCustomValues(): void
    {
        $options = GodClassOptions::fromResolved(ResolvedOptionsFixture::values(GodClassOptions::class, [
            'wmc_threshold' => 30,
            'lcom_threshold' => 5,
            'tcc_threshold' => 0.25,
            'class_loc_threshold' => 200,
            'min_criteria' => 2,
            'min_methods' => 5,
            'exclude_readonly' => false,
        ]));

        self::assertTrue($options->isEnabled());
        self::assertSame(30, $options->wmcThreshold);
        self::assertSame(5, $options->lcomThreshold);
        self::assertSame(0.25, $options->tccThreshold);
        self::assertSame(200, $options->classLocThreshold);
        self::assertSame(2, $options->minCriteria);
        self::assertSame(5, $options->minMethods);
        self::assertFalse($options->excludeReadonly);
    }

    #[Test]
    public function itLoadsOptionsFromArrayWithDualKey(): void
    {
        $options = GodClassOptions::fromResolved(ResolvedOptionsFixture::values(GodClassOptions::class, [
            'wmcThreshold' => 30,
            'lcomThreshold' => 5,
            'tccThreshold' => 0.25,
            'classLocThreshold' => 200,
            'minCriteria' => 2,
            'minMethods' => 5,
            'excludeReadonly' => false,
        ]));

        self::assertSame(30, $options->wmcThreshold);
        self::assertSame(5, $options->lcomThreshold);
        self::assertSame(0.25, $options->tccThreshold);
        self::assertSame(200, $options->classLocThreshold);
        self::assertSame(2, $options->minCriteria);
        self::assertSame(5, $options->minMethods);
        self::assertFalse($options->excludeReadonly);
    }

    #[Test]
    public function itUsesConstructorDefaultsForAnEmptyBodyAndHonoursExplicitDisablement(): void
    {
        self::assertEquals(new GodClassOptions(), GodClassOptions::fromResolved(ResolvedOptionsFixture::values(GodClassOptions::class, [])));
        self::assertFalse(GodClassOptions::fromResolved(ResolvedOptionsFixture::values(GodClassOptions::class, ['enabled' => false]))->isEnabled());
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
        $repository->method('getSubject')->willReturn(
            (new MetricBag())
                ->with('complexity.wmc', 50)
                ->with('cohesion.lcom', 4)
                ->with('cohesion.tcc', 0.1)
                ->with('size.class-loc', 350)
                ->with('size.method-count', 10)
                ->with('design.is-readonly', 0),
        );

        $findings = (new GodClassRule(new GodClassOptions()))
            ->analyze(new AnalysisContext($repository));

        self::assertCount(2, $findings);
        $subjects = array_map(static fn($finding): string => $finding->subject->toCanonical(), $findings);
        sort($subjects);
        self::assertSame([
            'declaration:class:App\\Service\\Twin@src/A.php',
            'declaration:class:App\\Service\\Twin@src/B.php',
        ], $subjects);
    }

    private static function populationSession(string $producer, bool $selected = true): PopulationSession
    {
        return new PopulationSession((new ChannelPublication(new RuleEnablement([new EnablementDecision(
            new SelectionCellAddress($producer, new FindingChannel($producer), SymbolLevel::Class_, ChannelSelectionRole::Selectable),
            new AuthoredCellDecision($selected ? CellSwitch::On : CellSwitch::Off, CellAdmission::Direct),
        )], null)))->publishes(...));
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
