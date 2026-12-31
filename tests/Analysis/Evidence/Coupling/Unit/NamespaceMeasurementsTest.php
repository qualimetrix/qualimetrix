<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Coupling\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\CboOptions;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\CboRule;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\NamespaceCboOptions;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceMeasurements;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceRoster;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceTree;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\RemovedCodeNamespaces;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Population\PopulationSession;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(NamespaceMeasurements::class)]
#[CoversClass(NamespaceRoster::class)]
final class NamespaceMeasurementsTest extends TestCase
{
    #[Test]
    #[TestWith(['complete', 1])]
    #[TestWith(['missing aggregate', 0])]
    #[TestWith(['duplicate instead of second', 0])]
    #[TestWith(['duplicate alongside second', 0])]
    #[TestWith(['missing count', 0])]
    #[TestWith(['missing measurement', 0])]
    #[TestWith(['missing graph fact', 0])]
    #[TestWith(['below minimum', 1])]
    public function itRequiresEvidenceForEachDeclaredNamespace(string $scenario, int $evaluated): void
    {
        $metrics = self::createStub(MetricRepositoryInterface::class);
        $graph = self::createStub(DependencyGraphInterface::class);
        $facts = $members = $rows = [];
        foreach (['App\A', 'App\B'] as $name) {
            $path = DeclarationPath::of(SymbolPath::forClass($name, 'X'), RelativePath::fromString('X.php'), DeclarationOrdinal::fromRank(0));
            $members[] = new SymbolInfo(MetricSubject::declaration($path), $path->file, 1);
            $facts[] = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
            $rows[] = new SymbolInfo(SymbolPath::forNamespace($name), null, null);
        }
        if ($scenario === 'missing graph fact') {
            array_pop($facts);
        }
        $graph->method('getClassLikeDeclarations')->willReturn($facts);
        $metrics->method('allClassDeclarations')->willReturn($members);
        $metrics->method('all')->willReturn(match ($scenario) {
            'missing aggregate' => [$rows[0]],
            'duplicate instead of second' => [$rows[0], $rows[0]],
            'duplicate alongside second' => [$rows[0], $rows[1], $rows[0]],
            default => $rows,
        });
        $values = ['size.class-count' => 1, 'coupling.cbo-own' => 0, 'coupling.ca-own' => 0, 'coupling.ce-own' => 0];
        if ($scenario === 'missing count') {
            unset($values['size.class-count']);
        } elseif ($scenario === 'missing measurement') {
            unset($values['coupling.cbo-own']);
        }
        $metrics->method('get')->willReturn(MetricBag::fromArray($values));
        $scope = new ProjectScopeJudgement(removedCode: RemovedCodeNamespaces::none(), projectSources: ['changed' => false, 'covered' => true]);
        $session = new PopulationSession(static fn(): bool => true);
        $item = new PolicyObligation(CboRule::NAME, 'measurement', new FindingChannel(CboRule::NAME), SymbolLevel::Namespace_, 'Measurements');
        $session->trackPolicy(new PolicyCoverage([], [['obligation' => $item, 'state' => 'unjudged', 'reasons' => [], 'breaches' => []]]), static fn(): bool => false);
        $session->policy?->enterRule([CboRule::NAME]);
        $context = new AnalysisContext($metrics, $graph, new NamespaceTree(['App\A', 'App\B']), projectScope: $scope);
        $rule = new CboRule(new CboOptions(namespace: new NamespaceCboOptions(enabled: true, minClassCount: $scenario === 'below minimum' ? 2 : 1)));
        $findings = $rule->analyzeLevel(SymbolLevel::Namespace_, $context->withPopulationTrace($session));
        $session->policy?->verifyRule($findings);
        $policy = $session->freeze()->policy;
        self::assertSame($evaluated, $policy?->evaluated);
        self::assertSame(1 - $evaluated, $policy->unjudged);
        if ($scenario === 'duplicate alongside second') {
            self::assertSame(['App\A: Expected exactly one aggregate observation.'], $policy->answers[0]['reasons']);
        }
    }
}
