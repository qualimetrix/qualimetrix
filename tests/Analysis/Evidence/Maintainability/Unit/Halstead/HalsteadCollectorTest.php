<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Maintainability\Unit\Halstead;

use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Maintainability\Halstead\HalsteadCollector;
use Qualimetrix\Analysis\Evidence\Maintainability\Halstead\HalsteadMetrics;
use Qualimetrix\Analysis\Evidence\Maintainability\Halstead\HalsteadVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Core\Ast\CaptureMarking;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolLevel;
use SplFileInfo;

#[CoversClass(HalsteadCollector::class)]
#[CoversClass(HalsteadVisitor::class)]
#[CoversClass(HalsteadMetrics::class)]
final class HalsteadCollectorTest extends TestCase
{
    private HalsteadCollector $collector;

    protected function setUp(): void
    {
        $this->collector = new HalsteadCollector();
    }

    #[Test]
    public function itGetsName(): void
    {
        self::assertSame('halstead', $this->collector->getName());
    }

    #[Test]
    public function itProvides(): void
    {
        $provides = $this->collector->provides();

        self::assertContains('maintainability.halstead.volume', $provides);
        self::assertContains('maintainability.halstead.difficulty', $provides);
        self::assertContains('maintainability.halstead.effort', $provides);
        self::assertContains('maintainability.halstead.bugs', $provides);
        self::assertContains('maintainability.halstead.time', $provides);
        self::assertNotContains('methodLoc', $provides);
        self::assertNotContains('size.method-statement-count', $provides);
    }

    #[Test]
    public function itReportsZeroMetricsForEmptyMethod(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function empty(): void
    {
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(0.0, $metrics->get('maintainability.halstead.volume:App\Test::empty'));
        self::assertSame(0.0, $metrics->get('maintainability.halstead.difficulty:App\Test::empty'));
        self::assertSame(0.0, $metrics->get('maintainability.halstead.effort:App\Test::empty'));
        self::assertSame(0.0, $metrics->get('maintainability.halstead.bugs:App\Test::empty'));
        self::assertSame(0.0, $metrics->get('maintainability.halstead.time:App\Test::empty'));
    }

    #[Test]
    public function itCalculatesVolumeForSimpleMethodWithAssignment(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Operators: return, +  (2 unique, 2 total)
        // Operands: $a, $b (2 unique, 2 total)
        // Volume should be > 0
        $volume = $metrics->get('maintainability.halstead.volume:App\Test::add');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesExactHalsteadValuesForSimpleAddMethod(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Exact
{
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }
}
PHP;

        $halstead = $this->collectHalsteadMetrics($code, 'App\Exact::add');

        // Type hints (int params, :int return) are NOT counted per HalsteadVisitor policy.
        // Operators: return, + → n1=2, N1=2
        // Operands: $a, $b (unique=2, total=4: params + body references)
        self::assertSame(2, $halstead->n1, 'Expected 2 unique operators (return, +)');
        self::assertSame(2, $halstead->N1, 'Expected 2 total operators');
        self::assertSame(2, $halstead->n2, 'Expected 2 unique operands ($a, $b)');
        self::assertSame(4, $halstead->N2, 'Expected 4 total operands (params + body)');

        // n = n1 + n2 = 4 (vocabulary)
        self::assertSame(4, $halstead->vocabulary());
        // N = N1 + N2 = 6 (length)
        self::assertSame(6, $halstead->length());
        // V = N * log2(n) = 6 * log2(4) = 6 * 2.0 = 12.0
        self::assertEqualsWithDelta(12.0, $halstead->volume(), 0.001);
        // D = (n1/2) * (N2/n2) = (2/2) * (4/2) = 2.0
        self::assertEqualsWithDelta(2.0, $halstead->difficulty(), 0.001);
        // E = D * V = 2.0 * 12.0 = 24.0
        self::assertEqualsWithDelta(24.0, $halstead->effort(), 0.001);
        // B = V / 3000 = 12.0 / 3000 = 0.004
        self::assertEqualsWithDelta(0.004, $halstead->bugs(), 0.0001);
        // T = E / 18 = 24.0 / 18 ≈ 1.3333
        self::assertEqualsWithDelta(1.3333, $halstead->time(), 0.001);
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithMultipleOperators(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Calculator
{
    public function calculate(int $x, int $y): int
    {
        $result = $x + $y;
        $result = $result * 2;
        return $result - 1;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Operators: =, +, =, *, return, - (4 unique types: =, +, *, return, -)
        // Operands: $result, $x, $y, 2, 1 (5 unique)
        $volume = $metrics->get('maintainability.halstead.volume:App\Calculator::calculate');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);

        $difficulty = $metrics->get('maintainability.halstead.difficulty:App\Calculator::calculate');
        self::assertIsFloat($difficulty);
        self::assertGreaterThan(0, $difficulty);
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithControlFlow(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Flow
{
    public function check(int $x): string
    {
        if ($x > 0) {
            return 'positive';
        } else {
            return 'non-positive';
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Operators: if, >, return, else, return (5 total, 3 unique types)
        // Operands: $x, 0, 'positive', 'non-positive' (4 unique)
        $volume = $metrics->get('maintainability.halstead.volume:App\Flow::check');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithMethodCalls(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Service
{
    public function process(object $obj): mixed
    {
        return $obj->getData()->transform();
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Operators: return, ->, -> (3 total, 2 unique)
        // Operands: $obj, getData, transform (3 unique)
        $volume = $metrics->get('maintainability.halstead.volume:App\Service::process');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithBooleanOperators(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Logic
{
    public function check(bool $a, bool $b, bool $c): bool
    {
        return $a && $b || !$c;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Operators: return, &&, ||, ! (4 unique, 4 total)
        // Operands: $a, $b, $c (3 unique, 3 total)
        $volume = $metrics->get('maintainability.halstead.volume:App\Logic::check');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithNewOperator(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Factory
{
    public function create(): object
    {
        return new \stdClass();
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Operators: return, new (2 unique)
        // Operands: stdClass (1 unique)
        $volume = $metrics->get('maintainability.halstead.volume:App\Factory::create');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithArrayOperations(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class ArrayOps
{
    public function get(array $arr, int $index): mixed
    {
        return $arr[$index];
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Operators: return, [] (2 unique)
        // Operands: $arr, $index (2 unique)
        $volume = $metrics->get('maintainability.halstead.volume:App\ArrayOps::get');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithTernary(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Ternary
{
    public function max(int $a, int $b): int
    {
        return $a > $b ? $a : $b;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Operators: return, >, ?: (3 unique)
        // Operands: $a, $b (2 unique, 4 uses)
        $volume = $metrics->get('maintainability.halstead.volume:App\Ternary::max');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithNullCoalescing(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class NullCoalesce
{
    public function getOrDefault(?string $value): string
    {
        return $value ?? 'default';
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Operators: return, ?? (2 unique)
        // Operands: $value, 'default' (2 unique)
        $volume = $metrics->get('maintainability.halstead.volume:App\NullCoalesce::getOrDefault');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesMetricsForClosure(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithClosure
{
    public function withCallback(): callable
    {
        return function (int $x): int {
            return $x + 1;
        };
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Main method metrics
        self::assertNotNull($metrics->get('maintainability.halstead.volume:App\WithClosure::withCallback'));

        // Closure metrics
        $closureVolume = $metrics->get('maintainability.halstead.volume:App\WithClosure::withCallback::{closure#1}');
        self::assertIsFloat($closureVolume);
        self::assertGreaterThan(0, $closureVolume);
    }

    #[Test]
    public function itCalculatesMetricsForArrowFunction(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithArrow
{
    public function mapper(): callable
    {
        return fn(int $x): int => $x * 2;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Arrow function metrics
        $arrowVolume = $metrics->get('maintainability.halstead.volume:App\WithArrow::mapper::{closure#1}');
        self::assertIsFloat($arrowVolume);
        self::assertGreaterThan(0, $arrowVolume);
    }

    #[Test]
    public function itCalculatesMetricsForGlobalFunction(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Utils;

function helper(int $x): int
{
    return $x + 1;
}
PHP;

        $metrics = $this->collectMetrics($code);

        $volume = $metrics->get('maintainability.halstead.volume:App\Utils\helper');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesMetricsForComplexMethod(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Service;

class ComplexService
{
    public function process(array $items, bool $validate): array
    {
        $result = [];

        foreach ($items as $key => $item) {
            if ($validate && $this->isValid($item)) {
                $value = $item['value'] ?? 0;
                $result[$key] = $value > 50 ? 'high' : 'low';
            }
        }

        return $result;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        $volume = $metrics->get('maintainability.halstead.volume:App\Service\ComplexService::process');
        $difficulty = $metrics->get('maintainability.halstead.difficulty:App\Service\ComplexService::process');
        $effort = $metrics->get('maintainability.halstead.effort:App\Service\ComplexService::process');
        $bugs = $metrics->get('maintainability.halstead.bugs:App\Service\ComplexService::process');
        $time = $metrics->get('maintainability.halstead.time:App\Service\ComplexService::process');

        // Complex method should have higher values
        self::assertGreaterThan(50, $volume);
        self::assertGreaterThan(0, $difficulty);
        self::assertGreaterThan(0, $effort);
        self::assertGreaterThan(0, $bugs);
        self::assertGreaterThan(0, $time);
    }

    #[Test]
    public function itResetsState(): void
    {
        $code1 = <<<'PHP'
<?php

namespace App;

class First
{
    public function method(): int
    {
        return 1 + 2;
    }
}
PHP;

        $code2 = <<<'PHP'
<?php

namespace App;

class Second
{
    public function other(): int
    {
        return 3;
    }
}
PHP;

        // Collect first file
        $this->collectMetrics($code1);

        // Reset
        $this->collector->reset();

        // Collect second file
        $metrics = $this->collectMetrics($code2);

        // Should only contain metrics from second file
        self::assertNull($metrics->get('maintainability.halstead.volume:App\First::method'));
        self::assertNotNull($metrics->get('maintainability.halstead.volume:App\Second::other'));
    }

    #[Test]
    public function itProvidesMetricDefinitions(): void
    {
        $definitions = $this->collector->getMetricDefinitions();

        self::assertCount(5, $definitions);

        $metricNames = array_map(fn($d) => $d->name, $definitions);
        self::assertContains('maintainability.halstead.volume', $metricNames);
        self::assertContains('maintainability.halstead.difficulty', $metricNames);
        self::assertContains('maintainability.halstead.effort', $metricNames);
        self::assertContains('maintainability.halstead.bugs', $metricNames);
        self::assertContains('maintainability.halstead.time', $metricNames);

        // Check collected at level
        foreach ($definitions as $def) {
            self::assertSame(SymbolLevel::Callable, $def->collectedAt);
        }

        // Check aggregations for volume (representative)
        $volumeDef = $definitions[0];
        $classStrategies = $volumeDef->getStrategiesForLevel(SymbolLevel::Class_);
        self::assertContains(AggregationStrategy::Average, $classStrategies);
        self::assertContains(AggregationStrategy::Max, $classStrategies);

        $namespaceStrategies = $volumeDef->getStrategiesForLevel(SymbolLevel::Namespace_);
        self::assertContains(AggregationStrategy::Percentile95, $namespaceStrategies);

        $projectStrategies = $volumeDef->getStrategiesForLevel(SymbolLevel::Project);
        self::assertContains(AggregationStrategy::Percentile95, $projectStrategies);
    }

    #[Test]
    public function itProvidesMethodsWithMetrics(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function method1(): int
    {
        return 1 + 2;
    }

    public function method2(): int
    {
        return 3 * 4;
    }
}
PHP;

        $this->collectMetrics($code);
        $methodsWithMetrics = $this->collector->getCallablesWithMetrics(RelativePath::fromString('src/Test.php'));

        self::assertCount(2, $methodsWithMetrics);

        $method1 = $methodsWithMetrics[0];
        self::assertSame('declaration:callable:App\\Test::method1@src/Test.php', $method1->declarationPath->toCanonical());
        self::assertNotNull($method1->metrics->get('maintainability.halstead.volume'));
        self::assertFalse($method1->metrics->has('methodLoc'));
        self::assertFalse($method1->metrics->has('size.method-statement-count'));
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithCastOperators(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Caster
{
    public function cast(mixed $value): int
    {
        return (int) $value;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        $volume = $metrics->get('maintainability.halstead.volume:App\Caster::cast');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithIncrementDecrement(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Counter
{
    public function count(): int
    {
        $i = 0;
        $i++;
        ++$i;
        $i--;
        return $i;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        $volume = $metrics->get('maintainability.halstead.volume:App\Counter::count');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithCompoundAssignment(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Compound
{
    public function accumulate(int $x): int
    {
        $sum = 0;
        $sum += $x;
        $sum *= 2;
        $sum -= 1;
        return $sum;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        $volume = $metrics->get('maintainability.halstead.volume:App\Compound::accumulate');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithTryCatch(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Exceptional
{
    public function risky(): void
    {
        try {
            throw new \RuntimeException('error');
        } catch (\RuntimeException $e) {
            return;
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        $volume = $metrics->get('maintainability.halstead.volume:App\Exceptional::risky');
        self::assertIsFloat($volume);
        self::assertGreaterThan(0, $volume);
    }

    #[Test]
    public function itCalculatesMetricsForMethodWithLoops(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Looper
{
    public function loop(array $items): int
    {
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $sum += $i;
        }
        foreach ($items as $item) {
            $sum += $item;
        }
        while ($sum > 100) {
            $sum--;
        }
        return $sum;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        $volume = $metrics->get('maintainability.halstead.volume:App\Looper::loop');
        self::assertIsFloat($volume);
        self::assertGreaterThan(50, $volume); // Complex method
    }

    #[Test]
    public function itDoesNotAttributeAnonymousClassMethodsToOuterClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Outer
{
    public function simple(): int
    {
        return 1;
    }

    public function factory(): object
    {
        return new class {
            public function innerComplex(): int
            {
                $a = 1 + 2;
                $b = $a * 3;
                $c = $b - $a;
                return $c + $a + $b;
            }
        };
    }

    public function afterAnonymous(): int
    {
        return 2 + 3;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // simple should have low volume (just return + literal)
        $simpleVolume = $metrics->get('maintainability.halstead.volume:App\Outer::simple');
        self::assertIsFloat($simpleVolume);
        self::assertGreaterThan(0, $simpleVolume);

        // factory should have minimal volume — anonymous class operators/operands should NOT leak
        $factoryVolume = $metrics->get('maintainability.halstead.volume:App\Outer::factory');
        self::assertIsFloat($factoryVolume);
        // factory only has 'return' and 'new' — should be less than innerComplex would be
        self::assertLessThan(30, $factoryVolume);

        // afterAnonymous should work correctly
        $afterVolume = $metrics->get('maintainability.halstead.volume:App\Outer::afterAnonymous');
        self::assertIsFloat($afterVolume);
        self::assertGreaterThan(0, $afterVolume);

        // Anonymous class methods should NOT appear in metrics
        self::assertNull($metrics->get('maintainability.halstead.volume:App\Outer::innerComplex'));
    }

    /**
     * Closure inside anonymous class method should NOT appear in Halstead metrics of outer class.
     */
    #[Test]
    public function itExcludesClosureInsideAnonymousClassFromOuterMetrics(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Outer
{
    public function outerMethod(): int
    {
        $obj = new class {
            public function innerMethod(): int
            {
                $fn = function() {
                    $a = 1 + 2 + 3;
                    $b = $a * 4;
                    return $a + $b;
                };
                return $fn();
            }
        };
        return 1;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // outerMethod should have low volume — closure inside anonymous class is ignored
        $outerVolume = $metrics->get('maintainability.halstead.volume:App\Outer::outerMethod');
        self::assertIsFloat($outerVolume);
        // Should be small (just 'return', 'new', num:1)
        self::assertLessThan(30, $outerVolume);
    }

    /**
     * Echo statement should be counted as an operator, symmetrically with print.
     */
    #[Test]
    public function itCountsEchoAsOperator(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class EchoTest
{
    public function sayHello(): void
    {
        echo "hello";
    }
}
PHP;

        $halstead = $this->collectHalsteadMetrics($code, 'App\EchoTest::sayHello');

        // Operators: echo (1 unique, 1 total)
        // Operands: str:... (1 unique, 1 total)
        self::assertSame(1, $halstead->n1, 'Expected 1 unique operator (echo)');
        self::assertSame(1, $halstead->N1, 'Expected 1 total operator (echo)');
        self::assertSame(1, $halstead->n2, 'Expected 1 unique operand (string literal)');
    }

    /**
     * Echo and print should be counted as separate operators.
     */
    #[Test]
    public function itCountsEchoAndPrintAsSeparateOperators(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class EchoPrintTest
{
    public function output(): void
    {
        echo "hello";
        print "world";
    }
}
PHP;

        $halstead = $this->collectHalsteadMetrics($code, 'App\EchoPrintTest::output');

        // Operators: echo, print (2 unique, 2 total)
        self::assertSame(2, $halstead->n1, 'Expected 2 unique operators (echo, print)');
        self::assertSame(2, $halstead->N1, 'Expected 2 total operators');
    }

    /**
     * Match arms should be counted as operators, symmetrically with case in switch.
     */
    #[Test]
    public function itCountsMatchArmAsOperator(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class MatchTest
{
    public function classify(int $x): string
    {
        return match($x) {
            1 => 'a',
            2 => 'b',
        };
    }
}
PHP;

        $halstead = $this->collectHalsteadMetrics($code, 'App\MatchTest::classify');

        // Operators: return, match, match_arm, match_arm (3 unique, 4 total)
        // Operands: $x, num:1, str:...(a), num:2, str:...(b) (5 unique, 5 total)
        self::assertSame(3, $halstead->n1, 'Expected 3 unique operators (return, match, match_arm)');
        self::assertSame(4, $halstead->N1, 'Expected 4 total operators (return + match + 2x match_arm)');
    }

    /**
     * Match with default arm should also count the default arm as operator.
     */
    #[Test]
    public function itCountsAllArmsIncludingDefaultInMatchWithDefaultArm(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class MatchDefaultTest
{
    public function label(int $x): string
    {
        return match($x) {
            1 => 'one',
            2 => 'two',
            default => 'other',
        };
    }
}
PHP;

        $halstead = $this->collectHalsteadMetrics($code, 'App\MatchDefaultTest::label');

        // Operators: return, match, match_arm x3 (3 unique, 5 total)
        self::assertSame(3, $halstead->n1, 'Expected 3 unique operators (return, match, match_arm)');
        self::assertSame(5, $halstead->N1, 'Expected 5 total operators (return + match + 3x match_arm)');
    }

    /**
     * Symmetry: switch/case and match should count branch operators similarly.
     */
    #[Test]
    public function itCountsMatchAndSwitchOperatorsSymmetrically(): void
    {
        $switchCode = <<<'PHP'
<?php

namespace App;

class SwitchSymmetry
{
    public function classify(int $x): string
    {
        switch ($x) {
            case 1:
                return 'a';
            case 2:
                return 'b';
        }
        return 'c';
    }
}
PHP;

        $matchCode = <<<'PHP'
<?php

namespace App;

class MatchSymmetry
{
    public function classify(int $x): string
    {
        return match($x) {
            1 => 'a',
            2 => 'b',
        };
    }
}
PHP;

        $switchMetrics = $this->collectHalsteadMetrics($switchCode, 'App\SwitchSymmetry::classify');
        $matchMetrics = $this->collectHalsteadMetrics($matchCode, 'App\MatchSymmetry::classify');

        // switch: switch + 2x case + 3x return = 3 unique, 6 total operators
        // match:  return + match + 2x match_arm = 3 unique, 4 total operators
        // Both should have branch operators counted (case/match_arm), not just the keyword
        self::assertSame(3, $switchMetrics->n1, 'Switch: 3 unique operators (switch, case, return)');
        self::assertSame(3, $matchMetrics->n1, 'Match: 3 unique operators (return, match, match_arm)');

        // Total operators differ due to structural differences, but arms/cases ARE counted
        self::assertGreaterThanOrEqual(4, $matchMetrics->N1, 'Match arms should be counted as operators');
    }

    #[Test]
    public function itDistinguishesFirstClassCallableCapturesFromInvocations(): void
    {
        $code = <<<'PHP'
<?php

class CaptureFactory
{
    public function capture(object $service): void
    {
        normal();
        normal(...);
        $service->run();
        $service->run(...);
        Factory::build();
        Factory::build(...);
    }
}
PHP;

        $halstead = $this->collectHalsteadMetrics($code, 'CaptureFactory::capture');

        // Invocation and capture have distinct operators; captures do not add
        // callable target operands.
        self::assertSame(6, $halstead->n1);
        self::assertSame(6, $halstead->N1);
        self::assertSame(4, $halstead->n2);
        self::assertSame(6, $halstead->N2);
    }

    #[Test]
    #[DataProvider('providePartialApplicationsWithFirstClassCounterparts')]
    public function itCountsPartialApplicationLikeAFirstClassCallableCapture(string $partial, string $capture): void
    {
        $partialMetrics = $this->collectHalsteadMetrics($this->captureClass($partial), 'CaptureFactory::capture');
        $captureMetrics = $this->collectHalsteadMetrics($this->captureClass($capture), 'CaptureFactory::capture');

        self::assertSame($captureMetrics->n1, $partialMetrics->n1);
        self::assertSame($captureMetrics->N1, $partialMetrics->N1);
        self::assertSame($captureMetrics->n2, $partialMetrics->n2);
        self::assertSame($captureMetrics->N2, $partialMetrics->N2);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providePartialApplicationsWithFirstClassCounterparts(): iterable
    {
        yield 'function' => ['normal(?);', 'normal(...);'];
        yield 'method' => ['$service->run(?);', '$service->run(...);'];
        yield 'static method' => ['Factory::build(?);', 'Factory::build(...);'];
        yield 'nullsafe method' => ['$service?->run(?);', '$service->run(...);'];
        yield 'function with a variadic placeholder' => ['normal(?, ...);', 'normal(...);'];
    }

    /**
     * A capture called at once, and the same capture and value with nothing
     * consuming it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function provideCapturesCalledAtOnce(): iterable
    {
        yield 'piped function partial application' => ['$service |> normal(?);', '$service; normal(?);'];
        yield 'piped method first-class callable' => ['$service |> $service->run(...);', '$service; $service->run(...);'];
        yield 'immediately called static partial application' => ['(Factory::build(?))($service);', 'Factory::build(?); $service;'];
        yield 'piped short ternary whose right side never runs' => ['$service |> (normal(?) ?: other(?));', '$service; (normal(?) ?: other(?));'];
    }

    #[Test]
    #[DataProvider('provideCapturesCalledAtOnce')]
    public function itCountsTheTargetOfACaptureCalledAtOnceAsAnOperand(string $calledAtOnce, string $kept): void
    {
        $called = $this->collectHalsteadMetrics($this->captureClass($calledAtOnce), 'CaptureFactory::capture');
        $capture = $this->collectHalsteadMetrics($this->captureClass($kept), 'CaptureFactory::capture');

        // The capture operator stays; the pipe or the call is one more
        // operator, and the target it now runs is one more operand.
        self::assertSame($capture->n1 + 1, $called->n1);
        self::assertSame($capture->N1 + 1, $called->N1);
        self::assertSame($capture->n2 + 1, $called->n2);
        self::assertSame($capture->N2 + 1, $called->N2);
    }

    #[Test]
    public function itCountsTheTargetsOfCapturesInBranchesOfAConsumerAsOperands(): void
    {
        $called = $this->collectHalsteadMetrics($this->captureClass('$service |> ($service ? normal(?) : other(?));'), 'CaptureFactory::capture');
        $capture = $this->collectHalsteadMetrics($this->captureClass('$service; ($service ? normal(?) : other(?));'), 'CaptureFactory::capture');

        // One more operator, the pipe; each branch's target is one more operand.
        self::assertSame($capture->n1 + 1, $called->n1);
        self::assertSame($capture->N1 + 1, $called->N1);
        self::assertSame($capture->n2 + 2, $called->n2);
        self::assertSame($capture->N2 + 2, $called->N2);
    }

    #[Test]
    public function itKeepsBoundArgumentsOfAPartialApplicationAsOrdinaryOperands(): void
    {
        $bound = $this->collectHalsteadMetrics($this->captureClass('normal(?, $service);'), 'CaptureFactory::capture');
        $unbound = $this->collectHalsteadMetrics($this->captureClass('normal(?, ?);'), 'CaptureFactory::capture');

        self::assertSame($unbound->n1, $bound->n1);
        self::assertSame($unbound->N1, $bound->N1);
        self::assertSame($unbound->N2 + 1, $bound->N2);
    }

    private function captureClass(string $statement): string
    {
        return <<<PHP
<?php

class CaptureFactory
{
    public function capture(object \$service): void
    {
        {$statement}
    }
}
PHP;
    }

    #[Test]
    public function itTreatsCloneWithAsLanguageOperatorWithoutFunctionOperand(): void
    {
        $code = <<<'PHP'
<?php

class Duplicator
{
    public function duplicate(object $value): mixed
    {
        return [regular(), clone($value, ['source' => $value])];
    }
}
PHP;

        $halstead = $this->collectHalsteadMetrics($code, 'Duplicator::duplicate');

        // Operators: return, array, call, clone. `clone` is not func:clone.
        self::assertSame(4, $halstead->n1);
        self::assertSame(5, $halstead->N1);
        self::assertSame(3, $halstead->n2);
        self::assertSame(5, $halstead->N2);
    }

    /**
     * A function operand is the function the call invokes: names compare case-insensitively,
     * and `namespace\\f()` is another function than `f()`, `namespace\\clone()` no clone.
     */
    #[Test]
    public function itCountsTheFunctionTheCallInvokesAsTheOperand(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Names
{
    public function cased(string $a): int { return strlen($a) + STRLEN($a); }
    public function relative(string $a): int { return namespace\strlen($a) + strlen($a); }
    public function relativeClone(object $a): object { return namespace\clone($a); }
}
PHP;

        $operands = fn(string $method): array => [
            $this->collectHalsteadMetrics($code, 'App\\Names::' . $method)->n1,
            $this->collectHalsteadMetrics($code, 'App\\Names::' . $method)->n2,
        ];

        // Operators: return, +, call; operands: func:strlen, $a.
        self::assertSame([3, 2], $operands('cased'));
        self::assertSame([3, 3], $operands('relative'));
        // Operators: return, call; operands: func:app\clone, $a.
        self::assertSame([2, 2], $operands('relativeClone'));
    }

    #[Test]
    public function itAttributesPromotedParameterCaptureDefaultOnlyToConstructor(): void
    {
        $code = <<<'PHP'
<?php

class CallbackConfiguration
{
    public const CLASS_CALLBACK = factory(...);
    public mixed $propertyCallback = factory(...);

    public function __construct(public mixed $constructorCallback = factory(...))
    {
    }
}
PHP;

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);
        $visitor = new HalsteadVisitor();
        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $allMetrics = $visitor->getMetrics();
        self::assertSame(['CallbackConfiguration::__construct'], array_keys($allMetrics));
        $halstead = $allMetrics['CallbackConfiguration::__construct'];

        // Only the promoted parameter default belongs to a callable. Its capture
        // is a callable operator and has no func:factory operand.
        self::assertSame(1, $halstead->n1);
        self::assertSame(1, $halstead->N1);
        self::assertSame(1, $halstead->n2);
        self::assertSame(1, $halstead->N2);
    }

    private function collectMetrics(string $code): MetricBag
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $indexAwareVisitor = $this->collector->getVisitor();
        self::assertInstanceOf(DeclarationIndexAwareInterface::class, $indexAwareVisitor);
        $indexAwareVisitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($this->collector->getVisitor());
        $traverser->traverse($ast);

        return $this->collector->collect(new SplFileInfo(__FILE__), $ast);
    }

    /**
     * Helper to get raw HalsteadMetrics for a specific method FQN.
     */
    private function collectHalsteadMetrics(string $code, string $methodFqn): HalsteadMetrics
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);

        $visitor = new HalsteadVisitor();
        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $metrics = $visitor->getMetrics();
        self::assertArrayHasKey($methodFqn, $metrics, "Method {$methodFqn} not found in Halstead metrics");

        return $metrics[$methodFqn];
    }
}
