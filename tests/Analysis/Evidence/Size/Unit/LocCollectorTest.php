<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Size\Unit;

use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Size\LocCollector;
use Qualimetrix\Analysis\Evidence\Size\LocVisitor;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\FileDeclarationIndex;
use Qualimetrix\Core\Symbol\SymbolLevel;
use SplFileInfo;

#[CoversClass(LocCollector::class)]
#[CoversClass(LocVisitor::class)]
final class LocCollectorTest extends TestCase
{
    private LocCollector $collector;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->collector = new LocCollector();
        $this->tempDir = sys_get_temp_dir() . '/loc_collector_test_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        // Cleanup temp files
        $files = glob($this->tempDir . '/*');

        if ($files !== false) {
            foreach ($files as $file) {
                unlink($file);
            }
        }

        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
    }

    #[Test]
    public function itMeasuresTheOwnSpanOfEveryNamedClassLike(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Pair
{
    public function run(): void {}
}
interface Greeter
{
    public function greet(): void;
}
trait Greeting
{
    public function greet(): void {}
}
enum Status
{
    case Active;
}
$anonymous = new class {};
PHP;
        $bag = $this->collectMetrics($code);
        $classes = $this->collector->getClassesWithMetrics(\Qualimetrix\Core\Path\RelativePath::fromString('Kinds.php'));

        self::assertCount(4, $classes);
        self::assertSame(['Pair', 'Greeter', 'Greeting', 'Status'], array_map(static fn($class): ?string => $class->declarationPath->logical->type, $classes));
        foreach ($classes as $class) {
            self::assertSame(4, $class->metrics->get('size.class-loc'));
            self::assertSame(4, $bag->get('size.class-loc:App\\' . $class->declarationPath->logical->type));
        }
    }

    #[Test]
    public function itGetsName(): void
    {
        self::assertSame('loc', $this->collector->getName());
    }

    #[Test]
    public function itProvides(): void
    {
        self::assertSame(['size.loc', 'size.lloc', 'size.cloc', 'size.class-loc'], $this->collector->provides());
    }

    #[Test]
    public function itHandlesEmptyFile(): void
    {
        $metrics = $this->collectMetrics('');

        self::assertSame(0, $metrics->get('size.loc'));
        self::assertSame(0, $metrics->get('size.lloc'));
        self::assertSame(0, $metrics->get('size.cloc'));
    }

    #[Test]
    public function itCountsSingleLine(): void
    {
        $code = '<?php echo "hello";';

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('size.loc'));
        self::assertSame(1, $metrics->get('size.lloc'));
        self::assertSame(0, $metrics->get('size.cloc'));
    }

    #[Test]
    public function itCountsMultipleLines(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Test
{
    public function foo(): void
    {
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // 10 lines total (heredoc doesn't add trailing newline)
        self::assertSame(10, $metrics->get('size.loc'));
        // 2 empty lines (lines 2, 4)
        // LLOC = 10 - 2 - 0 = 8
        self::assertSame(8, $metrics->get('size.lloc'));
        self::assertSame(0, $metrics->get('size.cloc'));
    }

    /** PHP 8.6 added the form feed to trim()'s default set; LLOC must not follow the runtime. */
    #[Test]
    public function itCountsAFormFeedLineAsLogicalOnEveryRuntime(): void
    {
        $metrics = $this->collectMetrics("<?php\n\$a = '\n\f\n';\n");

        self::assertSame(4, $metrics->get('size.loc'));
        self::assertSame(4, $metrics->get('size.lloc'));
    }

    #[Test]
    public function itCountsSingleLineComment(): void
    {
        $code = <<<'PHP'
<?php

// This is a comment
class Test {}
PHP;

        $metrics = $this->collectMetrics($code);

        // 4 lines
        self::assertSame(4, $metrics->get('size.loc'));
        // 1 comment line
        self::assertSame(1, $metrics->get('size.cloc'));
        // 1 empty line (line 2)
        // LLOC = 4 - 1 - 1 = 2
        self::assertSame(2, $metrics->get('size.lloc'));
    }

    #[Test]
    public function itCountsMultiLineComment(): void
    {
        $code = <<<'PHP'
<?php

/*
 * Multi-line
 * comment
 */
class Test {}
PHP;

        $metrics = $this->collectMetrics($code);

        // 7 lines
        self::assertSame(7, $metrics->get('size.loc'));
        // 4 comment lines (lines 3-6)
        self::assertSame(4, $metrics->get('size.cloc'));
        // 1 empty line (line 2)
        // LLOC = 7 - 1 - 4 = 2
        self::assertSame(2, $metrics->get('size.lloc'));
    }

    #[Test]
    public function itCountsDocBlock(): void
    {
        $code = <<<'PHP'
<?php

/**
 * DocBlock comment
 */
class Test
{
    /**
     * Method doc
     * @return void
     */
    public function foo(): void {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        // 13 lines
        self::assertSame(13, $metrics->get('size.loc'));
        // Doc blocks: lines 3-5 (3 lines) + lines 8-11 (4 lines) = 7
        self::assertSame(7, $metrics->get('size.cloc'));
    }

    #[Test]
    public function itCountsHashComment(): void
    {
        $code = <<<'PHP'
<?php

# Hash style comment
class Test {}
PHP;

        $metrics = $this->collectMetrics($code);

        // 4 lines
        self::assertSame(4, $metrics->get('size.loc'));
        // 1 comment line
        self::assertSame(1, $metrics->get('size.cloc'));
    }

    #[Test]
    public function itHandlesInlineComment(): void
    {
        $code = <<<'PHP'
<?php

$x = 1; // inline comment
PHP;

        $metrics = $this->collectMetrics($code);

        // 3 lines
        self::assertSame(3, $metrics->get('size.loc'));
        // Line 3 has code AND a comment — it's NOT a pure comment line
        self::assertSame(0, $metrics->get('size.cloc'));
        // LLOC = 3 - 1 empty - 0 pure comments = 2
        self::assertSame(2, $metrics->get('size.lloc'));
    }

    #[Test]
    public function itDoesNotReduceLlocForInlineComment(): void
    {
        $code = <<<'PHP'
<?php

$a = 1; // inline comment
$b = 2; /* block inline */ $c = 3;
// pure comment line
$d = 4;
PHP;

        $metrics = $this->collectMetrics($code);

        // 6 lines
        self::assertSame(6, $metrics->get('size.loc'));
        // Only line 5 is a pure comment line (line 3 and 4 have code tokens too)
        self::assertSame(1, $metrics->get('size.cloc'));
        // LLOC = 6 - 1 empty - 1 pure comment = 4
        self::assertSame(4, $metrics->get('size.lloc'));

        $punctuation = <<<'PHP'
<?php

// comment only
# hash comment only
/* block comment only */
/**
 * docblock body
 */
function f(array $a): array
{
    { // brace-open + //
        $b = [ # x
            1,
            2, // comma + //
        ]; // close array + //
        $c = \count(
            $a
        ); /* close call + block */
        if ($b) {
            $c++;
        } // brace-close + //
        if ($c) {
            $c--;
        } # brace-close + hash
        if ($a) {
            $c--;
        } /* brace-close + block */
        if ($a) {
            $c--;
        } /** brace-close + docblock */
        if ($a) {
            $c--;
        }
        $d = 1; // code + comment
        /* lead */ $e = 2;
        $f = [
        ] // ] + // (statement ends next line)
        ;
        $h = f(
            [] // [] + //
        );
        $i = array_map(function ($v) {
            return $v;
        }, $a); // }, $a); has code token
        $j = array_map(static function ($v) {
            return $v;
        }); // }); + //
    /* c */ }
}
PHP;

        $punctuationMetrics = $this->collectMetrics($punctuation);
        self::assertSame(49, $punctuationMetrics->get('size.loc'));
        self::assertSame(42, $punctuationMetrics->get('size.lloc'));
        self::assertSame(6, $punctuationMetrics->get('size.cloc'));
    }

    #[Test]
    public function itCountsMixedCommentStyles(): void
    {
        $code = <<<'PHP'
<?php

// Single line comment
/* Block comment */
# Hash comment
/**
 * DocBlock
 */
class Test {}
PHP;

        $metrics = $this->collectMetrics($code);

        // 9 lines
        self::assertSame(9, $metrics->get('size.loc'));
        // Comments: line 3 (//), line 4 (/**/), line 5 (#), lines 6-8 (docblock) = 6
        self::assertSame(6, $metrics->get('size.cloc'));
    }

    #[Test]
    public function itDoesNotCountTheTerminatingLineBreakAsALine(): void
    {
        $terminated = $this->collectMetrics("<?php\n\$a = 1;\n// note\n");
        $unterminated = $this->collectMetrics("<?php\n\$a = 1;\n// note");

        self::assertSame(3, $terminated->get('size.loc'));
        self::assertSame(3, $unterminated->get('size.loc'));
        self::assertSame(2, $terminated->get('size.lloc'));
        self::assertSame(2, $unterminated->get('size.lloc'));
        self::assertSame(1, $terminated->get('size.cloc'));
    }

    #[Test]
    public function itCountsATrailingBlankLineBeforeTheTerminatingBreak(): void
    {
        $metrics = $this->collectMetrics("<?php\n\$a = 1;\n\n");

        self::assertSame(3, $metrics->get('size.loc'));
        self::assertSame(2, $metrics->get('size.lloc'));
    }

    #[Test]
    public function itHandlesOnlyEmptyLines(): void
    {
        $code = "\n\n\n";

        $metrics = $this->collectMetrics($code);

        // Three line breaks terminate three empty lines
        self::assertSame(3, $metrics->get('size.loc'));
        // All empty
        self::assertSame(0, $metrics->get('size.lloc'));
        self::assertSame(0, $metrics->get('size.cloc'));
    }

    #[Test]
    public function itHandlesOnlyComments(): void
    {
        $code = <<<'PHP'
<?php
// comment 1
// comment 2
// comment 3
PHP;

        $metrics = $this->collectMetrics($code);

        // 4 lines
        self::assertSame(4, $metrics->get('size.loc'));
        // 3 comment lines
        self::assertSame(3, $metrics->get('size.cloc'));
        // LLOC = 4 - 0 - 3 = 1 (just the <?php line)
        self::assertSame(1, $metrics->get('size.lloc'));
    }

    #[Test]
    public function itCountsComplexFile(): void
    {
        $code = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Service;

/**
 * User service handles user operations.
 *
 * @author Test
 */
class UserService
{
    // Configuration
    private array $config;

    /**
     * Constructor.
     */
    public function __construct(array $config)
    {
        $this->config = $config;
    }

    public function getUser(int $id): ?array
    {
        // TODO: implement
        return null;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // 30 lines total
        self::assertSame(30, $metrics->get('size.loc'));
        // Comments: lines 7-11 (5), line 14 (1), lines 17-19 (3), line 27 (1) = 10
        self::assertSame(10, $metrics->get('size.cloc'));
    }

    #[Test]
    public function itProvidesExactSourceSpanMetricsForEveryNamespaceBlock(): void
    {
        $code = <<<'PHP'
<?php
namespace One {
// comment
class A {}
}
namespace Two {

function run(): void {}
}
namespace Empty {}
PHP;

        $fileMetrics = $this->collectMetrics($code);
        $byNamespace = [];
        foreach ($this->collector->getNamespacesWithMetrics() as $namespaceMetrics) {
            $byNamespace[$namespaceMetrics->namespace] = $namespaceMetrics->metrics;
        }

        self::assertSame(10, $fileMetrics->get('size.loc'));
        self::assertSame(4, $byNamespace['One']->get('size.loc'));
        self::assertSame(1, $byNamespace['One']->get('size.cloc'));
        self::assertSame(4, $byNamespace['Two']->get('size.loc'));
        self::assertSame(3, $byNamespace['Two']->get('size.lloc'));
        self::assertSame(1, $byNamespace['Empty']->get('size.loc'));
    }

    #[Test]
    public function itResetsState(): void
    {
        // LocCollector doesn't have state to reset, but we test it doesn't break
        $this->collector->reset();

        // Should still work after reset
        $code = '<?php class A {}';
        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('size.loc'));
    }

    #[Test]
    public function itHandlesWhitespaceOnlyLines(): void
    {
        $code = "<?php\n   \n\t\nclass Test {}";

        $metrics = $this->collectMetrics($code);

        // 4 lines
        self::assertSame(4, $metrics->get('size.loc'));
        // 2 empty lines (whitespace only)
        // LLOC = 4 - 2 = 2
        self::assertSame(2, $metrics->get('size.lloc'));
        self::assertSame(0, $metrics->get('size.cloc'));
    }

    #[Test]
    public function itHandlesTrailingNewline(): void
    {
        $code = "<?php\nclass Test {}\n";

        $metrics = $this->collectMetrics($code);

        // The trailing newline ends line 2; it does not open line 3
        self::assertSame(2, $metrics->get('size.loc'));
        self::assertSame(2, $metrics->get('size.lloc'));
    }

    #[Test]
    public function itGetsMetricDefinitions(): void
    {
        $definitions = $this->collector->getMetricDefinitions();

        self::assertCount(4, $definitions);

        $metricNames = array_map(fn($d) => $d->name, $definitions);
        self::assertContains('size.loc', $metricNames);
        self::assertContains('size.lloc', $metricNames);
        self::assertContains('size.cloc', $metricNames);
        self::assertContains('size.class-loc', $metricNames);

        // File-level metrics (loc, lloc, cloc)
        foreach (\array_slice($definitions, 0, 3) as $definition) {
            self::assertSame(SymbolLevel::File, $definition->collectedAt);

            $namespaceStrategies = $definition->getStrategiesForLevel(SymbolLevel::Namespace_);
            self::assertCount(2, $namespaceStrategies);
            self::assertContains(AggregationStrategy::Sum, $namespaceStrategies);
            self::assertContains(AggregationStrategy::Average, $namespaceStrategies);

            $projectStrategies = $definition->getStrategiesForLevel(SymbolLevel::Project);
            self::assertCount(2, $projectStrategies);
            self::assertContains(AggregationStrategy::Sum, $projectStrategies);
            self::assertContains(AggregationStrategy::Average, $projectStrategies);
        }

        // Class-level metric (classLoc)
        $classLocDef = $definitions[3];
        self::assertSame(SymbolLevel::Class_, $classLocDef->collectedAt);

        $namespaceStrategies = $classLocDef->getStrategiesForLevel(SymbolLevel::Namespace_);
        self::assertCount(4, $namespaceStrategies);
        self::assertContains(AggregationStrategy::Sum, $namespaceStrategies);
        self::assertContains(AggregationStrategy::Average, $namespaceStrategies);
        self::assertContains(AggregationStrategy::Max, $namespaceStrategies);
        self::assertContains(AggregationStrategy::Percentile95, $namespaceStrategies);
    }

    #[Test]
    public function itMeasuresClassLocForSingleClass(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Service;

class UserService
{
    public function create(): void
    {
        // logic
    }

    public function delete(): void
    {
        // logic
    }
}
PHP;
        $metrics = $this->collectMetrics($code);

        // Class spans lines 5-16 = 12 lines
        self::assertSame(12, $metrics->get('size.class-loc:App\Service\UserService'));
    }

    #[Test]
    public function itMeasuresClassLocForMultipleClasses(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class Foo
{
    public function bar(): void {}
}

class Baz
{
    public function qux(): void {}
}
PHP;
        $metrics = $this->collectMetrics($code);

        self::assertNotNull($metrics->get('size.class-loc:App\Foo'));
        self::assertNotNull($metrics->get('size.class-loc:App\Baz'));
    }

    #[Test]
    public function itSkipsAnonymousClassForClassLoc(): void
    {
        $code = <<<'PHP'
<?php
$obj = new class {
    public function foo(): void {}
};
PHP;
        $metrics = $this->collectMetrics($code);

        // No classLoc keys for anonymous classes
        self::assertNull($metrics->get('size.class-loc:'));
    }

    #[Test]
    public function itMeasuresClassLocWithoutNamespace(): void
    {
        $code = <<<'PHP'
<?php
class GlobalClass
{
    public function foo(): void {}
}
PHP;
        $metrics = $this->collectMetrics($code);

        self::assertNotNull($metrics->get('size.class-loc:GlobalClass'));
    }

    #[Test]
    public function itGetsClassesWithMetrics(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Model;

class Order
{
    public function process(): void {}
}
PHP;
        $this->collectMetrics($code);

        $classes = $this->collector->getClassesWithMetrics(\Qualimetrix\Core\Path\RelativePath::fromString('Order.php'));

        self::assertCount(1, $classes);
        self::assertSame('App\Model', $classes[0]->declarationPath->logical->namespace);
        self::assertSame('Order', $classes[0]->declarationPath->logical->type);
        self::assertNotNull($classes[0]->metrics->get('size.class-loc'));
    }

    #[Test]
    public function itGetsClassesWithMetricsWithoutNamespace(): void
    {
        $code = <<<'PHP'
<?php
class Standalone
{
    public function run(): void {}
}
PHP;
        $this->collectMetrics($code);

        $classes = $this->collector->getClassesWithMetrics(\Qualimetrix\Core\Path\RelativePath::fromString('Standalone.php'));

        self::assertCount(1, $classes);
        self::assertSame('', $classes[0]->declarationPath->logical->namespace);
        self::assertSame('Standalone', $classes[0]->declarationPath->logical->type);
    }

    #[Test]
    public function itDeliberatelyDoesNotProvideCallableMetrics(): void
    {
        self::assertNotContains(\Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableMetricsProviderInterface::class, class_implements($this->collector));
    }

    #[Test]
    public function itMeasuresSuppliedBytesEvenWhenTheFileDoesNotExist(): void
    {
        $code = "<?php\n// note\n\nclass Test {}";
        $file = new SplFileInfo($this->tempDir . '/absent.php');
        $ast = (new ParserFactory())->createForHostVersion()->parse($code) ?? [];

        $this->collector->reset();
        $this->collector->measureSource($code);
        $metrics = $this->collector->collect($file, $ast);

        self::assertFileDoesNotExist($file->getPathname());
        self::assertSame(4, $metrics->get('size.loc'));
        self::assertSame(1, $metrics->get('size.cloc'));
        self::assertSame(2, $metrics->get('size.lloc'));
    }

    #[Test]
    public function itKeepsBothSameFileClassSpans(): void
    {
        $this->collectMetrics(<<<'PHP'
<?php
namespace App;
class Twin {}
if (false) {
    class Twin
    {
        public function run(): void {}
    }
}
PHP);

        $classes = $this->collector->getClassesWithMetrics(RelativePath::fromString('src/Duplicate.php'));
        self::assertCount(2, $classes);
        self::assertSame([1, 4], array_map(static fn($class): int|float|null => $class->metrics->get('size.class-loc'), $classes));
    }

    private function collectMetrics(string $code): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag
    {
        // Create actual temp file
        $filePath = $this->tempDir . '/test_' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($filePath, $code);

        $file = new SplFileInfo($filePath);

        // Parse to get AST (even though LOC doesn't use it)
        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $code !== '' ? ($parser->parse($code) ?? []) : [];

        $this->collector->reset();
        $this->collector->useDeclarationIndex(new FileDeclarationIndex());
        $this->collector->measureSource($code);

        $traverser = new NodeTraverser();
        $traverser->addVisitor($this->collector->getVisitor());
        $traverser->traverse($ast);

        return $this->collector->collect($file, $ast);
    }
}
