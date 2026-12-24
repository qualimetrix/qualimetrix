<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Coupling\Unit\Efferent;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\ClassEfferentOptions;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\EfferentOptions;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\EfferentRule;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\NamespaceEfferentOptions;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Population\PopulationSession;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(EfferentRule::class)]
final class EfferentRuleTest extends TestCase
{
    #[Test]
    public function itJudgesAClassOnItsOutgoingDependenciesWhateverUsesIt(): void
    {
        $context = self::classes([
            'Popular' => ['coupling.ca' => 50, 'coupling.ce' => 3, 'coupling.cbo' => 53],
            'Greedy' => ['coupling.ca' => 0, 'coupling.ce' => 20, 'coupling.cbo' => 20],
            'Growing' => ['coupling.ca' => 1, 'coupling.ce' => 14, 'coupling.cbo' => 15],
        ]);
        $findings = (new EfferentRule(new EfferentOptions(class: new ClassEfferentOptions(enabled: true))))->analyze($context);

        self::assertSame([
            ['Greedy', Severity::Error, 20, 20, 'Class depends on 20 classes (Ce: 20, threshold: 20)'],
            ['Growing', Severity::Warning, 14, 14, 'Class depends on 14 classes (Ce: 14, threshold: 14)'],
        ], array_map(self::describe(...), $findings));
    }

    #[Test]
    public function itJudgesANamespaceOnItsOwnDeclarations(): void
    {
        $session = new PopulationSession(static fn(): bool => true);
        $context = self::namespaces([
            'App\\Own' => ['size.enum-count' => 1, 'coupling.ce' => 90, 'coupling.ce-own' => 1],
            'App\\Subtree' => ['size.class-count' => 1, 'coupling.ce' => 90, 'coupling.ce-own' => 0],
            'App\\Empty' => ['size.class-count.sum' => 9, 'coupling.ce' => 90, 'coupling.ce-own' => 0],
        ])->withPopulationTrace($session);
        $rule = new EfferentRule(new EfferentOptions(namespace: new NamespaceEfferentOptions(true, 1, 1)));

        self::assertSame(
            [['Own', Severity::Error, 1, 1, 'Namespace depends on 1 class outside it (Ce: 1, threshold: 1)']],
            array_map(self::describe(...), $rule->analyze($context)),
        );
        $population = $session->freeze();
        self::assertSame(2, $population->judgedCount());
        self::assertSame(1, $population->unjudgedCount());
        self::assertSame('own-types', $population->abstentions()[0]->gate);
        self::assertSame('namespace', $population->abstentions()[0]->unit);
    }

    #[Test]
    public function itRunsNoLevelThatWasNotSwitchedOn(): void
    {
        $rule = new EfferentRule(new EfferentOptions());

        self::assertSame([], $rule->analyze(self::classes(['Greedy' => ['coupling.ce' => 99]])));
        self::assertSame([], $rule->analyzeLevel(SymbolLevel::Namespace_, self::namespaces(['App' => ['size.class-count' => 9, 'coupling.ce-own' => 99]])));
    }

    /** @return array{string, Severity, int|float|null, int|float|null, string} */
    private static function describe(Finding $finding): array
    {
        $path = $finding->symbolPath;
        $name = $path->type ?? substr((string) strrchr((string) $path->namespace, '\\'), 1);

        return [$name, $finding->severity, $finding->metricValue, $finding->threshold, $finding->message];
    }

    /** @param array<string, array<string, int>> $metrics by class name */
    private static function classes(array $metrics): AnalysisContext
    {
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('allClassDeclarations')->willReturn(array_map(static function (string $name): SymbolInfo {
            $file = RelativePath::fromString("src/{$name}.php");

            return new SymbolInfo(MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App', $name), $file, DeclarationOrdinal::fromRank(0))), $file, 1);
        }, array_keys($metrics)));
        $repository->method('getSubject')->willReturnCallback(static fn(MetricSubject $subject): MetricBag => MetricBag::fromArray($metrics[(string) $subject->toSymbolPath()->type]));

        return new AnalysisContext($repository);
    }

    /** @param array<string, array<string, int>> $metrics by namespace */
    private static function namespaces(array $metrics): AnalysisContext
    {
        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')->willReturn(array_map(static fn(string $name): SymbolInfo => new SymbolInfo(SymbolPath::forNamespace($name), null, null), array_keys($metrics)));
        $repository->method('get')->willReturnCallback(static fn(SymbolPath $path): MetricBag => MetricBag::fromArray($metrics[(string) $path->namespace]));

        return new AnalysisContext($repository);
    }
}
