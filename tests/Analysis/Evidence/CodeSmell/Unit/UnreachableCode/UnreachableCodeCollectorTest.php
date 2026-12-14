<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Unit\UnreachableCode;

use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnreachableCode\UnreachableCodeCollector;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnreachableCode\UnreachableCodeVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Core\Ast\CaptureMarking;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Symbol\SymbolLevel;
use SplFileInfo;

#[CoversClass(UnreachableCodeCollector::class)]
#[CoversClass(UnreachableCodeVisitor::class)]
final class UnreachableCodeCollectorTest extends TestCase
{
    private UnreachableCodeCollector $collector;

    protected function setUp(): void
    {
        $this->collector = new UnreachableCodeCollector();
    }

    #[Test]
    public function itReturnsCollectorName(): void
    {
        self::assertSame('unreachable-code', $this->collector->getName());
    }

    #[Test]
    public function itProvidesExpectedMetricKeys(): void
    {
        self::assertSame(['code-smell.unreachable-code', 'code-smell.unreachable-code.first-line'], $this->collector->provides());
    }

    #[Test]
    public function itProducesZeroForMethodWithNoUnreachableCode(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Service;

class Calculator
{
    public function add(int $a, int $b): int
    {
        $result = $a + $b;
        return $result;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Service\Calculator::add'));
        self::assertNull($metrics->get('code-smell.unreachable-code.first-line:App\Service\Calculator::add'));
    }

    #[Test]
    public function itDetectsCodeAfterReturn(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Service;

class Calculator
{
    public function add(int $a, int $b): int
    {
        return $a + $b;
        $unused = 42;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Service\Calculator::add'));
        self::assertSame(10, $metrics->get('code-smell.unreachable-code.first-line:App\Service\Calculator::add'));
    }

    #[Test]
    public function itDetectsCodeAfterThrow(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Service;

class Validator
{
    public function validate(mixed $value): void
    {
        throw new \RuntimeException('Invalid');
        $this->log('unreachable');
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Service\Validator::validate'));
    }

    #[Test]
    public function itDetectsCodeAfterExit(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Runner
{
    public function run(): void
    {
        exit;
        echo 'unreachable';
    }

    public function runDie(): void
    {
        die();
        echo 'also unreachable';
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Runner::run'));
        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Runner::runDie'));
    }

    #[Test]
    public function itCountsCodeAfterContinueInsideIfBlock(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Processor
{
    public function process(array $items): void
    {
        foreach ($items as $item) {
            if ($item === null) {
                continue;
                $this->log('skipped');
            }
        }
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Processor::process'));
        self::assertSame(12, $metrics->get('code-smell.unreachable-code.first-line:App\Processor::process'));
    }

    #[Test]
    public function itCountsCodeAfterBreakInsideIfBlock(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Finder
{
    public function find(array $items): mixed
    {
        foreach ($items as $item) {
            if ($item === 'target') {
                break;
                $this->log('found');
            }
        }
        return null;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Finder::find'));
    }

    #[Test]
    public function itCountsMultipleUnreachableStatements(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Service
{
    public function execute(): void
    {
        return;
        $a = 1;
        $b = 2;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(2, $metrics->get('code-smell.unreachable-code:App\Service::execute'));
        self::assertSame(10, $metrics->get('code-smell.unreachable-code.first-line:App\Service::execute'));
    }

    #[Test]
    public function itDoesNotMarkCodeAfterIfUnreachableWhenReturnIsInsideIf(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Guard
{
    public function check(bool $condition): int
    {
        if ($condition) {
            return 1;
        }
        return 0;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Guard::check'));
    }

    #[Test]
    public function itProducesZeroWhenOnlyReturnWithNoCodeAfter(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Simple
{
    public function getValue(): int
    {
        return 42;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Simple::getValue'));
    }

    #[Test]
    public function itClearsStateOnReset(): void
    {
        $code1 = <<<'PHP'
<?php

namespace App;

class First
{
    public function method(): void
    {
        return;
        $x = 1;
    }
}
PHP;

        $code2 = <<<'PHP'
<?php

namespace App;

class Second
{
    public function otherMethod(): void
    {
        $y = 2;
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
        self::assertNull($metrics->get('code-smell.unreachable-code:App\First::method'));
        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Second::otherMethod'));
    }

    #[Test]
    public function itReturnsCorrectMetricDefinitions(): void
    {
        $definitions = $this->collector->getMetricDefinitions();

        self::assertCount(2, $definitions);

        // First definition: unreachableCode count
        $definition = $definitions[0];
        self::assertSame('code-smell.unreachable-code', $definition->name);
        self::assertSame(SymbolLevel::Callable, $definition->collectedAt);

        // Check Class_ level aggregations
        $classStrategies = $definition->getStrategiesForLevel(SymbolLevel::Class_);
        self::assertCount(1, $classStrategies);
        self::assertContains(AggregationStrategy::Sum, $classStrategies);

        // Check Namespace_ level aggregations
        $namespaceStrategies = $definition->getStrategiesForLevel(SymbolLevel::Namespace_);
        self::assertCount(1, $namespaceStrategies);
        self::assertContains(AggregationStrategy::Sum, $namespaceStrategies);

        // Check Project level aggregations
        $projectStrategies = $definition->getStrategiesForLevel(SymbolLevel::Project);
        self::assertCount(1, $projectStrategies);
        self::assertContains(AggregationStrategy::Sum, $projectStrategies);

        // Second definition: unreachableCode.firstLine (no aggregations)
        $firstLineDefinition = $definitions[1];
        self::assertSame('code-smell.unreachable-code.first-line', $firstLineDefinition->name);
        self::assertSame(SymbolLevel::Callable, $firstLineDefinition->collectedAt);
        self::assertEmpty($firstLineDefinition->getStrategiesForLevel(SymbolLevel::Class_));
        self::assertEmpty($firstLineDefinition->getStrategiesForLevel(SymbolLevel::Namespace_));
        self::assertEmpty($firstLineDefinition->getStrategiesForLevel(SymbolLevel::Project));
    }

    #[Test]
    public function itDetectsUnreachableCodeInGlobalFunction(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Utils;

function helper(): int
{
    return 1;
    $unused = 2;
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Utils\helper'));
        self::assertSame(8, $metrics->get('code-smell.unreachable-code.first-line:App\Utils\helper'));
    }

    #[Test]
    public function itDetectsCodeAfterGoto(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Navigator
{
    public function navigate(): void
    {
        goto end;
        $x = 1;
        end:
        return;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // goto IS terminal — code after goto is unreachable in sequential flow.
        // The label resets reachability (it's a valid jump target), so only $x = 1 is unreachable.
        // After the label, return is reachable via the goto jump.
        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Navigator::navigate'));
    }

    #[Test]
    public function itTreatsGotoAsTerminalAndDetectsUnreachableStatement(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class GotoTest
{
    public function test(): void
    {
        goto skip;
        $unreachable = 1;
        skip:
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // goto is terminal: $unreachable = 1 is after it, but skip: label resets reachability
        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\GotoTest::test'));
        self::assertSame(10, $metrics->get('code-smell.unreachable-code.first-line:App\GotoTest::test'));
    }

    #[Test]
    public function itSkipsAnonymousClassMethodsInsideNamedClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Outer
{
    public function before(): void
    {
        return;
        $dead = 1;
    }

    public function factory(): object
    {
        return new class {
            public function inner(): void {}
        };
    }

    public function after(): void
    {
        return;
        $dead = 2;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Methods of Outer should have correct FQN with class context preserved
        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Outer::before'));
        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Outer::factory'));
        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Outer::after'));

        // Anonymous class methods should NOT appear in metrics
        self::assertNull($metrics->get('code-smell.unreachable-code:App\Outer::inner'));
    }

    /**
     * Comments after return should not be counted as unreachable code.
     * PHP parser represents standalone comments as Stmt\Nop nodes.
     */
    #[Test]
    public function itDoesNotCountCommentAfterReturnAsUnreachable(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Service
{
    public function execute(): int
    {
        return 42;
        // This is just a comment
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Service::execute'));
    }

    /**
     * A goto label resets reachability — code after the label is reachable via the goto jump.
     */
    #[Test]
    public function itResetsReachabilityAtGotoLabel(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class GotoLabel
{
    public function test(): void
    {
        goto done;
        $unreachable1 = 1;
        $unreachable2 = 2;
        done:
        $reachable = 3;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Only $unreachable1 and $unreachable2 are unreachable.
        // The label resets reachability, so $reachable = 3 is reachable.
        self::assertSame(2, $metrics->get('code-smell.unreachable-code:App\GotoLabel::test'));
        self::assertSame(10, $metrics->get('code-smell.unreachable-code.first-line:App\GotoLabel::test'));
    }

    /**
     * Multiple goto labels: each label resets reachability independently.
     */
    #[Test]
    public function itResetsReachabilityAtEachGotoLabel(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class MultiLabel
{
    public function test(): void
    {
        goto first;
        $dead1 = 1;
        first:
        $alive1 = 2;
        goto second;
        $dead2 = 3;
        second:
        $alive2 = 4;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // $dead1 and $dead2 are unreachable, labels reset reachability
        self::assertSame(2, $metrics->get('code-smell.unreachable-code:App\MultiLabel::test'));
    }

    /**
     * Code after goto with no subsequent label remains unreachable.
     */
    #[Test]
    public function itKeepsCodeUnreachableWhenGotoHasNoSubsequentLabel(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class GotoNoLabel
{
    public function test(): void
    {
        label:
        $x = 1;
        goto label;
        $dead = 2;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // $dead = 2 is unreachable (no label after it to reset)
        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\GotoNoLabel::test'));
    }

    #[Test]
    public function itChecksEveryNestedStatementListOfTheCallable(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Nested
{
    public function run(array $items, int $n): int
    {
        if ($n > 0) {
            return 1;
            $dead = 'if';
        } elseif ($n < 0) {
            throw new \RuntimeException();
            $dead = 'elseif';
        } else {
            $alive = true;
        }
        while ($n-- > 0) {
            break;
            $dead = 'while';
        }
        try {
            return 2;
            $dead = 'try';
        } catch (\Exception $e) {
            throw $e;
            $dead = 'catch';
        } finally {
            $alive = true;
        }
    }
}
PHP);

        self::assertSame(5, $metrics->get('code-smell.unreachable-code:App\Nested::run'));
        self::assertSame(11, $metrics->get('code-smell.unreachable-code.first-line:App\Nested::run'));
    }

    #[Test]
    public function itReportsTheEarliestUnreachableLineAcrossLists(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Order
{
    public function run(bool $flag): int
    {
        foreach ([1] as $x) {
            continue;
            $dead = 1;
        }
        return 1;
        $dead = 2;
    }
}
PHP);

        self::assertSame(2, $metrics->get('code-smell.unreachable-code:App\Order::run'));
        self::assertSame(11, $metrics->get('code-smell.unreachable-code.first-line:App\Order::run'));
    }

    #[Test]
    public function itCountsAWholeDeadCompoundStatementOnceWithoutDescendingIntoIt(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Whole
{
    public function run(): int
    {
        return 1;
        if (true) {
            return 2;
            $inner = 3;
        }
    }
}
PHP);

        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Whole::run'));
    }

    #[Test]
    public function itChecksSwitchCaseBodiesAndCountsABreakAfterReturn(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Switcher
{
    public function run(int $n): int
    {
        switch ($n) {
            case 1:
                return 1;
                break;
            case 2:
                return 2;
                $dead = 2;
                break;
            default:
                return 0;
        }
    }
}
PHP);

        self::assertSame(3, $metrics->get('code-smell.unreachable-code:App\Switcher::run'));
    }

    #[Test]
    public function itDoesNotDescendIntoClosuresOrDeclarationsNestedInTheBody(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Outer
{
    public function run(): \Closure
    {
        if (true) {
            $f = function (): int {
                return 1;
                $deadInClosure = 1;
            };
        }
        return $f;
    }
}
PHP);

        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Outer::run'));
    }

    #[Test]
    public function itTreatsAFullyQualifiedExitCallAsTerminal(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Runner
{
    public function run(): void
    {
        \exit(1);
        $dead = 1;
    }

    public function stopLater(): \Closure
    {
        $stop = \exit(...);
        return $stop;
    }
}
PHP);

        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Runner::run'));
        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Runner::stopLater'));
    }

    #[Test]
    public function itTreatsAFullyQualifiedDieCallInAnyLetterCaseAsTerminal(): void
    {
        // Unqualified `die()` parses as an exit expression; only the qualified spelling is a function call.
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Runner
{
    public function run(): void
    {
        \die('stop');
        $dead = 1;
    }

    public function shout(): void
    {
        \EXIT(1);
        $dead = 1;
    }
}
PHP);

        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Runner::run'));
        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Runner::shout'));
    }

    #[Test]
    public function itDoesNotTreatAFirstClassExitCallableStatementAsTerminal(): void
    {
        // A bare statement, so the call node itself reaches the terminality check.
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Runner
{
    public function run(): void
    {
        \exit(...);
        \die(...);
        $alive = 1;
    }
}
PHP);

        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Runner::run'));
    }

    #[Test]
    public function itDoesNotTreatAPartialExitApplicationStatementAsTerminal(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Runner
{
    public function run(): void
    {
        \exit(?);
        \die(?);
        $alive = 1;
    }
}
PHP);

        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Runner::run'));
    }

    #[Test]
    public function itTreatsAnExitCaptureCalledAtOnceAsTerminal(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Runner
{
    public function piped(int $code): void
    {
        $code |> \exit(...);
        $dead = 1;
    }

    public function pipedPartial(int $code): void
    {
        $code |> \die(?);
        $dead = 1;
    }

    public function calledAtOnce(int $code): void
    {
        (\exit(?))($code);
        $dead = 1;
    }

    public function keptCapture(): \Closure
    {
        $stop = \exit(?)(?);
        return $stop;
    }

    public function assignedFromAPipe(int $code): mixed
    {
        $stop = $code |> \exit(?)(?);
        return $stop;
    }
}
PHP);

        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Runner::piped'));
        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Runner::pipedPartial'));
        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Runner::calledAtOnce'));
        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Runner::keptCapture'));
        // The pipe calls the outer capture, which calls exit($code): the assignment never completes.
        self::assertSame(1, $metrics->get('code-smell.unreachable-code:App\Runner::assignedFromAPipe'));
    }

    #[Test]
    public function itTreatsAConditionalAsTerminalOnlyWhenEveryBranchEnds(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Runner
{
    public function pipedBranches(int $code, bool $c): void
    {
        $code |> ($c ? \exit(...) : \die(?));
        $dead = 1;
    }

    public function pipedBranchToAValue(int $code, bool $c, \Closure $handler): void
    {
        $code |> ($c ? \exit(...) : $handler);
        $alive = 1;
    }

    public function pipedBranchToAnotherCapture(int $code, bool $c): void
    {
        $code |> ($c ? \exit(...) : log(...));
        $alive = 1;
    }

    public function directBranches(bool $c): void
    {
        $c ? exit(1) : throw new \RuntimeException();
        $dead = 1;
    }

    public function directBranchToACall(bool $c): void
    {
        $c ? exit(1) : foo();
        $alive = 1;
    }

    public function matchWithoutDefault(int $m): void
    {
        match ($m) { 1 => exit(1), 2 => throw new \RuntimeException() };
        $dead = 1;
    }

    public function matchWithDefault(int $m): void
    {
        match ($m) { 1 => exit(1), default => \die() };
        $dead = 1;
    }

    public function matchWithAValueArm(int $m): void
    {
        match ($m) { 1 => exit(1), default => null };
        $alive = 1;
    }

    public function coalesceOnAValue(?int $code): void
    {
        $code ?? exit(1);
        $alive = 1;
    }

    public function assignedExit(): void
    {
        $status = exit(1);
        $dead = 1;
    }
}
PHP);

        foreach (['pipedBranches' => 1, 'pipedBranchToAValue' => 0, 'pipedBranchToAnotherCapture' => 0, 'directBranches' => 1, 'directBranchToACall' => 0, 'matchWithoutDefault' => 1, 'matchWithDefault' => 1, 'matchWithAValueArm' => 0, 'coalesceOnAValue' => 0, 'assignedExit' => 1] as $method => $expected) {
            self::assertSame($expected, $metrics->get('code-smell.unreachable-code:App\\Runner::' . $method), $method);
        }
    }

    #[Test]
    public function itTreatsAConditionalWithATerminalOperandItAlwaysEvaluatesAsTerminal(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Runner
{
    public function shortTernaryCondition(): void
    {
        exit(1) ?: 2;
        $dead = 1;
    }

    public function ternaryCondition(): void
    {
        exit(1) ? 1 : 2;
        $dead = 1;
    }

    public function coalesceLeft(): void
    {
        (throw new \RuntimeException()) ?? 2;
        $dead = 1;
    }

    public function matchSubject(): void
    {
        match (exit(1)) { default => 1 };
        $dead = 1;
    }

    public function terminalBranchOnly(bool $c): void
    {
        $c ?: exit(1);
        $alive = 1;
    }

    public function terminalArmOnly(int $m): void
    {
        match ($m) { 1 => exit(1), default => 2 };
        $alive = 1;
    }
}
PHP);

        foreach (['shortTernaryCondition' => 1, 'ternaryCondition' => 1, 'coalesceLeft' => 1, 'matchSubject' => 1, 'terminalBranchOnly' => 0, 'terminalArmOnly' => 0] as $method => $expected) {
            self::assertSame($expected, $metrics->get('code-smell.unreachable-code:App\\Runner::' . $method), $method);
        }
    }

    #[Test]
    public function itTreatsAnExpressionAsTerminalWhenAnOperandItAlwaysEvaluatesEndsTheRun(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Runner
{
    public function assignedTernaryOnExit(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = exit(1) ? 1 : 2;
        $after = 1;
    }

    public function callArgument(bool $c, ?object $o, ?int $x, array $a): void
    {
        f(exit());
        $after = 1;
    }

    public function methodArgument(bool $c, ?object $o, ?int $x, array $a): void
    {
        $this->run(exit(1));
        $after = 1;
    }

    public function newArgument(bool $c, ?object $o, ?int $x, array $a): void
    {
        new \ArrayObject(throw new \RuntimeException());
        $after = 1;
    }

    public function arrayItem(bool $c, ?object $o, ?int $x, array $a): void
    {
        $a = [1, throw new \RuntimeException()];
        $after = 1;
    }

    public function arrayKey(bool $c, ?object $o, ?int $x, array $a): void
    {
        $a = [exit(1) => 1];
        $after = 1;
    }

    public function nestedCallArgument(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = f(g(1, exit(2)));
        $after = 1;
    }

    public function bothOperandsLeft(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = exit(1) + 1;
        $after = 1;
    }

    public function bothOperandsRight(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = 1 . exit(1);
        $after = 1;
    }

    public function pipeLeft(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = exit(1) |> strlen(...);
        $after = 1;
    }

    public function andLeft(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = exit(1) && $c;
        $after = 1;
    }

    public function orLeft(bool $c, ?object $o, ?int $x, array $a): void
    {
        exit(1) || $c;
        $after = 1;
    }

    public function coalesceLeftInAssignment(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = exit(1) ?? 2;
        $after = 1;
    }

    public function matchSubjectInAssignment(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = match (exit(1)) { default => 1 };
        $after = 1;
    }

    public function unaryOperand(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = !exit(1);
        $after = 1;
    }

    public function castOperand(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = (string) exit(1);
        $after = 1;
    }

    public function assignmentTargetDimension(bool $c, ?object $o, ?int $x, array $a): void
    {
        $a[exit(1)] = 1;
        $after = 1;
    }

    public function echoArgument(bool $c, ?object $o, ?int $x, array $a): void
    {
        echo f(exit(1));
        $after = 1;
    }

    public function andRight(bool $c, ?object $o, ?int $x, array $a): void
    {
        $c && exit(1);
        $after = 1;
    }

    public function orRight(bool $c, ?object $o, ?int $x, array $a): void
    {
        $c || exit(1);
        $after = 1;
    }

    public function logicalAndRight(bool $c, ?object $o, ?int $x, array $a): void
    {
        $c and exit(1);
        $after = 1;
    }

    public function logicalOrRight(bool $c, ?object $o, ?int $x, array $a): void
    {
        $c or exit(1);
        $after = 1;
    }

    public function coalesceRight(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = $c ?? exit(1);
        $after = 1;
    }

    public function coalesceAssignRight(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x ??= exit(1);
        $after = 1;
    }

    public function shortTernaryRight(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = $c ?: exit(1);
        $after = 1;
    }

    public function ternaryBranch(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = $c ? exit(1) : 2;
        $after = 1;
    }

    public function nullsafeArgument(bool $c, ?object $o, ?int $x, array $a): void
    {
        $o?->run(exit(1));
        $after = 1;
    }

    public function arrowFunctionBody(bool $c, ?object $o, ?int $x, array $a): void
    {
        $f = fn() => exit(1);
        $after = 1;
    }

    public function closureBody(bool $c, ?object $o, ?int $x, array $a): void
    {
        $f = function () { exit(1); };
        $after = 1;
    }

    public function anonymousClassBody(bool $c, ?object $o, ?int $x, array $a): void
    {
        $o = new class { public function m(): void { exit(1); } };
        $after = 1;
    }

    public function partialApplicationBoundArgument(bool $c, ?object $o, ?int $x, array $a): void
    {
        $f = f(exit(1), ?);
        $after = 1;
    }

    public function nullsafeChainLaterArgument(bool $c, ?object $o, ?int $x, array $a): void
    {
        $o?->first()->second(exit(1));
        $after = 1;
    }

    public function nullsafeChainLaterDimension(bool $c, ?object $o, ?int $x, array $a): void
    {
        $x = $o?->p[exit(1)];
        $after = 1;
    }

    public function nullsafeChainLaterStaticCall(bool $c, ?object $o, ?int $x, array $a): void
    {
        $o?->p::m(exit(1));
        $after = 1;
    }

    public function nullsafeChainReceiver(bool $c, ?object $o, ?int $x, array $a): void
    {
        f(exit(1))?->first()->second();
        $after = 1;
    }

    public function issetLaterVariable(bool $c, ?object $o, ?int $x, array $a): void
    {
        $y = isset($x, $a[exit(1)]);
        $after = 1;
    }

    public function issetFirstVariable(bool $c, ?object $o, ?int $x, array $a): void
    {
        $y = isset($a[exit(1)], $x);
        $after = 1;
    }

    public function namespaceRelativeExitArgument(bool $c, ?object $o, ?int $x, array $a): void
    {
        f(namespace\exit(1));
        $after = 1;
    }
}
PHP);

        foreach (['assignedTernaryOnExit' => 1, 'callArgument' => 1, 'methodArgument' => 1, 'newArgument' => 1, 'arrayItem' => 1, 'arrayKey' => 1, 'nestedCallArgument' => 1, 'bothOperandsLeft' => 1, 'bothOperandsRight' => 1, 'pipeLeft' => 1, 'andLeft' => 1, 'orLeft' => 1, 'coalesceLeftInAssignment' => 1, 'matchSubjectInAssignment' => 1, 'unaryOperand' => 1, 'castOperand' => 1, 'assignmentTargetDimension' => 1, 'echoArgument' => 1, 'andRight' => 0, 'orRight' => 0, 'logicalAndRight' => 0, 'logicalOrRight' => 0, 'coalesceRight' => 0, 'coalesceAssignRight' => 0, 'shortTernaryRight' => 0, 'ternaryBranch' => 0, 'nullsafeArgument' => 0, 'arrowFunctionBody' => 0, 'closureBody' => 0, 'anonymousClassBody' => 0, 'partialApplicationBoundArgument' => 1, 'nullsafeChainLaterArgument' => 0, 'nullsafeChainLaterDimension' => 0, 'nullsafeChainLaterStaticCall' => 0, 'nullsafeChainReceiver' => 1, 'issetLaterVariable' => 0, 'issetFirstVariable' => 1, 'namespaceRelativeExitArgument' => 0] as $method => $expected) {
            self::assertSame($expected, $metrics->get('code-smell.unreachable-code:App\\Runner::' . $method), $method);
        }
    }

    #[Test]
    public function itResetsReachabilityAtAGotoLabelInsideANestedList(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Jumper
{
    public function run(bool $flag): void
    {
        if ($flag) {
            goto done;
            done:
            $alive = 1;
        }
    }
}
PHP);

        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Jumper::run'));
    }

    #[Test]
    public function itDoesNotTreatAnIfElseWhoseBranchesAllTerminateAsTerminal(): void
    {
        // Known limit: terminality is decided per statement list, without flow analysis across branches.
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Branches
{
    public function run(bool $flag): int
    {
        if ($flag) {
            return 1;
        } else {
            return 2;
        }
        $undetected = 3;
    }
}
PHP);

        self::assertSame(0, $metrics->get('code-smell.unreachable-code:App\Branches::run'));
    }

    /**
     * `namespace\\exit()` calls another function; a string callee, and an exit evaluated as an
     * operand of `echo` or `print`, end the run.
     */
    #[Test]
    public function itJudgesTheExitTheCallInvokes(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App;

class Exits
{
    public function relative(): void { namespace\exit(1); $reached = 1; }
    public function literal(): void { 'exit'(1); $dead = 1; }
    public function aliased(): void { 'die'(); $dead = 1; }
    public function echoed(): void { echo 'a', exit(1); $dead = 1; }
    public function printed(): void { print exit(1); $dead = 1; }
    public function echoedRelative(): void { echo namespace\exit(1); $reached = 1; }
}
PHP);

        foreach (['relative' => 0, 'literal' => 1, 'aliased' => 1, 'echoed' => 1, 'printed' => 1, 'echoedRelative' => 0] as $method => $count) {
            self::assertSame($count, $metrics->get('code-smell.unreachable-code:App\\Exits::' . $method), $method);
        }
    }

    private function collectMetrics(string $code): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag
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
}
