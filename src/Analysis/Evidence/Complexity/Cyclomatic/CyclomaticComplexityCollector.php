<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic;

use Override;
use PhpParser\Node;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AbstractCollector;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableMetricsProviderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassMetricsProviderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareTrait;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\CallableKind;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use SplFileInfo;

/**
 * Collects Cyclomatic Complexity metrics for methods and functions.
 *
 * Metric format: ccn:{FQN}
 * Example: complexity.ccn:App\Service\UserService::calculate
 */
final class CyclomaticComplexityCollector extends AbstractCollector implements CallableMetricsProviderInterface, ClassMetricsProviderInterface, DeclarationIndexAwareInterface
{
    use DeclarationIndexAwareTrait;
    private const NAME = 'cyclomatic-complexity';

    public function __construct()
    {
        $this->visitor = new CyclomaticComplexityVisitor();
    }

    public function getName(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function provides(): array
    {
        return [MetricName::COMPLEXITY_CCN, MetricName::COMPLEXITY_WMC];
    }

    /**
     * @param Node[] $ast
     */
    public function collect(SplFileInfo $file, array $ast): MetricBag
    {
        $bag = new MetricBag();

        \assert($this->visitor instanceof CyclomaticComplexityVisitor);

        foreach ($this->visitor->getComplexities() as $fqn => $complexity) {
            $bag = $bag->with(MetricName::COMPLEXITY_CCN . ':' . $fqn, $complexity);
        }

        return $bag;
    }

    /**
     * @return list<CallableWithMetrics>
     */
    public function getCallablesWithMetrics(RelativePath $file): array
    {
        \assert($this->visitor instanceof CyclomaticComplexityVisitor);

        return $this->visitor->getCallablesWithMetrics($file);
    }

    public function getClassesWithMetrics(RelativePath $file): array
    {
        \assert($this->visitor instanceof CyclomaticComplexityVisitor);
        $callables = $this->visitor->getCallablesWithMetrics($file);
        $classes = [];
        foreach ($this->visitor->getNamedClasses() as $named) {
            $logical = SymbolPath::forClass($named['namespace'], $named['name']);
            $classes[] = $this->classWithMetrics(
                $logical,
                $file,
                $named['position'],
                $named['line'],
                fn(string $owner): MetricBag => $this->methodWeights($owner, $callables),
            );
        }

        return $classes;
    }

    /** @param list<CallableWithMetrics> $callables */
    private function methodWeights(string $owner, array $callables): MetricBag
    {
        $sum = $count = $maximum = $ties = 0;
        $line = null;
        foreach ($callables as $callable) {
            if ($callable->kind !== CallableKind::Method || $callable->classAggregationOwner?->toCanonical() !== $owner) {
                continue;
            }

            $weight = $callable->metrics->require(MetricName::COMPLEXITY_CCN);
            $sum += $weight;
            ++$count;
            if ($weight > $maximum) {
                $maximum = $weight;
                $line = $callable->sourceLine;
                $ties = 1;
            } elseif ($weight === $maximum) {
                ++$ties;
            }
        }

        $bag = (new MetricBag())->with(MetricName::COMPLEXITY_WMC, $sum);
        if ($count === 0) {
            return $bag;
        }
        $methods = ['count' => $count, 'max' => $maximum, 'ties' => $ties];
        if ($line > 0) {
            $methods['line'] = $line;
        }

        return $bag->withEntry('wmc.methods', $methods);
    }

    /**
     * @return list<MetricDefinition>
     */
    #[Override]
    public function getMetricDefinitions(): array
    {
        return [
            new MetricDefinition(
                name: MetricName::COMPLEXITY_WMC,
                collectedAt: SymbolLevel::Class_,
                aggregations: [
                    SymbolLevel::Namespace_->value => [AggregationStrategy::Sum, AggregationStrategy::Average, AggregationStrategy::Max],
                    SymbolLevel::Project->value => [AggregationStrategy::Sum, AggregationStrategy::Average, AggregationStrategy::Max],
                ],
            ),
            new MetricDefinition(
                name: MetricName::COMPLEXITY_CCN,
                collectedAt: SymbolLevel::Callable,
                aggregations: [
                    SymbolLevel::Class_->value => [
                        AggregationStrategy::Sum,
                        AggregationStrategy::Average,
                        AggregationStrategy::Max,
                    ],
                    SymbolLevel::Namespace_->value => [
                        AggregationStrategy::Sum,
                        AggregationStrategy::Average,
                        AggregationStrategy::Max,
                        AggregationStrategy::Percentile95,
                    ],
                    SymbolLevel::Project->value => [
                        AggregationStrategy::Sum,
                        AggregationStrategy::Average,
                        AggregationStrategy::Max,
                        AggregationStrategy::Percentile95,
                    ],
                ],
            ),
        ];
    }
}
