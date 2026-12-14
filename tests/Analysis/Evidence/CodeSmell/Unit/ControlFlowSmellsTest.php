<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Unit;

use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CodeSmell\ControlFlow\ChainOfAttempts;
use Qualimetrix\Analysis\Evidence\CodeSmell\ControlFlow\ControlFlowSmells;
use Qualimetrix\Core\Ast\CaptureMarking;
use Qualimetrix\Core\Ast\NameResolution;

#[CoversClass(ControlFlowSmells::class)]
final class ControlFlowSmellsTest extends TestCase
{
    #[Test]
    public function itRecognizesOnlyTheClosedControlFlowSet(): void
    {
        $nodes = $this->nodes(<<<'PHP'
<?php
foreach ($items as $item) { try { work(); } catch (Throwable) { continue; } }
try { work(); } catch (Throwable) {}
goto retry;
exit;
\exit(1);
\die(...);
for ($i = 0; count(values($i)); ++$i) {}
while (sizeof($items)) {}
do {} while (count($items));
PHP);
        $smells = new ControlFlowSmells();
        $locations = [];
        foreach ($nodes as $node) {
            array_push($locations, ...$smells->locations($node, 'file'));
        }

        self::assertSame(['empty_catch', 'goto', 'exit', 'exit', 'count_in_loop', 'count_in_loop', 'count_in_loop'], array_column($locations, 'type'));
    }

    #[Test]
    public function itSkipsCountCallsInsideClosuresAndArrows(): void
    {
        $nodes = $this->nodes('<?php while ((static fn() => count($items))()) {}');
        $while = (new NodeFinder())->findFirstInstanceOf($nodes, \PhpParser\Node\Stmt\While_::class);
        self::assertInstanceOf(\PhpParser\Node\Stmt\While_::class, $while);

        self::assertSame([], (new ControlFlowSmells())->locations($while, 'file'));
    }

    #[Test]
    public function itPrunesCountCallsInsideARealClosure(): void
    {
        $while = (new NodeFinder())->findFirstInstanceOf(
            $this->nodes('<?php while ((function () use ($items) { return count($items); })()) {}'),
            \PhpParser\Node\Stmt\While_::class,
        );
        self::assertInstanceOf(\PhpParser\Node\Stmt\While_::class, $while);

        self::assertSame([], (new ControlFlowSmells())->locations($while, 'file'));
    }

    #[Test]
    public function itDoesNotTreatFirstClassCountSyntaxAsALoopInvocation(): void
    {
        $while = (new NodeFinder())->findFirstInstanceOf(
            $this->nodes('<?php while (count(...)) {}'),
            \PhpParser\Node\Stmt\While_::class,
        );
        self::assertInstanceOf(\PhpParser\Node\Stmt\While_::class, $while);

        self::assertSame([], (new ControlFlowSmells())->locations($while, 'file'));
    }

    #[Test]
    public function itDoesNotTreatPartialApplicationOfCountOrExitAsALoopInvocationOrExit(): void
    {
        $smells = new ControlFlowSmells();
        $locations = [];
        foreach ($this->nodes('<?php while (count(?)) {} while (count(?, COUNT_RECURSIVE)) {} \\exit(?); \\die(?);') as $node) {
            array_push($locations, ...$smells->locations($node, 'file'));
        }

        self::assertSame([], $locations);
    }

    #[Test]
    public function itTreatsCountOrExitCapturesCalledAtOnceAsInvocations(): void
    {
        $smells = new ControlFlowSmells();
        $locations = [];
        foreach ($this->nodes('<?php while ($items |> count(...)) {} while ((count(?))($items)) {} $code |> \\exit(?); (\\die(...))(1);') as $node) {
            array_push($locations, ...$smells->locations($node, 'file'));
        }

        self::assertSame(['count_in_loop', 'count_in_loop', 'exit', 'exit'], array_column($locations, 'type'));
    }

    #[Test]
    public function itTreatsCountOrExitCapturesInABranchOfAConsumerAsInvocations(): void
    {
        $smells = new ControlFlowSmells();
        $locations = [];
        foreach ($this->nodes('<?php while ($items |> ($c ? count(...) : strlen(...))) {} $code |> match ($m) { 1 => \\exit(?), default => log(...) }; $f = $c ? \\die(...) : null;') as $node) {
            array_push($locations, ...$smells->locations($node, 'file'));
        }

        self::assertSame(['count_in_loop', 'exit'], array_column($locations, 'type'));
    }

    #[Test]
    public function itRecognizesAChainAttemptEndingInABranchThatEndsTheIteration(): void
    {
        $loop = $this->firstForeach(<<<'PHP'
<?php
foreach ($items as $item) {
    try { work(); if ($first) { work(); } elseif ($second) { if ($nested) { continue; } } else { return; } } catch (Throwable) {}
}
PHP);
        $attempts = (new ChainOfAttempts())->attempts($loop);

        self::assertCount(1, $attempts);
        self::assertSame([], (new ControlFlowSmells())->locations($attempts[0], 'file', true));
    }

    #[Test]
    public function itReportsAnEmptyCatchOfATryThatIsNotAChainAttempt(): void
    {
        $tryCatch = (new NodeFinder())->findFirstInstanceOf($this->nodes('<?php try { return work(); } catch (Throwable) {}'), \PhpParser\Node\Stmt\TryCatch::class);
        self::assertInstanceOf(\PhpParser\Node\Stmt\TryCatch::class, $tryCatch);

        self::assertSame(['empty_catch'], array_column((new ControlFlowSmells())->locations($tryCatch, 'file'), 'type'));
    }

    #[Test]
    public function itLeavesResidualAndOtherCategoryNodesToTheirOwners(): void
    {
        $nodes = $this->nodes('<?php eval($code); @work(); $GLOBALS["key"]; var_dump($value); function f(bool $enabled) {}');
        $finder = new NodeFinder();
        $negativeNodes = [
            $finder->findFirstInstanceOf($nodes, \PhpParser\Node\Expr\Eval_::class),
            $finder->findFirstInstanceOf($nodes, \PhpParser\Node\Expr\ErrorSuppress::class),
            $finder->findFirst($nodes, static fn(\PhpParser\Node $node): bool => $node instanceof \PhpParser\Node\Expr\Variable && $node->name === 'GLOBALS'),
            $finder->findFirst($nodes, static fn(\PhpParser\Node $node): bool => $node instanceof \PhpParser\Node\Expr\FuncCall && $node->name instanceof \PhpParser\Node\Name && $node->name->toString() === 'var_dump'),
            $finder->findFirstInstanceOf($nodes, \PhpParser\Node\Param::class),
        ];

        foreach ($negativeNodes as $node) {
            self::assertInstanceOf(\PhpParser\Node::class, $node);
            self::assertSame([], (new ControlFlowSmells())->locations($node, 'file'));
        }
    }

    private function firstForeach(string $code): \PhpParser\Node\Stmt\Foreach_
    {
        $loop = (new NodeFinder())->findFirstInstanceOf($this->nodes($code), \PhpParser\Node\Stmt\Foreach_::class);
        self::assertInstanceOf(\PhpParser\Node\Stmt\Foreach_::class, $loop);

        return $loop;
    }

    /** @return list<\PhpParser\Node> */
    private function nodes(string $code): array
    {
        return array_values((new NodeFinder())->findInstanceOf(self::marked((new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? []), \PhpParser\Node::class));
    }

    /**
     * @param array<\PhpParser\Node> $ast
     *
     * @return array<\PhpParser\Node>
     */
    private static function marked(array $ast): array
    {
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);

        return $ast;
    }
}
