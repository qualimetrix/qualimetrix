<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Complexity\Unit\Npath;

use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Complexity\Npath\NpathComplexityCollector;
use Qualimetrix\Analysis\Evidence\Complexity\Npath\NpathComplexityVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolLevel;
use SplFileInfo;

#[CoversClass(NpathComplexityCollector::class)]
#[CoversClass(NpathComplexityVisitor::class)]
final class NpathComplexityCollectorTest extends TestCase
{
    private NpathComplexityCollector $collector;

    protected function setUp(): void
    {
        $this->collector = new NpathComplexityCollector();
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideNullOperatorForms(): iterable
    {
        yield 'bare block' => ['{ if ($x) {} if ($y) {} }', 4];
        yield 'declare block' => ['declare(ticks=1) { if ($x) {} }', 2];
        yield 'unset expression' => ['unset($x[$y ?? 0]);', 2];
        yield 'static initializer' => ['static $s = $x ?? 1;', 2];
        yield 'dynamic global' => ['global ${$x ?? $y};', 2];
        yield 'return coalesce' => ['return $x ?? 5;', 2];
        yield 'assignment coalesce' => ['$value = $x ?? 5;', 2];
        yield 'argument coalesce' => ['strlen($x ?? "");', 2];
        yield 'echo coalesce' => ['echo $x ?? 5;', 2];
        yield 'coalesce assignment' => ['$x ??= [];', 2];
        yield 'coalesce chain' => ['return $x ?? $y ?? 5;', 4];
        yield 'condition coalesce' => ['if (($x ?? 0) > 1) {}', 4];
        yield 'condition coalesce assignment' => ['if ($x ??= $y) {}', 4];
        yield 'ordinary return' => ['return $x;', 1];
        yield 'ternary return' => ['return $x ? 1 : 2;', 2];
        yield 'shorthand ternary' => ['return $x ?: 5;', 2];
        yield 'nested ternary' => ['return $x ? 1 : ($y ? 2 : 3);', 4];
        yield 'condition ternary' => ['if (($x ? $y : 0) > 1) {}', 4];
        yield 'boolean and' => ['return $x && $y;', 1];
        yield 'boolean or' => ['return $x || $y;', 1];
        yield 'boolean condition' => ['if ($x && $y) {}', 3];
        yield 'nullsafe return' => ['return $x?->name;', 2];
        yield 'nullsafe chain' => ['return $x?->find()?->name;', 3];
        yield 'nullsafe argument' => ['consume($x?->name);', 2];
        yield 'nullsafe ternary argument' => ['return $x?->find($y ? 1 : 0);', 3];
        yield 'nullsafe condition' => ['if ($x?->name) {}', 3];
    }

    #[Test]
    #[DataProvider('provideNullOperatorForms')]
    public function itPreservesNullOperatorAndControlFormNpath(string $body, int $expected): void
    {
        $metrics = $this->collectFunctionMetrics('<?php function f($x, $y) { ' . $body . ' }');

        self::assertSame($expected, $metrics->get('complexity.npath:f'));
    }

    #[Test]
    public function itGetsName(): void
    {
        self::assertSame('npath-complexity', $this->collector->getName());
    }

    #[Test]
    public function itProvides(): void
    {
        self::assertSame(['complexity.npath'], $this->collector->provides());
    }

    #[Test]
    public function itProvidesMetricDefinitions(): void
    {
        $definitions = $this->collector->getMetricDefinitions();

        self::assertCount(1, $definitions);
        self::assertSame('complexity.npath', $definitions[0]->name);
        self::assertSame(SymbolLevel::Callable, $definitions[0]->collectedAt);
        self::assertSame(
            [AggregationStrategy::Max, AggregationStrategy::Average],
            $definitions[0]->aggregations[SymbolLevel::Class_->value],
        );
    }

    #[Test]
    public function itAssignsNpathOneToEmptyMethod(): void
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

        self::assertSame(1, $metrics->get('complexity.npath:App\Test::empty'));
    }

    #[Test]
    public function itAssignsNpathOneToSimpleMethod(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Service;

class Calculator
{
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('complexity.npath:App\Service\Calculator::add'));
    }

    #[Test]
    public function itIncludesTheCallableStatementBaseForNullsafeAccesses(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function ordinary(object $service): mixed
    {
        return $service->find();
    }

    public function isolated(object $service): mixed
    {
        return $service?->find();
    }

    public function expression(object $service): void
    {
        $service?->find();
    }

    public function chained(object $service): mixed
    {
        return $service?->find()?->name;
    }

    public function ternary(bool $flag): int
    {
        return $flag ? 1 : 0;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // The expression calculator is zero-based: each ?-> adds one branch.
        // The enclosing return statement supplies its own base path.
        self::assertSame(1, $metrics->get('complexity.npath:App\\Test::ordinary'));
        self::assertSame(2, $metrics->get('complexity.npath:App\\Test::isolated'));
        self::assertSame(2, $metrics->get('complexity.npath:App\\Test::expression'));
        self::assertSame(3, $metrics->get('complexity.npath:App\\Test::chained'));
        self::assertSame(2, $metrics->get('complexity.npath:App\\Test::ternary'));
    }

    #[Test]
    public function itAddsNullsafeHopsAtEveryCallableExpressionBoundary(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public object $service;

    public function callWrapper(): mixed
    {
        return consume($this->service?->find());
    }

    public function assignmentWrapper(): void
    {
        $result = $this->service?->find();
    }

    public function propertyWrapper(): mixed
    {
        return $this->service?->find()->name;
    }

    public function echoWrapper(): void
    {
        echo $this->service?->find();
    }

    public function coalesceWrapper(mixed $fallback): mixed
    {
        return $this->service?->find() ?? $fallback;
    }

    public function ternaryWrapper(bool $flag, mixed $fallback): mixed
    {
        return $flag ? $this->service?->find() : $fallback;
    }

    public function ternaryArgument(bool $flag): mixed
    {
        return $this->service?->find($flag ? 1 : 0);
    }

    public function coalesceArgument(mixed $fallback): mixed
    {
        return $this->service?->find($fallback ?? 'default');
    }

    public function arrow(): \Closure
    {
        return fn (): mixed => consume($this->service?->find());
    }

    public mixed $hooked {
        get => consume($this->service?->find());
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // One callable statement base plus one nullsafe hop.
        self::assertSame(2, $metrics->get('complexity.npath:App\\Test::callWrapper'));
        self::assertSame(2, $metrics->get('complexity.npath:App\\Test::assignmentWrapper'));
        self::assertSame(2, $metrics->get('complexity.npath:App\\Test::propertyWrapper'));
        self::assertSame(2, $metrics->get('complexity.npath:App\\Test::echoWrapper'));
        self::assertSame(3, $metrics->get('complexity.npath:App\\Test::coalesceWrapper'));
        self::assertSame(3, $metrics->get('complexity.npath:App\\Test::ternaryWrapper'));
        self::assertSame(3, $metrics->get('complexity.npath:App\\Test::ternaryArgument'));
        self::assertSame(3, $metrics->get('complexity.npath:App\\Test::coalesceArgument'));
        self::assertSame(2, $metrics->get('complexity.npath:App\\Test::arrow::{closure#1}'));
        self::assertSame(2, $metrics->get('complexity.npath:App\\Test::hooked::get'));
    }

    #[Test]
    public function itDoesNotAddTheCallableBaseTwiceForRootNullsafeAccesses(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public object $service;

    public function ternaryArgument(bool $flag): mixed
    {
        return $this->service?->find($flag ? 1 : 0);
    }

    public function coalesceArgument(mixed $fallback): mixed
    {
        return $this->service?->find($fallback ?? 'default');
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(3, $metrics->get('complexity.npath:App\\Test::ternaryArgument'));
        self::assertSame(3, $metrics->get('complexity.npath:App\\Test::coalesceArgument'));
    }

    #[Test]
    public function itCalculatesNpathForSingleIf(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function check(int $x): bool
    {
        if ($x > 0) {
            return true;
        }
        return false;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // NPath = cond(0) + then(1) + skip(1) = 2, then * return(1) = 2
        self::assertSame(2, $metrics->get('complexity.npath:App\Test::check'));
    }

    #[Test]
    public function itCalculatesNpathForIfElse(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function check(int $x): bool
    {
        if ($x > 0) {
            return true;
        } else {
            return false;
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // NPath = cond(0) + then(1) + else(1) = 2
        self::assertSame(2, $metrics->get('complexity.npath:App\Test::check'));
    }

    #[Test]
    public function itMultipliesNpathForTwoSequentialIfs(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function check(int $a, int $b): void
    {
        if ($a > 0) {
            // A
        }
        if ($b > 0) {
            // B
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // First if: NPath = cond(0) + then(1) + skip(1) = 2
        // Second if: NPath = cond(0) + then(1) + skip(1) = 2
        // Sequence: 2 × 2 = 4
        self::assertSame(4, $metrics->get('complexity.npath:App\Test::check'));
    }

    #[Test]
    public function itCalculatesNpathForNestedIf(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function check(int $a, int $b): void
    {
        if ($a > 0) {
            if ($b > 0) {
                // Inner
            }
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Inner if: cond(0) + then(1) + skip(1) = 2
        // Outer if: cond(0) + then(2) + skip(1) = 3
        self::assertSame(3, $metrics->get('complexity.npath:App\Test::check'));
    }

    #[Test]
    public function itCalculatesNpathForWhileLoop(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function loop(int $n): void
    {
        while ($n > 0) {
            $n--;
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // NPath = cond(0) + body(1) + exit(1) = 2
        self::assertSame(2, $metrics->get('complexity.npath:App\Test::loop'));
    }

    #[Test]
    public function itCalculatesNpathForForLoop(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function loop(): void
    {
        for ($i = 0; $i < 10; $i++) {
            // body
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Nejmeh 1988: NPath(for) = NPath(cond) + NPath(body) + 1 = 0 + 1 + 1 = 2
        self::assertSame(2, $metrics->get('complexity.npath:App\Test::loop'));
    }

    #[Test]
    public function itCalculatesNpathForForeach(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function iterate(array $items): void
    {
        foreach ($items as $item) {
            // body
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Foreach NPath = NPath(body) + 1 = 1 + 1 = 2
        self::assertSame(2, $metrics->get('complexity.npath:App\Test::iterate'));
    }

    #[Test]
    public function itCalculatesNpathForSwitch(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function grade(int $score): string
    {
        switch ($score) {
            case 1:
                return 'A';
            case 2:
                return 'B';
            default:
                return 'F';
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // NPath = cond(0) + case1_body(1) + case2_body(1) + default_body(1) = 3
        self::assertSame(3, $metrics->get('complexity.npath:App\Test::grade'));
    }

    #[Test]
    public function itCountsTheNoMatchPathForSwitchWithoutDefault(): void
    {
        $oneCase = $this->collectFunctionMetrics(
            '<?php function f($value) { switch ($value) { case 1: return "one"; } }',
        );
        $equivalentIf = $this->collectFunctionMetrics(
            '<?php function f($value) { if ($value === 1) { return "one"; } }',
        );
        $withDefault = $this->collectFunctionMetrics(
            '<?php function f($value) { switch ($value) { case 1: return "one"; default: return "other"; } }',
        );
        $twoCases = $this->collectFunctionMetrics(
            '<?php function f($value) { switch ($value) { case 1: return "one"; case 2: return "two"; } }',
        );

        self::assertSame(2, $oneCase->get('complexity.npath:f'));
        self::assertSame($equivalentIf->get('complexity.npath:f'), $oneCase->get('complexity.npath:f'));
        self::assertSame(2, $withDefault->get('complexity.npath:f'));
        self::assertSame(3, $twoCases->get('complexity.npath:f'));
    }

    #[Test]
    public function itKeepsMatchWithoutDefaultUnchanged(): void
    {
        $metrics = $this->collectFunctionMetrics(
            '<?php function f($value) { return match ($value) { 1 => "one", 2 => "two" }; }',
        );

        self::assertSame(2, $metrics->get('complexity.npath:f'));
    }

    #[Test]
    public function itCalculatesNpathForTryCatch(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function risky(): void
    {
        try {
            // risky
        } catch (\Exception $e) {
            // handle
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // NPath = try(1) + catch(1) + 1 = 3
        self::assertSame(3, $metrics->get('complexity.npath:App\Test::risky'));
    }

    #[Test]
    public function itCalculatesNpathForTernary(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function conditional(bool $flag): int
    {
        return $flag ? 1 : 0;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Nejmeh: NPath = cond(0) + true(0) + false(0) + 2 = 2
        self::assertSame(2, $metrics->get('complexity.npath:App\Test::conditional'));
    }

    #[Test]
    public function itCalculatesNpathForBooleanAnd(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function check(bool $a, bool $b): bool
    {
        return $a && $b;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Nejmeh: NPath = left(0) + right(0) + 1 = 1; return max(1, 1) = 1
        self::assertSame(1, $metrics->get('complexity.npath:App\Test::check'));
    }

    #[Test]
    public function itCalculatesNpathForBooleanOr(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function check(bool $a, bool $b): bool
    {
        return $a || $b;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Nejmeh: NPath = left(0) + right(0) + 1 = 1; return max(1, 1) = 1
        self::assertSame(1, $metrics->get('complexity.npath:App\Test::check'));
    }

    #[Test]
    public function itCalculatesNpathForNullCoalesce(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function check(?int $a): int
    {
        return $a ?? 0;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // PHP value selection: NPath = left(0) + right(0) + 2 = 2; return max(1, 2) = 2
        self::assertSame(2, $metrics->get('complexity.npath:App\Test::check'));
    }

    #[Test]
    public function itCalculatesNpathForNullCoalesceAssignment(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function check(mixed &$a, mixed $b): void
    {
        if ($a ??= $b) {
            // body
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // ??= is a path-generating decision point, identical to ??:
        // NPath(if) = NPath(cond: $a ??= $b = 0+0+2=2) + NPath(then: 1) + NPath(skip: 1) = 4
        self::assertSame(4, $metrics->get('complexity.npath:App\Test::check'));
    }

    #[Test]
    public function itCalculatesNpathForMatchExpression(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function grade(int $score): string
    {
        return match ($score) {
            1 => 'A',
            2 => 'B',
            default => 'F',
        };
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // NPath = subject(0) + max(1, arm1) + max(1, arm2) + max(1, default) = 3
        self::assertSame(3, $metrics->get('complexity.npath:App\Test::grade'));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideExpressionBearingStatements(): iterable
    {
        yield 'echo expressions' => ['echo $flag ? 1 : 0;', 2];
        yield 'for init condition and loop expressions' => [
            'for ($i = ($init ? 1 : 0); $left && $right; $i += ($step ?? 1)) {}',
            7,
        ];
        yield 'foreach iterable key and value expressions' => [
            'foreach (($choose ? $first : $second) as ${$key ? "a" : "b"} => ${$value ? "a" : "b"}) {}',
            8,
        ];
        yield 'switch subject and case conditions' => [
            'switch ($subject ? 1 : 0) {'
            . 'case ($condition ? 1 : 0): return 1;'
            . 'default: return 2;'
            . '}',
            6,
        ];
    }

    #[Test]
    #[DataProvider('provideExpressionBearingStatements')]
    public function itIncludesEveryExpressionBearingStatementSlot(string $body, int $expected): void
    {
        $metrics = $this->collectFunctionMetrics("<?php function f() { {$body} }");

        self::assertSame($expected, $metrics->get('complexity.npath:f'));
    }

    #[Test]
    public function itKeepsSimpleMatchAndEquivalentSwitchAligned(): void
    {
        $match = $this->collectFunctionMetrics(
            '<?php function f($value) { return match ($value) {'
            . '1 => "one", 2 => "two", default => "other", }; }',
        );
        $switch = $this->collectFunctionMetrics(
            '<?php function f($value) { switch ($value) {'
            . 'case 1: return "one"; case 2: return "two"; default: return "other"; } }',
        );

        self::assertSame(3, $match->get('complexity.npath:f'));
        self::assertSame($match->get('complexity.npath:f'), $switch->get('complexity.npath:f'));
    }

    #[Test]
    public function itCapsNpathAtMaxValue(): void
    {
        // Create many sequential ifs to exceed MAX_NPATH
        // Each if has NPath = cond(0)+then(1)+skip(1) = 2, so 30 sequential ifs give 2^30 > 10^9
        $code = '<?php class Test { public function deep() {';
        for ($i = 0; $i < 30; $i++) {
            $code .= ' if ($x' . $i . ') { $a = 1; } ';
        }
        $code .= ' } }';

        $metrics = $this->collectMetrics($code);

        // Should be capped at MAX_NPATH = 1_000_000_000
        self::assertSame(1_000_000_000, $metrics->get('complexity.npath:Test::deep'));
    }

    #[Test]
    public function itDoesNotAttributeAnonymousClassMethodsToOuterClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Outer
{
    public function simple(): void
    {
    }

    public function factory(): object
    {
        return new class {
            public function innerComplex(): void
            {
                if (true) {
                    if (false) {
                        // nested ifs
                    }
                }
            }
        };
    }

    public function afterAnonymous(): void
    {
        if (true) {
            // one path
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // simple: NPath = 1 (empty)
        self::assertSame(1, $metrics->get('complexity.npath:App\Outer::simple'));

        // factory: NPath = 1 — anonymous class complexity should NOT leak
        self::assertSame(1, $metrics->get('complexity.npath:App\Outer::factory'));

        // afterAnonymous: NPath = cond(0) + then(1) + skip(1) = 2
        self::assertSame(2, $metrics->get('complexity.npath:App\Outer::afterAnonymous'));

        // Anonymous class methods should NOT appear in metrics
        self::assertNull($metrics->get('complexity.npath:App\Outer::innerComplex'));
    }

    #[Test]
    public function itCalculatesNpathForWhileWithBooleanAndCondition(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function loop(bool $a, bool $b): void
    {
        while ($a && $b) {
            $x = 1;
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // NPath = cond(0+0+1=1) + body(1) + exit(1) = 3
        self::assertSame(3, $metrics->get('complexity.npath:App\Test::loop'));
    }

    #[Test]
    public function itCalculatesNpathForWhileWithTripleBooleanOrCondition(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function loop(bool $a, bool $b, bool $c): void
    {
        while ($a || $b || $c) {
            $x = 1;
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // ($a || $b) has NPath=0+0+1=1, then (($a || $b) || $c) has NPath=1+0+1=2
        // NPath = cond(2) + body(1) + exit(1) = 4
        self::assertSame(4, $metrics->get('complexity.npath:App\Test::loop'));
    }

    #[Test]
    public function itCalculatesNpathForDoWhileWithBooleanAndCondition(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function loop(bool $a, bool $b): void
    {
        do {
            $x = 1;
        } while ($a && $b);
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // NPath = cond(0+0+1=1) + body(1) + exit(1) = 3
        self::assertSame(3, $metrics->get('complexity.npath:App\Test::loop'));
    }

    #[Test]
    public function itCalculatesNpathForForWithBooleanAndCondition(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function loop(int $n, bool $flag): void
    {
        for ($i = 0; $i < $n && $flag; $i++) {
            $x = 1;
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Nejmeh 1988: NPath(for) = NPath(cond: 0+0+1=1) + NPath(body: 1) + 1 = 3
        self::assertSame(3, $metrics->get('complexity.npath:App\Test::loop'));
    }

    #[Test]
    public function itCalculatesNpathForForeachWithNoConditionExpression(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function iterate(array $items): void
    {
        foreach ($items as $item) {
            $x = 1;
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Foreach NPath = NPath(body) + 1 = 1 + 1 = 2
        self::assertSame(2, $metrics->get('complexity.npath:App\Test::iterate'));
    }

    #[Test]
    public function itCalculatesNpathForWhileWithTernaryCondition(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function loop(bool $a, int $b, int $c): void
    {
        while ($a ? $b : $c) {
            $x = 1;
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Ternary condition NPath = cond(0) + true(0) + false(0) + 2 = 2
        // NPath = cond(2) + body(1) + exit(1) = 4
        self::assertSame(4, $metrics->get('complexity.npath:App\Test::loop'));
    }

    /**
     * Fix 3: if ($a && $b) should have NPath reflecting the condition complexity.
     */
    #[Test]
    public function itCalculatesNpathForIfWithBooleanAndCondition(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function check(bool $a, bool $b): void
    {
        if ($a && $b) {
            // body
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // NPath(if) = NPath(cond: $a && $b = 0+0+1=1) + NPath(then: 1) + NPath(skip: 1) = 3
        self::assertSame(3, $metrics->get('complexity.npath:App\Test::check'));
    }

    /**
     * Fix 3: elseif condition should also be evaluated.
     */
    #[Test]
    public function itCalculatesNpathForIfElseifWithBooleanConditions(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function check(bool $a, bool $b, bool $c, bool $d): void
    {
        if ($a && $b) {
            // body1
        } elseif ($c || $d) {
            // body2
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // NPath(if) = NPath(cond1: $a && $b = 1) + NPath(then1: 1)
        //           + NPath(cond2: $c || $d = 1) + NPath(then2: 1)
        //           + NPath(skip: 1) = 5
        self::assertSame(5, $metrics->get('complexity.npath:App\Test::check'));
    }

    /**
     * Fix 5: Arrow function with conditional logic should be handled by NPath.
     */
    #[Test]
    public function itCalculatesNpathForArrowFunctionWithTernary(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function getMapper(): callable
    {
        return fn($x) => $x > 0 ? $x * 2 : 0;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Method itself: NPath = 1
        self::assertSame(1, $metrics->get('complexity.npath:App\Test::getMapper'));

        // Arrow function: NPath = ternary cond(0) + true(0) + false(0) + 2 = 2
        self::assertSame(2, $metrics->get('complexity.npath:App\Test::getMapper::{closure#1}'));
    }

    /**
     * Fix 5: Arrow function with simple expression.
     */
    #[Test]
    public function itAssignsNpathOneToSimpleArrowFunction(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function getDoubler(): callable
    {
        return fn($x) => $x * 2;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Arrow function with no branching: NPath = 1
        self::assertSame(1, $metrics->get('complexity.npath:App\Test::getDoubler::{closure#1}'));
    }

    /**
     * Ternary inside an assignment should be detected via Assign recursion.
     */
    #[Test]
    public function itDetectsTernaryInAssignmentViaAssignRecursion(): void
    {
        $code = <<<'PHP'
<?php
function f($x) { $r = $x ? "a" : "b"; }
PHP;

        $metrics = $this->collectFunctionMetrics($code);

        // $r = $x ? "a" : "b" -> Assign recurses into Ternary
        // Ternary NPath = cond(0) + true(0) + false(0) + 2 = 2; stmt max(1, 2) = 2
        self::assertSame(2, $metrics->get('complexity.npath:f'));
    }

    /**
     * Null coalesce inside an assignment should be detected via Assign recursion.
     */
    #[Test]
    public function itDetectsCoalesceInAssignmentViaAssignRecursion(): void
    {
        $code = <<<'PHP'
<?php
function f($x) { $r = $x ?? "b"; }
PHP;

        $metrics = $this->collectFunctionMetrics($code);

        // $r = $x ?? "b" -> Assign recurses into Coalesce
        // Coalesce NPath = left(0) + right(0) + 2 = 2; stmt max(1, 2) = 2
        self::assertSame(2, $metrics->get('complexity.npath:f'));
    }

    /**
     * Closure inside anonymous class method should NOT appear in NPath metrics of outer class.
     */
    #[Test]
    public function itExcludesClosureInsideAnonymousClassFromOuterMetrics(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Outer
{
    public function outerMethod(): void
    {
        $obj = new class {
            public function innerMethod(): void
            {
                $fn = function() {
                    if (true) { return 1; }
                    return 0;
                };
            }
        };
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // outerMethod: NPath = 1 — closure inside anonymous class is ignored
        self::assertSame(1, $metrics->get('complexity.npath:App\Outer::outerMethod'));
    }

    /**
     * ArrowFunction inside anonymous class method should NOT appear in NPath metrics of outer class.
     */
    #[Test]
    public function itExcludesArrowFunctionInsideAnonymousClassFromOuterMetrics(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Outer
{
    public function outerMethod(): void
    {
        $obj = new class {
            public function innerMethod(): void
            {
                $fn = fn() => true;
            }
        };
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // outerMethod: NPath = 1 — arrow function inside anonymous class is ignored
        self::assertSame(1, $metrics->get('complexity.npath:App\Outer::outerMethod'));
    }

    /**
     * BooleanNot should recurse into its operand for NPath calculation.
     */
    #[Test]
    public function itRecursesIntoBooleanNotOperandForNpathCalculation(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Foo
{
    public function bar(bool $a, bool $b): int
    {
        if (!($a && $b)) { return 1; }
        return 0;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // NPath(if) = NPath(cond: !($a && $b)) + NPath(then: 1) + NPath(skip: 1)
        // NPath(!expr) = NPath(expr) = NPath($a && $b) = 0+0+1 = 1
        // NPath(if) = 1 + 1 + 1 = 3, then * NPath(return 0) = 1 => total = 3
        self::assertSame(3, $metrics->get('complexity.npath:App\Foo::bar'));
    }

    /**
     * Try-catch-finally: NPath should multiply try-catch by finally.
     */
    #[Test]
    public function itMultipliesTryCatchByFinallyForNpathCalculation(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Foo
{
    public function bar(bool $a, bool $b): void
    {
        try {
            if ($a) { $this->f(); }
        } catch (\Exception $e) {
            $this->g();
        } finally {
            if ($b) { $this->h(); }
        }
    }

    private function f(): void {}
    private function g(): void {}
    private function h(): void {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        // NP(try body) = cond(0) + then(1) + skip(1) = 2
        // NP(catch body) = 1
        // NP(try-catch) = NP(try) + NP(catch) + 1 = 2 + 1 + 1 = 4
        // NP(finally body) = cond(0) + then(1) + skip(1) = 2
        // Total = NP(try-catch) * NP(finally) = 4 * 2 = 8
        self::assertSame(8, $metrics->get('complexity.npath:App\Foo::bar'));
    }

    /**
     * Collect metrics for a standalone function (no class wrapper).
     */
    private function collectFunctionMetrics(string $code): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $parser->parse($code);

        $collector = new NpathComplexityCollector();
        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $indexAwareVisitor = $collector->getVisitor();
        self::assertInstanceOf(DeclarationIndexAwareInterface::class, $indexAwareVisitor);
        $indexAwareVisitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($collector->getVisitor());
        $traverser->traverse($ast ?? []);

        $file = new SplFileInfo(__FILE__);

        return $collector->collect($file, $ast ?? []);
    }

    #[Test]
    public function itTracksFactorsForMultiplicativeStatements(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function complex($a, $b): int
    {
        if ($a > 0) {       // NPath: 3 (if with else)
            return 1;
        } else {
            $x = 2;
        }

        switch ($b) {       // NPath: 3 (3 cases)
            case 1: return 10;
            case 2: return 20;
            default: return 30;
        }
    }
}
PHP;

        $visitor = new NpathComplexityVisitor();
        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $parser->parse($code) ?? [];

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $factors = $visitor->getFactors();
        $fqn = 'App\Test::complex';

        self::assertArrayHasKey($fqn, $factors);
        self::assertCount(2, $factors[$fqn]);

        // First factor: if/else
        self::assertSame('if/else', $factors[$fqn][0]['type']);
        self::assertGreaterThan(1, $factors[$fqn][0]['factor']);

        // Second factor: switch
        self::assertSame('switch', $factors[$fqn][1]['type']);
        self::assertGreaterThan(1, $factors[$fqn][1]['factor']);

        // All factors have line numbers
        foreach ($factors[$fqn] as $factor) {
            self::assertArrayHasKey('line', $factor);
            self::assertGreaterThan(0, $factor['line']);
        }
    }

    #[Test]
    public function itPassesFactorsViaMethodsWithMetrics(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function simple($a): int
    {
        if ($a) {           // NPath: 2 (if without else)
            return 1;
        }
        return 0;
    }
}
PHP;

        $visitor = new NpathComplexityVisitor();
        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $parser->parse($code) ?? [];

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $methods = $visitor->getCallablesWithMetrics(RelativePath::fromString('src/Test.php'));
        self::assertCount(1, $methods);

        $entries = $methods[0]->metrics->entries('npath-complexity.factors');
        self::assertCount(1, $entries);
        self::assertSame('if', $entries[0]['type']);
        self::assertSame(2, $entries[0]['factor']);
    }

    #[Test]
    public function itStopsRecordingFactorsAfterTheFirstStatementSaturates(): void
    {
        $branches = str_repeat('if ($b) {}', 31);
        $ast = (new ParserFactory())->createForHostVersion()->parse(
            '<?php function run($a, $b) { if ($a) {' . $branches . '} if ($b) {} }',
        );
        $visitor = new NpathComplexityVisitor();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $visitor->useDeclarationIndex($registrar->index());
        (new NodeTraverser($registrar, $visitor))->traverse($ast ?? []);
        [$method] = $visitor->getCallablesWithMetrics(RelativePath::fromString('src/Test.php'));
        self::assertSame(1_000_000_000, $method->metrics->get('complexity.npath'));
        self::assertSame([['value' => 1_000_000_000]], $method->metrics->entries('npath-complexity.cap'));
        self::assertCount(1, $method->metrics->entries('npath-complexity.factors'));
    }

    private function collectMetrics(string $code): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $parser->parse($code);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $indexAwareVisitor2 = $this->collector->getVisitor();
        self::assertInstanceOf(DeclarationIndexAwareInterface::class, $indexAwareVisitor2);
        $indexAwareVisitor2->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($this->collector->getVisitor());
        $traverser->traverse($ast ?? []);

        $file = new SplFileInfo(__FILE__);

        return $this->collector->collect($file, $ast ?? []);
    }
}
