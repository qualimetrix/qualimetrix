<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Complexity\Unit\Cognitive;

use LogicException;
use PhpParser\Node\Stmt\If_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Complexity\Cognitive\CognitiveComplexityVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Core\Ast\CaptureMarking;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Path\RelativePath;

#[CoversClass(CognitiveComplexityVisitor::class)]
final class CognitiveComplexityVisitorTest extends TestCase
{
    /**
     * @param array<string, int> $expected Map of FQN => expected complexity
     */
    #[Test]
    #[DataProvider('provideComplexityCases')]
    public function itComputesComplexity(string $code, array $expected): void
    {
        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        foreach ($expected as $fqn => $expectedComplexity) {
            self::assertArrayHasKey($fqn, $complexities, "Missing complexity for $fqn");
            self::assertSame(
                $expectedComplexity,
                $complexities[$fqn],
                "Cognitive complexity mismatch for $fqn",
            );
        }
    }

    /**
     * @return iterable<string, array{code: string, expected: array<string, int>}>
     */
    public static function provideComplexityCases(): iterable
    {
        // Base case: empty function = 0
        yield 'empty function' => [
            'code' => <<<'PHP'
<?php
function emptyFunc(): void {}
PHP,
            'expected' => ['emptyFunc' => 0],
        ];

        // Simple if = +1 (base = 0, no nesting yet)
        yield 'single if' => [
            'code' => <<<'PHP'
<?php
function simpleIf($a) {
    if ($a) {
        return true;
    }
    return false;
}
PHP,
            'expected' => ['simpleIf' => 1],
        ];

        // if-else = +1 (if) + +1 (else) = 2
        yield 'if-else' => [
            'code' => <<<'PHP'
<?php
function ifElse($a) {
    if ($a) {
        return 'yes';
    } else {
        return 'no';
    }
}
PHP,
            'expected' => ['ifElse' => 2],
        ];

        // Nesting: if inside if
        // Outer if: +1 (nesting=0), Inner if: +1 (base) + 1 (nesting=1) = 2
        // Total: 3
        yield 'nested if' => [
            'code' => <<<'PHP'
<?php
function nestedIf($a, $b) {
    if ($a) {
        if ($b) {
            return true;
        }
    }
    return false;
}
PHP,
            'expected' => ['nestedIf' => 3],
        ];

        // Triple nesting
        // Level 0 if: +1, Level 1 if: +2, Level 2 if: +3 = 6
        yield 'triple nested' => [
            'code' => <<<'PHP'
<?php
function tripleNested($a, $b, $c) {
    if ($a) {
        if ($b) {
            if ($c) {
                return true;
            }
        }
    }
    return false;
}
PHP,
            'expected' => ['tripleNested' => 6],
        ];

        // Logical operators: single && chain = +1 for if, +1 for logical chain
        yield 'and chain' => [
            'code' => <<<'PHP'
<?php
function andChain($a, $b, $c) {
    if ($a && $b && $c) {
        return true;
    }
    return false;
}
PHP,
            'expected' => ['andChain' => 2], // +1 (if) + 1 (logical chain)
        ];

        // Mixed logical operators: $a && $b || $c && $d
        // In source order `&&`, `||`, `&&`: each differs from the one before it -> +3
        // Total: +1 (if) + 3 (logical) = 4
        yield 'mixed operators' => [
            'code' => <<<'PHP'
<?php
function mixedOps($a, $b, $c, $d) {
    if ($a && $b || $c && $d) {
        return true;
    }
    return false;
}
PHP,
            'expected' => ['mixedOps' => 4], // +1 (if) + 3 (logical sequences)
        ];

        // Switch: only +1, not for each case
        yield 'switch' => [
            'code' => <<<'PHP'
<?php
function switchCase($x) {
    switch ($x) {
        case 1:
            return 'one';
        case 2:
            return 'two';
        case 3:
            return 'three';
        default:
            return 'other';
    }
}
PHP,
            'expected' => ['switchCase' => 1],
        ];

        // Loops
        yield 'loops' => [
            'code' => <<<'PHP'
<?php
function loops($items) {
    for ($i = 0; $i < 10; $i++) {
        // for loop
    }

    foreach ($items as $item) {
        // foreach loop
    }

    while (true) {
        break;
    }

    do {
        break;
    } while (false);
}
PHP,
            'expected' => ['loops' => 4], // +1 each: for, foreach, while, do-while
        ];

        // Recursion
        yield 'recursion' => [
            'code' => <<<'PHP'
<?php
function factorial($n) {
    if ($n <= 1) {
        return 1;
    }
    return $n * factorial($n - 1);
}
PHP,
            'expected' => ['factorial' => 2], // +1 (if) + 1 (recursive call)
        ];

        // Ternary operator
        yield 'ternary' => [
            'code' => <<<'PHP'
<?php
function ternary($a, $b) {
    return $a > $b ? $a : $b;
}
PHP,
            'expected' => ['ternary' => 1], // +1 (ternary)
        ];

        // Null coalescing is shorthand the whitepaper ignores
        yield 'null coalescing' => [
            'code' => <<<'PHP'
<?php
function nullCoalesce($name) {
    return $name ?? 'Unknown';
}
PHP,
            'expected' => ['nullCoalesce' => 0],
        ];

        // Try-catch
        yield 'try-catch' => [
            'code' => <<<'PHP'
<?php
function tryCatch() {
    try {
        riskyOperation();
    } catch (\Exception $e) {
        handleError();
    } catch (\Error $e) {
        handleFatal();
    }
}
PHP,
            'expected' => ['tryCatch' => 2], // +1 (first catch) + 1 (second catch)
        ];

        // Real-world example from the plan
        yield 'real world processOrder' => [
            'code' => <<<'PHP'
<?php
namespace App;

class OrderProcessor
{
    public function processOrder($order) {
        if (!$order) {                           // +1
            return null;
        }

        if ($order->isPaid()) {                  // +1
            foreach ($order->items as $item) {   // +2 (1 + nesting=1)
                if ($item->inStock()) {          // +3 (1 + nesting=2)
                    $this->ship($item);
                } else {                         // +1 (else: no nesting bonus)
                    $this->backorder($item);
                }
            }
        } elseif ($order->isPending()) {         // +1
            $this->remind($order);
        }

        return $order;
    }
}
PHP,
            'expected' => ['App\OrderProcessor::processOrder' => 9],
            // +1 (if !order)
            // +1 (if isPaid)
            // +2 (foreach at nesting=1)
            // +3 (if inStock at nesting=2)
            // +1 (else: no nesting bonus per SonarSource spec)
            // +1 (elseif isPending)
            // Total: 9
        ];

        // Closure
        yield 'closure' => [
            'code' => <<<'PHP'
<?php
namespace App;

class ClosureTest
{
    public function withClosure() {
        return function ($x) {
            if ($x > 0) {
                return $x * 2;
            }
            return $x;
        };
    }
}
PHP,
            'expected' => [
                'App\ClosureTest::withClosure' => 0, // closure +0
                'App\ClosureTest::withClosure::{closure#1}' => 2, // if +2 (nesting=1)
            ],
        ];

        // Anonymous class - methods inside should be skipped
        yield 'anonymous class' => [
            'code' => <<<'PHP'
<?php
namespace App;

class OuterClass
{
    public function createAnonymous() {
        if (true) {                             // +1
            return new class {
                public function complexMethod($a, $b) {
                    // This should NOT be tracked
                    if ($a) {
                        foreach ($b as $item) {
                            if ($item > 0) {
                                echo $item;
                            }
                        }
                    }
                    return null;
                }
            };
        }
        return null;
    }

    public function anotherMethod($x) {
        if ($x > 0) {                           // +1
            return $x * 2;
        }
        return $x;
    }
}
PHP,
            'expected' => [
                'App\OuterClass::createAnonymous' => 1, // +1 (if), anonymous class methods ignored
                'App\OuterClass::anotherMethod' => 1,   // +1 (if)
            ],
        ];

        // Nested anonymous classes
        yield 'nested anonymous classes' => [
            'code' => <<<'PHP'
<?php
namespace App;

class Container
{
    public function build() {
        if (true) {                             // +1
            $obj1 = new class {
                public function create() {
                    // Should be skipped
                    if (true) {
                        return new class {
                            public function doSomething() {
                                // Should also be skipped
                                if (true) {
                                    return 42;
                                }
                            }
                        };
                    }
                }
            };
        }
        return null;
    }
}
PHP,
            'expected' => [
                'App\Container::build' => 1, // +1 (if), all anonymous class methods ignored
            ],
        ];

        // Nested loops
        yield 'nested loops' => [
            'code' => <<<'PHP'
<?php
function nestedLoops($matrix) {
    foreach ($matrix as $row) {         // +1
        foreach ($row as $cell) {       // +2 (1 + nesting=1)
            if ($cell > 0) {            // +3 (1 + nesting=2)
                echo $cell;
            }
        }
    }
}
PHP,
            'expected' => ['nestedLoops' => 6], // +1 + 2 + 3
        ];

        // Match expression (PHP 8+)
        yield 'match expression' => [
            'code' => <<<'PHP'
<?php
function matchExpr($status) {
    return match ($status) {
        'active' => 'Active',
        'inactive' => 'Inactive',
        default => 'Unknown',
    };
}
PHP,
            'expected' => ['matchExpr' => 1], // +1 (match)
        ];

        // Complex example with multiple structures
        yield 'complex method' => [
            'code' => <<<'PHP'
<?php
namespace App\Service;

class ComplexService
{
    public function process($items, $validate) {
        if (empty($items)) {                        // +1
            return [];
        }

        $result = [];
        foreach ($items as $item) {                 // +1
            if ($validate && !$item->isValid()) {   // +2 (if at nesting=1) + 1 (logical op) = 3
                continue;
            }

            try {
                if ($item->value > 100) {           // +2 (if at nesting=1)
                    throw new \Exception();
                }
                $result[] = $item;
            } catch (\Exception $e) {               // +1 (catch at nesting=1) = 2
                // handle
            }
        }

        return $result;
    }
}
PHP,
            'expected' => ['App\Service\ComplexService::process' => 9],
            // +1 (if empty)
            // +1 (foreach)
            // +2 (if validate at nesting=1)
            // +1 (logical &&)
            // +2 (if value at nesting=1)
            // +2 (catch at nesting=1)
            // Total: 9
            // Wait, let me recalculate:
            // if (empty($items)): +1 (nesting=0)
            // foreach: +1 (nesting=0) -> enters nesting=1
            // if ($validate && ...): +2 (1 + nesting=1)
            // &&: +1 (logical)
            // if ($item->value > 100): +2 (1 + nesting=1)
            // catch: +2 (1 + nesting=1)
            // Total: 1 + 1 + 2 + 1 + 2 + 2 = 9
        ];

        // Two consecutive if statements with same logical operator
        // Each statement should reset lastLogicalOp tracking
        // First if: +1 (if) + 1 (&&) = 2
        // Second if: +1 (if) + 1 (&&) = 2
        // Total: 4
        yield 'consecutive ifs with same logical operator' => [
            'code' => <<<'PHP'
<?php
function consecutiveIfs($a, $b, $c, $d) {
    if ($a && $b) {
        echo 'first';
    }
    if ($c && $d) {
        echo 'second';
    }
}
PHP,
            'expected' => ['consecutiveIfs' => 4],
        ];

        // Single if with mixed operators: && then ||
        // if: +1, &&: +1 (first logical), ||: +1 (operator change) = 3
        yield 'single if with operator change' => [
            'code' => <<<'PHP'
<?php
function operatorChange($a, $b, $c) {
    if ($a && $b || $c) {
        return true;
    }
    return false;
}
PHP,
            'expected' => ['operatorChange' => 3],
        ];

        // Consecutive different statement types with logical operators
        // Each statement gets fresh logical operator tracking
        // if ($a && $b): +1 (if) + 1 (&&) = 2
        // while ($c || $d): +1 (while) + 1 (||) = 2
        // Total: 4
        yield 'different statements with logical operators' => [
            'code' => <<<'PHP'
<?php
function differentStatements($a, $b, $c, $d) {
    if ($a && $b) {
        echo 'if';
    }
    while ($c || $d) {
        break;
    }
}
PHP,
            'expected' => ['differentStatements' => 4],
        ];

        // Three consecutive ifs with && to prove the reset works consistently
        // Each if: +1 (if) + 1 (&&) = 2, total: 6
        yield 'three consecutive ifs with logical operators' => [
            'code' => <<<'PHP'
<?php
function threeConsecutiveIfs($a, $b, $c, $d, $e, $f) {
    if ($a && $b) {
        echo 'first';
    }
    if ($c && $d) {
        echo 'second';
    }
    if ($e && $f) {
        echo 'third';
    }
}
PHP,
            'expected' => ['threeConsecutiveIfs' => 6],
        ];

        // elseif chain
        yield 'elseif chain' => [
            'code' => <<<'PHP'
<?php
function grade($score) {
    if ($score >= 90) {             // +1
        return 'A';
    } elseif ($score >= 80) {       // +1
        return 'B';
    } elseif ($score >= 70) {       // +1
        return 'C';
    } else {                        // +1
        return 'F';
    }
}
PHP,
            'expected' => ['grade' => 4], // +1 for each branch
        ];

        // Closure inside nested scope: nesting level must be restored after closure
        yield 'closure inside if restores nesting' => [
            'code' => <<<'PHP'
<?php
function foo($a, $b, $c) {
    if ($a) {                       // +1 (nesting=0)
        $fn = function() use ($b) { // closure +0, raises nesting to 2
            if ($b) {}              // +3 (1 + nesting=2)
        };                          // nesting restored to 1
        if ($c) {}                  // +2 (1 + nesting=1) — back in outer scope
    }
}
PHP,
            'expected' => [
                'foo' => 3,             // +1 (if $a) + 2 (if $c at nesting=1) = 3
                'foo::{closure#1}' => 3, // +3 (if $b at nesting=2)
            ],
        ];

        // Arrow function inside nested scope: same save/restore behavior
        yield 'arrow function inside if restores nesting' => [
            'code' => <<<'PHP'
<?php
function bar($a, $c) {
    if ($a) {                           // +1 (nesting=0)
        $fn = fn($x) => $x > 0;        // arrow function +0
        if ($c) {}                      // +2 (1 + nesting=1)
    }
}
PHP,
            'expected' => [
                'bar' => 3,             // +1 (if $a) + 2 (if $c at nesting=1) = 3
            ],
        ];

        // $a || $b || $c && $d: in source order `||`, `||`, `&&` -> +1, +0, +1
        // Total: +1 (if) + 2 (logical) = 3
        yield 'or chain then and' => [
            'code' => <<<'PHP'
<?php
function orThenAnd($a, $b, $c, $d) {
    if ($a || $b || $c && $d) {
        return true;
    }
    return false;
}
PHP,
            'expected' => ['orThenAnd' => 3],
        ];

        // Nested parenthesized boolean expressions: ($a && $b) || ($c && ($d || $e))
        // In source order `&&`, `||`, `&&`, `||`: each differs from the one before it -> +4
        // Total: +1 (if) + 4 (logical) = 5
        yield 'nested parenthesized boolean' => [
            'code' => <<<'PHP'
<?php
function nestedBool($a, $b, $c, $d, $e) {
    if (($a && $b) || ($c && ($d || $e))) {
        return true;
    }
    return false;
}
PHP,
            'expected' => ['nestedBool' => 5],
        ];

        // Deep same-type chain: $a && $b && $c && $d && $e is one sequence
        // Total: +1 (if) + 1 (logical) = 2
        yield 'long same-type chain' => [
            'code' => <<<'PHP'
<?php
function longChain($a, $b, $c, $d, $e) {
    if ($a && $b && $c && $d && $e) {
        return true;
    }
    return false;
}
PHP,
            'expected' => ['longChain' => 2],
        ];
    }

    /**
     * Fix 1: $other->process() inside process() should NOT be recursion.
     */
    #[Test]
    public function itDoesNotTreatOtherObjectMethodCallAsRecursion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class Service
{
    public function process($other) {
        if ($other) {              // +1
            $other->process();     // NOT recursion (different receiver)
        }
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // Only +1 for the if, no recursion bonus
        self::assertSame(1, $complexities['App\Service::process']);
    }

    /**
     * Fix 1: $this->process() inside process() should BE recursion.
     */
    #[Test]
    public function itDetectsThisMethodCallAsRecursion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class Service
{
    public function process() {
        if (true) {                // +1
            $this->process();      // +1 recursion
        }
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // +1 (if) + 1 (recursion) = 2
        self::assertSame(2, $complexities['App\Service::process']);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideSelfCaptures(): iterable
    {
        yield 'own first-class callable kept for later' => ['$later = $this->process(...);', 0];
        yield 'own partial application kept for later' => ['$later = self::process(?);', 0];
        yield 'own capture piped into' => ['$value |> $this->process(...);', 1];
        yield 'own partial application piped into' => ['$value |> static::process(?);', 1];
        yield 'own capture called at once' => ['$this->process(...)($value);', 1];
        yield 'own capture in a piped branch' => ['$value |> ($value ? $this->process(...) : strlen(...));', 2];
        yield 'own call in a direct branch' => ['$value ? $this->process($value) : strlen($value);', 2];
        yield 'own capture in a ternary kept for later' => ['$later = $value ? $this->process(...) : null;', 1];
    }

    #[Test]
    #[DataProvider('provideSelfCaptures')]
    public function itCountsAnOwnCaptureAsRecursionOnlyWhenCalledAtOnce(string $statement, int $expected): void
    {
        $code = "<?php\nnamespace App;\nclass Service\n{\n    public function process(\$value = null) {\n        {$statement}\n    }\n}\n";

        $visitor = new CognitiveComplexityVisitor();
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        self::assertSame($expected, $visitor->getComplexities()['App\Service::process']);
    }

    /**
     * A self-call in every spelling PHP resolves to the unit: an import alias or a string
     * callee of the own function, `$this::m()` and a literal `{'m'}` member name. A string
     * callee is fully qualified, and an alias of another function is no self-call.
     */
    #[Test]
    public function itCountsEverySpellingOfASelfCallAsRecursion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
use function App\aliased as own;
use function Other\shadowed as foreign;
function aliased($n) { return own($n); }
function literal($n) { return 'App\literal'($n); }
function globalLiteral($n) { return 'globalLiteral'($n); }
function shadowed($n) { return foreign($n); }
class Service
{
    public function thisAsClass($n) { return $this::thisAsClass($n); }
    public function literalMember($n) { return $this->{'literalMember'}($n); }
    public function nullsafeLiteralMember($n) { return $this?->{'nullsafeLiteralMember'}($n); }
    public function literalStatic($n) { return self::{'literalStatic'}($n); }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);
        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        self::assertSame([
            'App\\aliased' => 1,
            'App\\literal' => 1,
            'App\\globalLiteral' => 0,
            'App\\shadowed' => 0,
            'App\\Service::thisAsClass' => 1,
            'App\\Service::literalMember' => 1,
            'App\\Service::nullsafeLiteralMember' => 1,
            'App\\Service::literalStatic' => 1,
        ], $visitor->getComplexities());
    }

    /**
     * Fix 1: self::process() inside process() should BE recursion.
     */
    #[Test]
    public function itDetectsSelfStaticCallAsRecursion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class Service
{
    public static function process() {
        if (true) {                // +1
            self::process();       // +1 recursion
        }
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // +1 (if) + 1 (recursion) = 2
        self::assertSame(2, $complexities['App\Service::process']);
    }

    /**
     * Fix 1: OtherClass::process() inside process() should NOT be recursion.
     */
    #[Test]
    public function itDoesNotTreatOtherClassStaticCallAsRecursion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class Service
{
    public function process() {
        if (true) {                    // +1
            OtherClass::process();     // NOT recursion
        }
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // Only +1 for the if, no recursion bonus
        self::assertSame(1, $complexities['App\Service::process']);
    }

    /**
     * Fix 2: nested else should get +1 regardless of nesting depth.
     */
    #[Test]
    public function itAssignsNoNestingBonusToNestedElse(): void
    {
        $code = <<<'PHP'
<?php
function nestedElse($a, $b, $c) {
    if ($a) {                   // +1 (nesting=0)
        if ($b) {               // +2 (1 + nesting=1)
            if ($c) {           // +3 (1 + nesting=2)
                echo 'deep';
            } else {            // +1 (else: no nesting bonus per SonarSource)
                echo 'else';
            }
        }
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // +1 + 2 + 3 + 1 = 7
        self::assertSame(7, $complexities['nestedElse']);
    }

    /**
     * Problem #3: leaveNode for ClassMethod inside anonymous class must not call endMethod().
     * The method inside the anonymous class should not affect the outer method's complexity.
     */
    #[Test]
    public function itDoesNotLeakAnonymousClassMethodComplexityToOuterMethod(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class Outer
{
    public function outerMethod($x) {
        if ($x) {                           // +1
            $obj = new class {
                public function innerMethod($a, $b) {
                    // Complex logic inside anonymous class — must NOT affect outerMethod
                    if ($a) {
                        foreach ($b as $item) {
                            if ($item > 0) {
                                echo $item;
                            }
                        }
                    }
                }
            };
        }
        if ($x > 1) {                      // +1
            return true;
        }
        return false;
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // outerMethod should only have +1 (first if) + 1 (second if) = 2
        // The anonymous class method must NOT contribute to outerMethod's complexity
        self::assertSame(2, $complexities['App\Outer::outerMethod']);
    }

    /**
     * Problem #11: FuncCall inside ClassMethod must NOT be treated as recursion.
     * A method named count() calling built-in count($arr) is not recursive.
     */
    #[Test]
    public function itDoesNotTreatFuncCallInClassMethodAsRecursion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class MyClass
{
    public function count(array $items): int {
        if (empty($items)) {                // +1
            return 0;
        }
        return \count($items);              // NOT recursion — this is a global function call
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // Only +1 for the if, NO recursion penalty
        self::assertSame(1, $complexities['App\MyClass::count']);
    }

    /**
     * Standalone function calling itself IS recursion (FuncCall recursion still works).
     */
    #[Test]
    public function itDetectsFuncCallInStandaloneFunctionAsRecursion(): void
    {
        $code = <<<'PHP'
<?php
function myRecursive($n) {
    if ($n <= 0) {              // +1
        return 0;
    }
    return myRecursive($n - 1); // +1 recursion
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // +1 (if) + 1 (recursion) = 2
        self::assertSame(2, $complexities['myRecursive']);
    }

    /**
     * ElseIf at deep nesting should get only +1 (no nesting bonus per SonarSource spec).
     */
    #[Test]
    public function itAssignsNoNestingBonusToElseifAtDeepNesting(): void
    {
        $code = '<?php function f($a, $b, $c) { if ($a) { if ($b) {} elseif ($c) {} } }';

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // if ($a): +1 (nesting=0)
        // if ($b): +2 (1 + nesting=1)
        // elseif ($c): +1 (B1 only, no nesting bonus)
        // Total: 4
        self::assertSame(4, $complexities['f']);
    }

    /**
     * Closure inside anonymous class method should NOT appear in metrics of outer class.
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

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // outerMethod should have complexity 0 — the closure inside anonymous class is ignored
        self::assertSame(0, $complexities['App\Outer::outerMethod']);
    }

    /**
     * ArrowFunction inside anonymous class method should NOT appear in metrics of outer class.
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

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // outerMethod should have complexity 0
        self::assertSame(0, $complexities['App\Outer::outerMethod']);
    }

    /**
     * Goto inside nested if should be +1 regardless of nesting depth (B1 only, no nesting bonus).
     */
    #[Test]
    public function itAssignsNoNestingBonusToGoto(): void
    {
        $code = <<<'PHP'
<?php
function f($a, $b) {
    if ($a) {
        if ($b) {
            goto end;
        }
    }
    end:
    return;
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // if ($a): +1 (nesting=0)
        // if ($b): +2 (1 + nesting=1)
        // goto: +1 (B1 only, NO nesting bonus)
        // Total: 4
        self::assertSame(4, $complexities['f']);
    }

    /**
     * Labeled break inside nested loop should be +1 regardless of nesting depth.
     */
    #[Test]
    public function itAssignsNoNestingBonusToLabeledBreak(): void
    {
        $code = <<<'PHP'
<?php
function f() {
    for ($i = 0; $i < 10; $i++) {
        for ($j = 0; $j < 10; $j++) {
            break 2;
        }
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // for: +1 (nesting=0)
        // for: +2 (1 + nesting=1)
        // break 2: +1 (B1 only, NO nesting bonus)
        // Total: 4
        self::assertSame(4, $complexities['f']);
    }

    /**
     * A logical sequence of the outer method must not continue into a closure written inside it.
     */
    #[Test]
    public function itDoesNotLeakNodeStackIntoClosure(): void
    {
        $code = <<<'PHP'
<?php
function outer($a, $b) {
    if ($a || $b) {                         // +1 (if) + 1 (||) = 2
        $fn = function($c, $d) {            // closure +0, raises nesting to 2
            if ($c || $d) {                 // +3 (if at nesting=2) + 1 (||)
                return true;
            }
            return false;
        };
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // outer: +1 (if) + 1 (||) = 2
        self::assertSame(2, $complexities['outer']);
        // closure: +3 (if at nesting=2) + 1 (|| starts a fresh sequence) = 4
        self::assertSame(4, $complexities['outer::{closure#1}']);
    }

    /**
     * Logical operators after a closure are scored by the outer method's rules again.
     */
    #[Test]
    public function itRestoresNodeStackAfterClosure(): void
    {
        $code = <<<'PHP'
<?php
function outer($a, $b, $c) {
    if ($a || $b) {                         // +1 (if) + 1 (||) = 2
        $fn = function() { return 1; };     // closure +0
        if ($c || $a) {                     // +2 (if at nesting=1) + 1 (||) = 3
            return true;
        }
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // outer: +1 (if) + 1 (||) + 2 (if at nesting=1) + 1 (||) = 5
        self::assertSame(5, $complexities['outer']);
    }

    /**
     * Bug fix: \Other\Namespace\foo() called inside function foo() must NOT be detected as recursion.
     */
    #[Test]
    public function itDoesNotTreatNamespacedFunctionCallAsFalseRecursion(): void
    {
        $code = <<<'PHP'
<?php
function foo($n) {
    if ($n > 0) {                           // +1
        return \Other\Namespace\foo($n);    // NOT recursion — different namespace
    }
    return 0;
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // Only +1 for the if, no false recursion
        self::assertSame(1, $complexities['foo']);
    }

    /**
     * Bug fix: Fully-qualified call to same function IS still recursion.
     */
    #[Test]
    public function itDetectsFullyQualifiedSameFunctionAsRecursion(): void
    {
        $code = <<<'PHP'
<?php
function factorial($n) {
    if ($n <= 1) {                  // +1
        return 1;
    }
    return $n * \factorial($n - 1); // +1 recursion (leading \ stripped, no namespace)
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // +1 (if) + 1 (recursion) = 2
        self::assertSame(2, $complexities['factorial']);
    }

    /**
     * Bug fix: parent::method() is NOT recursion — it calls the parent class method.
     */
    #[Test]
    public function itDoesNotTreatParentStaticCallAsRecursion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class Child
{
    public function process() {
        if (true) {                // +1
            parent::process();     // NOT recursion — calls parent's method
        }
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // Only +1 for the if, no recursion
        self::assertSame(1, $complexities['App\Child::process']);
    }

    /**
     * Ensure static::method() IS still detected as recursion (late static binding calls self).
     */
    #[Test]
    public function itDetectsStaticCallAsRecursion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class Service
{
    public static function process() {
        if (true) {                // +1
            static::process();     // +1 recursion (late static binding)
        }
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        // +1 (if) + 1 (recursion) = 2
        self::assertSame(2, $complexities['App\Service::process']);
    }

    #[Test]
    public function itResetsState(): void
    {
        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        $code1 = <<<'PHP'
<?php
function first($a) {
    if ($a) {
        return true;
    }
    return false;
}
PHP;

        $ast1 = $parser->parse($code1) ?? [];
        NameResolution::resolve($ast1);
        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast1);

        self::assertArrayHasKey('first', $visitor->getComplexities());

        // Reset
        $visitor->reset();

        $code2 = <<<'PHP'
<?php
function second() {
    return true;
}
PHP;

        $ast2 = $parser->parse($code2) ?? [];
        NameResolution::resolve($ast2);
        $traverser2 = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser2->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser2->addVisitor($visitor);
        $traverser2->traverse($ast2);

        $complexities = $visitor->getComplexities();

        // Should only contain second function
        self::assertArrayNotHasKey('first', $complexities);
        self::assertArrayHasKey('second', $complexities);
        self::assertSame(0, $complexities['second']);
    }

    #[Test]
    public function itTracksIncrementsWithNestedStructures(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class Service
{
    public function process($items, $flag) {
        if ($flag) {               // +1 (if, nesting=0)
            foreach ($items as $item) {  // +2 (foreach, nesting=1)
                if ($item > 0) {         // +3 (if, nesting=2)
                    return $item;
                }
            }
        } else {                   // +1 (else)
            return null;
        }
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $increments = $visitor->getIncrements();
        $fqn = 'App\Service::process';

        self::assertArrayHasKey($fqn, $increments);
        self::assertCount(4, $increments[$fqn]);

        // Verify first increment (if at nesting=0 → +1)
        self::assertSame('if', $increments[$fqn][0]['type']);
        self::assertSame(1, $increments[$fqn][0]['points']);

        // Verify second increment (foreach at nesting=1 → +2)
        self::assertSame('foreach', $increments[$fqn][1]['type']);
        self::assertSame(2, $increments[$fqn][1]['points']);

        // Verify third increment (nested if at nesting=2 → +3)
        self::assertSame('if', $increments[$fqn][2]['type']);
        self::assertSame(3, $increments[$fqn][2]['points']);

        // Verify fourth increment (else → +1)
        self::assertSame('else', $increments[$fqn][3]['type']);
        self::assertSame(1, $increments[$fqn][3]['points']);

        // All increments have line numbers
        foreach ($increments[$fqn] as $inc) {
            self::assertArrayHasKey('line', $inc);
            self::assertGreaterThan(0, $inc['line']);
        }
    }

    #[Test]
    public function itRecordsAnElseIfAsOneElseifIncrementOnTheIfLine(): void
    {
        $code = <<<'PHP'
<?php
function f($a, $b) {
    if ($a) {
    } else
        if ($b) {
        }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        self::assertSame(
            [['type' => 'if', 'line' => 3, 'points' => 1], ['type' => 'elseif', 'line' => 5, 'points' => 1]],
            $visitor->getIncrements()['f'],
        );
    }

    #[Test]
    public function itRefusesAnElseWithALoneIfWhenTheParserLeftNoEndPosition(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse('<?php function f($a, $b) { if ($a) {} else if ($b) {} }') ?? [];
        NameResolution::resolve($ast);
        $outerIf = (new NodeFinder())->findFirstInstanceOf($ast, If_::class);
        self::assertNotNull($outerIf);
        $outerIf->setAttributes(array_diff_key($outerIf->getAttributes(), ['endFilePos' => true]));

        $visitor = new CognitiveComplexityVisitor();
        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('endFilePos');
        $traverser->traverse($ast);
    }

    #[Test]
    public function itRecordsNoIncrementForNullCoalescing(): void
    {
        $code = '<?php function f($a, $b) { $a ??= $b ?? 1; return $a ? 1 : 2; }';

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $methods = $visitor->getCallablesWithMetrics(RelativePath::fromString('src/f.php'));
        self::assertCount(1, $methods);

        $entries = $methods[0]->metrics->entries('cognitive-complexity.increments');
        self::assertSame(['ternary'], array_column($entries, 'type'));
        self::assertSame(1, $methods[0]->metrics->get('complexity.cognitive'));
    }

    #[Test]
    public function itPassesIncrementsViaMethodsWithMetrics(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class Service
{
    public function process($x) {
        if ($x) {          // +1
            return true;
        }
    }
}
PHP;

        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $methods = $visitor->getCallablesWithMetrics(RelativePath::fromString('src/Service.php'));
        self::assertCount(1, $methods);

        $entries = $methods[0]->metrics->entries('cognitive-complexity.increments');
        self::assertCount(1, $entries);
        self::assertSame('if', $entries[0]['type']);
        self::assertSame(1, $entries[0]['points']);
    }

    /**
     * Each case is a clause of the SonarSource whitepaper (v1.7, Appendix B)
     * or a documented PHP-specific reading of it.
     *
     * @param array<string, int> $expected Map of FQN => expected complexity
     * @param ?int $whitepaperTotal The whitepaper's score for the outermost method: the sum over it and its lambdas
     */
    #[Test]
    #[DataProvider('provideSpecificationCases')]
    public function itFollowsTheWhitepaperSpecification(string $code, array $expected, ?int $whitepaperTotal = null): void
    {
        $visitor = new CognitiveComplexityVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $visitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $complexities = $visitor->getComplexities();

        foreach ($expected as $fqn => $expectedComplexity) {
            self::assertArrayHasKey($fqn, $complexities, "Missing complexity for $fqn");
            self::assertSame($expectedComplexity, $complexities[$fqn], "Cognitive complexity mismatch for $fqn");
        }

        if ($whitepaperTotal !== null) {
            self::assertSame($whitepaperTotal, array_sum($complexities), 'Sum over the method and its lambdas');
        }
    }

    /**
     * @return iterable<string, array{code: string, expected: array<string, int>, whitepaperTotal?: int}>
     */
    public static function provideSpecificationCases(): iterable
    {
        // B3: the ternary operator receives a nesting increment.
        yield 'ternary inside if gets the nesting increment' => [
            'code' => '<?php function f($a, $b) { if ($a) { $x = $b ? 1 : 2; } }',
            'expected' => ['f' => 3], // if +1, ternary +2 (nesting=1)
        ];

        // B2: the ternary operator increments the nesting level of its branches.
        yield 'ternary nested in a ternary branch' => [
            'code' => '<?php function f($a, $b) { return $a ? ($b ? 1 : 2) : 3; }',
            'expected' => ['f' => 3], // outer ternary +1, inner ternary +2 (nesting=1)
        ];

        // A condition is not nested inside the structure it controls.
        yield 'ternary in an if condition is not nested' => [
            'code' => '<?php function f($a, $b, $c) { if ($a ? $b : $c) {} }',
            'expected' => ['f' => 2], // if +1, ternary +1 (nesting=0)
        ];

        yield 'ternary in a foreach subject is not nested' => [
            'code' => '<?php function f($a, $b, $c) { foreach ($a ? $b : $c as $x) {} }',
            'expected' => ['f' => 2],
        ];

        yield 'ternary in a match subject is not nested' => [
            'code' => '<?php function f($a) { return match ($a ? 1 : 2) { 1 => 0, default => 1 }; }',
            'expected' => ['f' => 2],
        ];

        yield 'ternary in a match arm is nested' => [
            'code' => '<?php function f($a, $b) { return match ($a) { 1 => $b ? 1 : 2, default => 0 }; }',
            'expected' => ['f' => 3], // match +1, ternary +2 (nesting=1)
        ];

        yield 'ternary in a switch case is nested' => [
            'code' => '<?php function f($a, $b) { switch ($a) { case 1: $x = $b ? 1 : 2; } }',
            'expected' => ['f' => 3],
        ];

        yield 'ternary in a catch body is nested' => [
            'code' => '<?php function f($b) { try {} catch (\Exception $e) { $x = $b ? 1 : 2; } }',
            'expected' => ['f' => 3],
        ];

        // B2: else increments the nesting level.
        yield 'ternary in an else body is nested' => [
            'code' => '<?php function f($a, $b) { if ($a) {} else { $x = $b ? 1 : 2; } }',
            'expected' => ['f' => 4], // if +1, else +1, ternary +2
        ];

        yield 'ternary in an elseif condition is not nested' => [
            'code' => '<?php function f($a, $b) { if ($a) {} elseif ($b ? 1 : 0) {} }',
            'expected' => ['f' => 3], // if +1, elseif +1, ternary +1
        ];

        yield 'ternary in a do-while condition is not nested' => [
            'code' => '<?php function f($a) { do {} while ($a ? 1 : 0); }',
            'expected' => ['f' => 2],
        ];

        yield 'short ternary inside if gets the nesting increment' => [
            'code' => '<?php function f($a, $b) { if ($a) { $x = $b ?: 1; } }',
            'expected' => ['f' => 3],
        ];

        // "there is no structural increment for lambdas [...] such methods do
        // increment the nesting level": the whitepaper's myMethod2 scores 2.
        // The lambda is its own unit here; the whitepaper's total is the sum.
        yield 'whitepaper myMethod2: lambda adds nothing and nests its body' => [
            'code' => '<?php function myMethod2($c) { $r = function () use ($c) { if ($c) {} }; }',
            'expected' => ['myMethod2' => 0, 'myMethod2::{closure#1}' => 2], // closure +0, if +2 (nesting=1)
            'whitepaperTotal' => 2,
        ];

        yield 'closure without control flow adds nothing' => [
            'code' => '<?php function f() { $fn = function () { return 1; }; }',
            'expected' => ['f' => 0, 'f::{closure#1}' => 0],
        ];

        yield 'arrow function without control flow adds nothing' => [
            'code' => '<?php function f() { $fn = fn () => 1; }',
            'expected' => ['f' => 0, 'f::{closure#1}' => 0],
        ];

        yield 'arrow function body is nested one level' => [
            'code' => '<?php function f($a) { return array_map(fn ($x) => $x ? 1 : 0, $a); }',
            'expected' => ['f' => 0, 'f::{closure#1}' => 2], // ternary +2 (nesting=1)
        ];

        // The whitepaper's "#if DEBUG" variant: a lambda one level deep puts its if at nesting=2.
        yield 'closure inside an if body' => [
            'code' => '<?php function f($a, $b) { if ($a) { $fn = function () use ($b) { if ($b) {} }; } }',
            'expected' => ['f' => 1, 'f::{closure#1}' => 3], // if +1; inner if +3 (nesting=2)
            'whitepaperTotal' => 4,
        ];

        yield 'closure in an if condition is nested one level' => [
            'code' => '<?php function f($a) { if (array_filter($a, fn ($y) => $y ? 1 : 0)) {} }',
            'expected' => ['f' => 1, 'f::{closure#1}' => 2], // if +1; ternary +2 (lambda nesting=1)
        ];

        yield 'closure in a ternary branch is nested twice' => [
            'code' => '<?php function f($a, $b) { $f = $a ? function () use ($b) { if ($b) {} } : null; }',
            'expected' => ['f' => 1, 'f::{closure#1}' => 3], // ternary +1; if +3 (ternary +1, lambda +1)
        ];

        yield 'lambda in a lambda continues the nesting' => [
            'code' => '<?php function f($a) { $g = function () use ($a) { $h = fn () => $a ? 1 : 2; }; }',
            'expected' => ['f' => 0, 'f::{closure#1}' => 0, 'f::{closure#1}::{closure#1}' => 3], // ternary +3 (nesting=2)
            'whitepaperTotal' => 3,
        ];

        yield 'logical sequence inside a lambda starts fresh' => [
            'code' => '<?php function f($a, $x, $z) { return $a && array_filter($x, fn ($y) => $y && $z); }',
            'expected' => ['f' => 1, 'f::{closure#1}' => 1], // outer && +1; inner && +1
        ];

        yield 'nesting is restored after a closure' => [
            'code' => '<?php function f($a, $b, $c) { if ($a) { $fn = function () use ($b) { if ($b) {} }; if ($c) {} } }',
            'expected' => ['f' => 3, 'f::{closure#1}' => 3], // if +1, if $c +2; closure if +3
        ];

        yield 'closure at file level starts at nesting zero' => [
            'code' => '<?php $f = function ($a) { if ($a) {} };',
            'expected' => ['{closure#1}' => 1],
        ];

        yield 'lambda inside a file-level closure continues its nesting' => [
            'code' => '<?php $f = function ($a) { $g = fn () => $a ? 1 : 2; };',
            'expected' => ['{closure#1}' => 0, '{closure#1}::{closure#1}' => 2], // ternary +2 (nesting=1)
        ];

        yield 'closure in a method is a separate unit of the method' => [
            'code' => '<?php namespace App; class C { public function m($a) { return function () use ($a) { if ($a) {} }; } }',
            'expected' => ['App\C::m' => 0, 'App\C::m::{closure#1}' => 2],
        ];

        // B1: "each method in a recursion cycle" is one increment, not one per call.
        yield 'recursion counts once per method' => [
            'code' => '<?php function fib($n) { return fib($n - 1) + fib($n - 2); }',
            'expected' => ['fib' => 1],
        ];

        yield 'method recursion counts once per method' => [
            'code' => '<?php namespace App; class C { public function m($a) { $this->m($a); return $this->m($a); } }',
            'expected' => ['App\C::m' => 1],
        ];

        // A direct self-call in every spelling PHP resolves to the same callable.
        yield 'method self-call spelled in another letter case' => [
            'code' => '<?php namespace App; class C { public function m($a) { return $this->M($a); } }',
            'expected' => ['App\C::m' => 1],
        ];

        yield 'nullsafe method self-call' => [
            'code' => '<?php namespace App; class C { public function ns($a) { return $this?->ns($a); } }',
            'expected' => ['App\C::ns' => 1],
        ];

        yield 'static self-call through the own class name' => [
            'code' => '<?php namespace App; class R { public static function st($a) { return R::st($a) + \App\R::sT($a); } }',
            'expected' => ['App\R::st' => 1],
        ];

        yield 'static self-call through an imported class alias' => [
            'code' => '<?php namespace App; use App\Own as O; class Own { public static function m() { O::m(); } }',
            'expected' => ['App\Own::m' => 1],
        ];

        yield 'static self-call through an alias in another letter case' => [
            'code' => '<?php namespace App; use App\Own as O; class Own { public static function m() { o::M(); } }',
            'expected' => ['App\Own::m' => 1],
        ];

        yield 'static self-call through a namespace-relative class name' => [
            'code' => '<?php namespace App; class Own { public static function m() { namespace\Own::m(); } }',
            'expected' => ['App\Own::m' => 1],
        ];

        yield 'static self-call through an imported namespace prefix' => [
            'code' => '<?php namespace App; use App as Prefix; class Own { public static function m() { Prefix\Own::m(); } }',
            'expected' => ['App\Own::m' => 1],
        ];

        yield 'static self-call through a fully qualified name in another letter case' => [
            'code' => '<?php namespace App; class Own { public static function m() { \aPp\oWn::M(); } }',
            'expected' => ['App\Own::m' => 1],
        ];

        yield 'an imported alias of a foreign class is not a self-call' => [
            'code' => '<?php namespace App; use Other\Own as O; class Own { public static function m() { O::m(); } }',
            'expected' => ['App\Own::m' => 0],
        ];

        yield 'best-effort AST: a PHP-invalid own-name import collision is not a self-call' => [
            'code' => '<?php namespace App; use Other\Own; class Own { public static function m() { Own::m(); } }',
            'expected' => ['App\Own::m' => 0],
        ];

        yield 'function self-call spelled in another letter case' => [
            'code' => '<?php function k($a) { return K($a); }',
            'expected' => ['k' => 1],
        ];

        yield 'namespaced function self-call through its fully qualified name' => [
            'code' => '<?php namespace App; function g($a) { return \App\g($a); }',
            'expected' => ['App\g' => 1],
        ];

        yield 'namespaced function self-call through a namespace-relative name' => [
            'code' => '<?php namespace App; function g($a) { return namespace\g($a); }',
            'expected' => ['App\g' => 1],
        ];

        yield 'a same-named method of another class is not a self-call' => [
            'code' => '<?php namespace App; class R { public static function st($a) { return \Other\R::st($a) + Q::st($a); } }',
            'expected' => ['App\R::st' => 0],
        ];

        yield 'a same-named function of another namespace is not a self-call' => [
            'code' => '<?php namespace App; function g($a) { return \Other\g($a) + Sub\g($a); }',
            'expected' => ['App\g' => 0],
        ];

        // B1: "sequences of binary logical operators", read in source order as the whitepaper writes them.
        yield 'whitepaper: each new sequence of like operators' => [
            'code' => '<?php function f($a, $b, $c, $d, $e, $g) { if ($a && $b && $c || $d || $e && $g) {} }',
            'expected' => ['f' => 4], // if +1, `&& &&` +1, `|| ||` +1, `&&` +1
        ];

        yield 'whitepaper: a negated group is a sequence of its own' => [
            'code' => '<?php function f($a, $b, $c) { if ($a && !($b && $c)) {} }',
            'expected' => ['f' => 3], // if +1, && +1, && inside !() +1
        ];

        yield 'a sequence in a call argument is a sequence of its own' => [
            'code' => '<?php function f($a, $b, $c) { return $a && g($b && $c); }',
            'expected' => ['f' => 2],
        ];

        yield 'a parenthesised group of another operator splits the outer sequence' => [
            'code' => '<?php function f($a, $b, $c, $d) { return $a && ($b || $c) && $d; }',
            'expected' => ['f' => 3], // `&&`, `||`, `&&` in source order
        ];

        yield 'an operator change in the middle of a chain' => [
            'code' => '<?php function f($a, $b, $c, $d) { return $a || $b && $c || $d; }',
            'expected' => ['f' => 3], // `||`, `&&`, `||` in source order
        ];

        yield 'a parenthesised group of the same operator continues the sequence' => [
            'code' => '<?php function f($a, $b, $c) { return $a && ($b && $c); }',
            'expected' => ['f' => 1],
        ];

        yield 'word and symbol spellings of one operator form one sequence' => [
            'code' => '<?php function f($a, $b, $c) { return ($a and $b && $c); }',
            'expected' => ['f' => 1],
        ];

        // B1/B2: `else if` is the hybrid `else if` of the whitepaper, whichever way PHP spells it.
        yield 'whitepaper: an else if chain' => [
            'code' => '<?php function f($a, $b, $c) { if ($a) {} else if ($b) {} else if ($c) {} else {} }',
            'expected' => ['f' => 4], // if +1, else if +1, else if +1, else +1
        ];

        yield 'else if scores as elseif' => [
            'code' => '<?php function f($a, $b, $c) { if ($a) {} else if ($b) { if ($c) {} } }',
            'expected' => ['f' => 4], // if +1, else if +1, inner if +2 (nesting=1)
        ];

        yield 'a comment between else and if keeps the else if' => [
            'code' => '<?php function f($a, $b) { if ($a) {} else /* then */ if ($b) {} }',
            'expected' => ['f' => 2],
        ];

        yield 'an if alone in a braced else is nested in it' => [
            'code' => '<?php function f($a, $b) { if ($a) {} else { if ($b) {} else {} } }',
            'expected' => ['f' => 5], // if +1, else +1, if +2 (nesting=1), inner else +1
        ];

        yield 'an if alone in an alternative-syntax else is nested in it' => [
            'code' => '<?php function f($a, $b) { if ($a): else: if ($b) {} endif; }',
            'expected' => ['f' => 4], // if +1, else +1, if +2 (nesting=1)
        ];

        // "Cognitive Complexity ignores null-coalescing operators" (whitepaper p. 6).
        yield 'null coalescing is ignored' => [
            'code' => '<?php function f($a, $b) { return $a ?? $b ?? 1; }',
            'expected' => ['f' => 0],
        ];

        yield 'null-coalescing assignment is ignored' => [
            'code' => '<?php function f($a) { $a ??= 1; return $a; }',
            'expected' => ['f' => 0],
        ];

        yield 'null coalescing is ignored at any nesting level' => [
            'code' => '<?php function f($a, $b) { if ($b) { foreach ($a as $x) { $y = $x ?? 0; $x ??= 1; } } }',
            'expected' => ['f' => 3], // if +1, foreach +2 (nesting=1)
        ];

        // The ternary spellings stay conditionals: `?:` is not null-coalescing.
        yield 'short ternary next to null coalescing still counts' => [
            'code' => '<?php function f($a, $b) { return ($a ?? $b) ?: 1; }',
            'expected' => ['f' => 1],
        ];

        // The whitepaper ignores null-safe navigation (`a?.myObj`).
        yield 'nullsafe access is not counted' => [
            'code' => '<?php function f($a) { return $a?->b?->c(); }',
            'expected' => ['f' => 0],
        ];
    }
}
