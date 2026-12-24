<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\ArchitectureJudgement;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuild;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryFactoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\LevelActivity;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExclusionStats;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionResult;
use Qualimetrix\Analysis\Finding\Contract\RulePublicationInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalProject;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswersInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Run\ArchitectureJudgement\ArchitectureJudgement;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;
use RuntimeException;

#[CoversClass(ArchitectureJudgement::class)]
final class ArchitectureJudgementTest extends TestCase
{
    /** A verdict about the policy itself says nothing about the link or class an expectation asks for. */
    #[Test]
    public function itLeavesOutOtherChannelsOfTheRulesItRuns(): void
    {
        $rules = self::createStub(RuleExecutionInterface::class);
        $rules->method('execute')->willReturnCallback(static function (AnalysisContext $context, ?string $producer): RuleExecutionResult {
            $findings = [self::finding((string) $producer, (string) $producer), self::finding((string) $producer, 'architecture.about-the-policy')];

            return new RuleExecutionResult($findings, $findings, new RuleExclusionStats(), LevelActivity::empty());
        });

        $judged = $this->judgement($rules, self::createStub(LayerPolicyPreparationInterface::class))->judge(new HypotheticalProject([], [], [], []));

        self::assertSame([
            'architecture.layer-violation', 'architecture.internal-access', 'architecture.group-cycle',
            'architecture.forbidden-reach', 'architecture.unassigned-class',
        ], array_map(static fn(Finding $finding): string => $finding->channel()->code, $judged->findings));
    }

    #[Test]
    public function itLeavesNoPreparedPolicyBehindAFailure(): void
    {
        $rules = self::createStub(RuleExecutionInterface::class);
        $rules->method('execute')->willThrowException(new RuntimeException('exhausted'));
        $policy = $this->createMock(LayerPolicyPreparationInterface::class);
        $policy->expects(self::once())->method('prepare');
        $policy->expects(self::once())->method('reset');

        $this->expectExceptionMessage('exhausted');
        $this->judgement($rules, $policy)->judge(new HypotheticalProject([], [], [], []));
    }

    private function judgement(RuleExecutionInterface $rules, LayerPolicyPreparationInterface $policy): ArchitectureJudgement
    {
        $graphs = self::createStub(DependencyGraphBuilderInterface::class);
        $graphs->method('build')->willReturn(new DependencyGraphBuild(self::createStub(DependencyGraphInterface::class), []));
        $publication = self::createStub(RulePublicationInterface::class);
        $publication->method('publishable')->willReturnArgument(0);

        return new ArchitectureJudgement(
            $graphs,
            $policy,
            self::createStub(LayerAnswersInterface::class),
            self::createStub(MetricRepositoryFactoryInterface::class),
            self::createStub(RuleConfigurationInterface::class),
            $rules,
            $publication,
        );
    }

    private static function finding(string $rule, string $channel): Finding
    {
        return new Finding(
            location: Location::none(),
            subject: MetricSubject::aggregate(SymbolPath::forProject()),
            symbolPath: SymbolPath::forProject(),
            ruleName: $rule,
            code: $channel,
            message: 'objects',
            severity: Severity::Warning,
        );
    }
}
