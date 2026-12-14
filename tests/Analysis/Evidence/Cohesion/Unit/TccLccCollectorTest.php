<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Cohesion\Unit;

use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Cohesion\CohesionCompositionCollector;
use Qualimetrix\Analysis\Evidence\Cohesion\CohesionFactWire;
use Qualimetrix\Analysis\Evidence\Cohesion\TccLccClassData;
use Qualimetrix\Analysis\Evidence\Cohesion\TccLccCollector;
use Qualimetrix\Analysis\Evidence\Cohesion\TccLccVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Core\Symbol\FileDeclarationIndex;
use Qualimetrix\Core\Symbol\SymbolLevel;
use SplFileInfo;

#[CoversClass(TccLccCollector::class)]
#[CoversClass(TccLccVisitor::class)]
#[CoversClass(TccLccClassData::class)]
final class TccLccCollectorTest extends TestCase
{
    private TccLccCollector $collector;

    protected function setUp(): void
    {
        $this->collector = new TccLccCollector();
    }

    #[Test]
    public function itReturnsCollectorName(): void
    {
        self::assertSame('tcc_lcc', $this->collector->getName());
    }

    #[Test]
    public function itProvidesExpectedMetricNames(): void
    {
        $provides = $this->collector->provides();

        self::assertSame([TccLccCollector::FACTS], $provides);
    }

    #[Test]
    public function itDoesNotEmitTccLccForEmptyClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class EmptyClass
{
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Empty class has no public instance methods — TCC/LCC not emitted
        self::assertNull($metrics->get('cohesion.tcc:App\EmptyClass'));
        self::assertNull($metrics->get('cohesion.lcc:App\EmptyClass'));
    }

    #[Test]
    public function itDoesNotEmitTccLccForSinglePublicMethod(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class SingleMethod
{
    private $value;

    public function getValue(): int
    {
        return $this->value;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Single public instance method — TCC/LCC not emitted (needs >= 2 methods)
        self::assertNull($metrics->get('cohesion.tcc:App\SingleMethod'));
        self::assertNull($metrics->get('cohesion.lcc:App\SingleMethod'));
    }

    #[Test]
    public function itReturnsPerfectTccLccForFullySharedProperty(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class CohesiveClass
{
    private $data;

    public function setData($value): void
    {
        $this->data = $value;
    }

    public function getData()
    {
        return $this->data;
    }

    public function processData()
    {
        return strtoupper($this->data);
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // All methods share $data property
        // TCC = LCC = 1.0
        self::assertSame(1.0, $metrics->get('cohesion.tcc:App\CohesiveClass'));
        self::assertSame(1.0, $metrics->get('cohesion.lcc:App\CohesiveClass'));
    }

    #[Test]
    public function itReturnsZeroTccLccWhenNoSharedProperties(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class GodClass
{
    private $users;
    private $orders;
    private $payments;

    public function findUser(): void
    {
        $this->users = [];
    }

    public function createOrder(): void
    {
        $this->orders = [];
    }

    public function processPayment(): void
    {
        $this->payments = [];
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // No methods share properties
        // TCC = LCC = 0.0
        self::assertSame(0.0, $metrics->get('cohesion.tcc:App\GodClass'));
        self::assertSame(0.0, $metrics->get('cohesion.lcc:App\GodClass'));
    }

    #[Test]
    public function itComputesLccViaTransitiveClosure(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class TransitiveExample
{
    private $a;
    private $b;

    public function method1()
    {
        return $this->a;
    }

    public function method2()
    {
        $this->a = 1;
        return $this->b;
    }

    public function method3()
    {
        return $this->b;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Direct: m1-m2 (via $a), m2-m3 (via $b)
        // TCC = 2/3 ≈ 0.667
        self::assertSame(0.667, $metrics->get('cohesion.tcc:App\TransitiveExample'));

        // Transitive: m1 reaches m3 via m2
        // LCC = 3/3 = 1.0
        self::assertSame(1.0, $metrics->get('cohesion.lcc:App\TransitiveExample'));
    }

    #[Test]
    public function itIgnoresPrivateMethodsInTccLcc(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithPrivateMethods
{
    private $shared;

    public function publicMethod1()
    {
        return $this->shared;
    }

    private function privateMethod()
    {
        return $this->shared;
    }

    public function publicMethod2()
    {
        return $this->shared;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Only public methods counted: publicMethod1, publicMethod2
        // Both share $shared
        // TCC = LCC = 1.0
        self::assertSame(1.0, $metrics->get('cohesion.tcc:App\WithPrivateMethods'));
        self::assertSame(1.0, $metrics->get('cohesion.lcc:App\WithPrivateMethods'));
    }

    #[Test]
    public function itIgnoresProtectedMethodsInTccLcc(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithProtectedMethods
{
    private $prop1;
    private $prop2;

    public function publicMethod1()
    {
        return $this->prop1;
    }

    protected function protectedMethod()
    {
        return $this->prop1;
    }

    public function publicMethod2()
    {
        return $this->prop2;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Only public methods counted: publicMethod1, publicMethod2
        // They use different properties
        // TCC = LCC = 0.0
        self::assertSame(0.0, $metrics->get('cohesion.tcc:App\WithProtectedMethods'));
        self::assertSame(0.0, $metrics->get('cohesion.lcc:App\WithProtectedMethods'));
    }

    #[Test]
    public function itIgnoresAbstractMethodsInTccLcc(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

abstract class AbstractClass
{
    private $shared;

    public function concreteMethod1()
    {
        return $this->shared;
    }

    abstract public function abstractMethod();

    public function concreteMethod2()
    {
        return $this->shared;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Only concrete public methods counted
        // Both share $shared
        // TCC = LCC = 1.0
        self::assertSame(1.0, $metrics->get('cohesion.tcc:App\AbstractClass'));
        self::assertSame(1.0, $metrics->get('cohesion.lcc:App\AbstractClass'));
    }

    #[Test]
    public function itSkipsInterfacesForTccLcc(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

interface MyInterface
{
    public function method1(): void;
    public function method2(): void;
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Interfaces are skipped entirely — cohesion metrics are not applicable
        self::assertNull($metrics->get('cohesion.tcc:App\MyInterface'));
        self::assertNull($metrics->get('cohesion.lcc:App\MyInterface'));
    }

    #[Test]
    public function itIgnoresAnonymousClassesInTccLcc(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Factory
{
    private $config;

    public function create(): object
    {
        $this->config = 1;
        return new class {
            private $inner;
            public function method1() { return $this->inner; }
            public function method2() { $this->inner = 1; }
        };
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Factory has 1 public instance method — TCC/LCC not emitted
        self::assertNull($metrics->get('cohesion.tcc:App\Factory'));
        self::assertNull($metrics->get('cohesion.lcc:App\Factory'));
        // Anonymous class should not appear
        self::assertNull($metrics->get('cohesion.tcc:'));
        self::assertNull($metrics->get('cohesion.lcc:'));
    }

    #[Test]
    public function itHandlesClassWithoutNamespace(): void
    {
        $code = <<<'PHP'
<?php

class GlobalClass
{
    private $data;

    public function method1() { return $this->data; }
    public function method2() { $this->data = 1; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Both methods share $data
        self::assertSame(1.0, $metrics->get('cohesion.tcc:GlobalClass'));
        self::assertSame(1.0, $metrics->get('cohesion.lcc:GlobalClass'));
    }

    #[Test]
    public function itTracksMultipleClassesIndependently(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class First
{
    private $a;
    public function method() { return $this->a; }
}

class Second
{
    private $x;
    private $y;
    public function methodX() { return $this->x; }
    public function methodY() { return $this->y; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // First: single method — TCC/LCC not emitted
        self::assertNull($metrics->get('cohesion.tcc:App\First'));
        self::assertNull($metrics->get('cohesion.lcc:App\First'));

        // Second: two methods, no shared properties = 0.0
        self::assertSame(0.0, $metrics->get('cohesion.tcc:App\Second'));
        self::assertSame(0.0, $metrics->get('cohesion.lcc:App\Second'));
    }

    #[Test]
    public function itClearsStateOnReset(): void
    {
        $code1 = <<<'PHP'
<?php

namespace App;

class First
{
    public function a(): void {}
}
PHP;

        $code2 = <<<'PHP'
<?php

namespace App;

class Second
{
    public function b(): void {}
}
PHP;

        // Collect first file
        $this->collectMetrics($code1);

        // Reset
        $this->collector->reset();

        // Collect second file
        $metrics = $this->collectMetrics($code2);

        // Should only contain metrics from second file (but Second has 1 method => not emitted)
        self::assertNull($metrics->get('cohesion.tcc:App\First'));
        self::assertNull($metrics->get('cohesion.lcc:App\First'));
        self::assertNull($metrics->get('cohesion.tcc:App\Second'));
        self::assertNull($metrics->get('cohesion.lcc:App\Second'));
    }

    #[Test]
    public function itReturnsCorrectMetricDefinitions(): void
    {
        self::assertSame([], $this->collector->getMetricDefinitions());
        $definitions = (new CohesionCompositionCollector())->getMetricDefinitions();

        self::assertCount(7, $definitions);

        // Check TCC definition
        $tccDef = $definitions[1];
        self::assertSame('cohesion.tcc', $tccDef->name);
        self::assertSame(SymbolLevel::Class_, $tccDef->collectedAt);

        $namespaceStrategies = $tccDef->getStrategiesForLevel(SymbolLevel::Namespace_);
        self::assertContains(AggregationStrategy::Average, $namespaceStrategies);
        self::assertContains(AggregationStrategy::Min, $namespaceStrategies);

        // Check LCC definition
        $lccDef = $definitions[2];
        self::assertSame('cohesion.lcc', $lccDef->name);
        self::assertSame(SymbolLevel::Class_, $lccDef->collectedAt);

        // Check pureMethodCount definition
        $pureDef = $definitions[3];
        self::assertSame('cohesion.pure-method-count', $pureDef->name);
        self::assertSame(SymbolLevel::Class_, $pureDef->collectedAt);
        self::assertSame([AggregationStrategy::Average], $pureDef->getStrategiesForLevel(SymbolLevel::Namespace_));
        self::assertSame([AggregationStrategy::Average], $pureDef->getStrategiesForLevel(SymbolLevel::Project));
    }

    #[Test]
    public function itIgnoresDynamicPropertyAccess(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class DynamicAccess
{
    private $static;

    public function method1()
    {
        return $this->static;
    }

    public function method2($prop)
    {
        return $this->$prop; // Dynamic access - should be ignored
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // method1 uses $static, method2 has dynamic access (ignored)
        // They don't share properties = TCC/LCC = 0.0
        self::assertSame(0.0, $metrics->get('cohesion.tcc:App\DynamicAccess'));
        self::assertSame(0.0, $metrics->get('cohesion.lcc:App\DynamicAccess'));
    }

    #[Test]
    public function itRoundsTccToThreeDecimals(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class RoundingTest
{
    private $a;
    private $b;

    public function m1() { return $this->a; }
    public function m2() { $this->a = 1; return $this->b; }
    public function m3() { return $this->b; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // TCC = 2/3 = 0.6666... should be rounded to 0.667
        self::assertSame(0.667, $metrics->get('cohesion.tcc:App\RoundingTest'));
    }

    #[Test]
    public function itHandlesRealWorldRectangleExample(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Rectangle
{
    private float $width;
    private float $height;

    public function getWidth(): float
    {
        return $this->width;
    }

    public function getHeight(): float
    {
        return $this->height;
    }

    public function getArea(): float
    {
        return $this->width * $this->height;
    }

    public function getPerimeter(): float
    {
        return 2 * ($this->width + $this->height);
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Most pairs share properties, but getWidth-getHeight don't
        // TCC ≈ 0.833
        self::assertSame(0.833, $metrics->get('cohesion.tcc:App\Rectangle'));
        // All reachable via transitive closure
        // LCC = 1.0
        self::assertSame(1.0, $metrics->get('cohesion.lcc:App\Rectangle'));
    }

    #[Test]
    public function itReturnsClassesWithComputedMetrics(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class TestClass
{
    private $prop;

    public function method1()
    {
        return $this->prop;
    }

    public function method2()
    {
        $this->prop = 1;
    }
}
PHP;

        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $parser->parse($code) ?? [];

        $this->collector->useDeclarationIndex(new FileDeclarationIndex());
        $traverser = new NodeTraverser();
        $traverser->addVisitor($this->collector->getVisitor());
        $traverser->traverse($ast);

        $classes = $this->collector->getClassesWithMetrics(\Qualimetrix\Core\Path\RelativePath::fromString('TestClass.php'));

        self::assertCount(1, $classes);
        $class = $classes[0];

        self::assertSame('App', $class->declarationPath->logical->namespace);
        self::assertSame('TestClass', $class->declarationPath->logical->type);
        $data = CohesionFactWire::tccFromRows($class->metrics->entries(TccLccCollector::FACTS));
        self::assertSame(1.0, $data->calculateTcc());
        self::assertSame(1.0, $data->calculateLcc());
        // Both methods access $prop → 0 pure methods
        foreach ($data->getMethods() as $method) {
            self::assertNotSame([], $data->getPropertiesAccessedBy($method));
        }
    }

    #[Test]
    public function itExcludesStaticMethodsFromTccLcc(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithStatic
{
    private $data;

    public function getData()
    {
        return $this->data;
    }

    public function setData($value): void
    {
        $this->data = $value;
    }

    public static function create(): self
    {
        return new self();
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Static method excluded from TCC/LCC — it can't access $this properties.
        // Only getData and setData counted, both share $data => TCC/LCC = 1.0
        self::assertSame(1.0, $metrics->get('cohesion.tcc:App\WithStatic'));
        self::assertSame(1.0, $metrics->get('cohesion.lcc:App\WithStatic'));
    }

    #[Test]
    public function itDoesNotEmitTccLccForAllStaticClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class AllStatic
{
    public static function a(): void {}
    public static function b(): void {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        // All methods are static => 0 public instance methods => TCC/LCC not emitted
        self::assertNull($metrics->get('cohesion.tcc:App\AllStatic'));
        self::assertNull($metrics->get('cohesion.lcc:App\AllStatic'));
    }

    #[Test]
    public function itDoesNotEmitTccLccForStaticUtilityClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class StringHelper
{
    public static function upper(string $s): string { return strtoupper($s); }
    public static function lower(string $s): string { return strtolower($s); }
    public static function trim(string $s): string { return trim($s); }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // All-static utility class: zero public instance methods => TCC/LCC not emitted.
        // Prevents misleading TCC=1.0 for classes like Illuminate\Support\Str.
        self::assertNull($metrics->get('cohesion.tcc:App\StringHelper'));
        self::assertNull($metrics->get('cohesion.lcc:App\StringHelper'));
    }

    #[Test]
    public function itDoesNotCorruptMethodTrackingWithAnonymousClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class OuterClass
{
    private $sharedProp;

    public function methodA(): object
    {
        $obj = new class {
            private $innerProp;
            public function innerMethod() { return $this->innerProp; }
        };

        // This access must be tracked for methodA, not lost
        return $this->sharedProp;
    }

    public function methodB()
    {
        return $this->sharedProp;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Both methodA and methodB access $sharedProp => connected => TCC/LCC = 1.0
        self::assertSame(1.0, $metrics->get('cohesion.tcc:App\OuterClass'));
        self::assertSame(1.0, $metrics->get('cohesion.lcc:App\OuterClass'));
    }

    #[Test]
    public function itExcludesConstructorFromTccLcc(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithConstructor
{
    private $a;
    private $b;

    public function __construct($a, $b)
    {
        $this->a = $a;
        $this->b = $b;
    }

    public function getA()
    {
        return $this->a;
    }

    public function getB()
    {
        return $this->b;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Per Bieman & Kang (1995): constructors are excluded because they
        // typically access all instance variables, creating artificial connections.
        // Without __construct: getA uses $a, getB uses $b — no shared properties.
        // TCC = 0/1 = 0.0, LCC = 0/1 = 0.0
        self::assertSame(0.0, $metrics->get('cohesion.tcc:App\WithConstructor'));
        self::assertSame(0.0, $metrics->get('cohesion.lcc:App\WithConstructor'));
    }

    #[Test]
    public function itExcludesDestructorFromTccLcc(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithDestructor
{
    private $resource;

    public function __destruct()
    {
        $this->resource = null;
    }

    public function getResource()
    {
        return $this->resource;
    }

    public function setResource($value): void
    {
        $this->resource = $value;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // __destruct is excluded. Only getResource and setResource counted.
        // Both share $resource => TCC/LCC = 1.0
        self::assertSame(1.0, $metrics->get('cohesion.tcc:App\WithDestructor'));
        self::assertSame(1.0, $metrics->get('cohesion.lcc:App\WithDestructor'));
    }

    #[Test]
    public function itPreventsConstructorFromInflatingTccLcc(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class InflationCheck
{
    private $x;
    private $y;
    private $z;

    public function __construct($x, $y, $z)
    {
        $this->x = $x;
        $this->y = $y;
        $this->z = $z;
    }

    public function methodX()
    {
        return $this->x;
    }

    public function methodY()
    {
        return $this->y;
    }

    public function methodZ()
    {
        return $this->z;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Without constructor exclusion, __construct would share properties
        // with all methods, giving TCC = 1.0 — a false picture of cohesion.
        // With exclusion: 3 methods, each using a different property => TCC = 0.0
        self::assertSame(0.0, $metrics->get('cohesion.tcc:App\InflationCheck'));
        self::assertSame(0.0, $metrics->get('cohesion.lcc:App\InflationCheck'));
    }

    #[Test]
    public function itDoesNotEmitTccLccForStatelessClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Stateless
{
    public function compute(int $a, int $b): int
    {
        return $a + $b;
    }

    public function format(string $value): string
    {
        return strtoupper($value);
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Class has 2 public instance methods but zero declared instance properties.
        // TCC is structurally undefined — there are no properties to share between methods.
        // Emitting TCC=0.0 would falsely suggest low cohesion.
        self::assertNull($metrics->get('cohesion.tcc:App\Stateless'));
        self::assertNull($metrics->get('cohesion.lcc:App\Stateless'));
    }

    #[Test]
    public function itDoesNotEmitTccLccForClassWithOnlyStaticProperties(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Registry
{
    private static array $instances = [];
    private static int $count = 0;

    public function register(string $key): void
    {
        self::$instances[$key] = true;
        ++self::$count;
    }

    public function has(string $key): bool
    {
        return isset(self::$instances[$key]);
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Class has 2 public instance methods but only static properties (no instance ones).
        // Instance property count is 0 — TCC structurally undefined, not emitted.
        self::assertNull($metrics->get('cohesion.tcc:App\Registry'));
        self::assertNull($metrics->get('cohesion.lcc:App\Registry'));
    }

    #[Test]
    public function itExcludesEnumsFromTccLcc(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

enum Status: string
{
    case Active = 'active';
    case Inactive = 'inactive';

    public function label(): string
    {
        return match($this) {
            self::Active => 'Active',
            self::Inactive => 'Inactive',
        };
    }

    public function isActive(): bool
    {
        return $this === self::Active;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Enums cannot have instance properties, so TCC is always 0.0 — misleading.
        // They should be excluded entirely, just like interfaces.
        self::assertNull($metrics->get('cohesion.tcc:App\Status'));
        self::assertNull($metrics->get('cohesion.lcc:App\Status'));
    }

    #[Test]
    public function itDoesNotTrackEnumMethods(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

enum Color
{
    case Red;
    case Green;
    case Blue;

    public function hex(): string
    {
        return match($this) {
            self::Red => '#ff0000',
            self::Green => '#00ff00',
            self::Blue => '#0000ff',
        };
    }
}

class Palette
{
    private $primary;

    public function getPrimary()
    {
        return $this->primary;
    }

    public function setPrimary($color): void
    {
        $this->primary = $color;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Enum should not produce metrics
        self::assertNull($metrics->get('cohesion.tcc:App\Color'));
        self::assertNull($metrics->get('cohesion.lcc:App\Color'));

        // Class after enum should still work correctly
        self::assertSame(1.0, $metrics->get('cohesion.tcc:App\Palette'));
        self::assertSame(1.0, $metrics->get('cohesion.lcc:App\Palette'));
    }

    #[Test]
    public function itDoesNotEmitTccLccWithOnlyLifecycleMethods(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class OnlyLifecycle
{
    private string $name;

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    public function __destruct()
    {
        $this->name = '';
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Both __construct and __destruct are excluded from TCC/LCC tracking.
        // 0 tracked methods => TCC/LCC not emitted
        self::assertNull($metrics->get('cohesion.tcc:App\OnlyLifecycle'));
        self::assertNull($metrics->get('cohesion.lcc:App\OnlyLifecycle'));
    }

    #[Test]
    public function itEmitsTccLccForClassWithPromotedConstructorProperties(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class OrderService
{
    public function __construct(
        private readonly RepositoryInterface $repo,
        private readonly LoggerInterface $log,
    ) {}

    public function create(): void
    {
        $this->repo->save();
    }

    public function findAll(): array
    {
        $this->log->info('finding all');
        return [];
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Promoted constructor properties count as instance properties.
        // Class has 2 public methods accessing separate promoted props => TCC = 0.0
        self::assertSame(0.0, $metrics->get('cohesion.tcc:App\OrderService'));
        self::assertSame(0.0, $metrics->get('cohesion.lcc:App\OrderService'));
    }

    #[Test]
    public function itDetectsCohesionViaPromotedSharedProperty(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class UserService
{
    public function __construct(
        private readonly Repository $repo,
    ) {}

    public function find(int $id): void
    {
        $this->repo->find($id);
    }

    public function save(object $entity): void
    {
        $this->repo->save($entity);
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Both methods access the same promoted property => TCC = 1.0
        self::assertSame(1.0, $metrics->get('cohesion.tcc:App\UserService'));
        self::assertSame(1.0, $metrics->get('cohesion.lcc:App\UserService'));
    }

    #[Test]
    public function itCountsAllPureMethods(): void
    {
        // Class with interface contract getters — all methods are "pure" (no property access)
        $code = <<<'PHP'
<?php

namespace App;

class DistanceRule
{
    private $threshold;

    public function getName(): string { return 'distance'; }
    public function getDescription(): string { return 'Distance from main sequence'; }
    public function getSeverity(): string { return 'warning'; }
    public function isEnabled(): bool { return true; }
    public function analyze(): array { return [$this->threshold]; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // 5 public methods, 4 access no properties → pureMethodCount = 4
        // (analyze accesses $this->threshold, so it's not pure)
        self::assertSame(4, $metrics->get('cohesion.pure-method-count:App\DistanceRule'));
    }

    #[Test]
    public function itReturnsZeroPureMethodCountWhenAllMethodsAccessProperties(): void
    {
        // All methods access properties → pureMethodCount = 0
        $code = <<<'PHP'
<?php

namespace App;

class Rectangle
{
    private float $width;
    private float $height;

    public function getWidth(): float { return $this->width; }
    public function getHeight(): float { return $this->height; }
    public function getArea(): float { return $this->width * $this->height; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(0, $metrics->get('cohesion.pure-method-count:App\Rectangle'));
    }

    #[Test]
    public function itSkipsPureMethodCountWhenTooFewMethods(): void
    {
        // Class with fewer than 2 public methods — TCC/LCC and pureMethodCount not emitted
        $code = <<<'PHP'
<?php

namespace App;

class SingleMethod
{
    private $x;

    public function doStuff(): void {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertNull($metrics->get('cohesion.pure-method-count:App\SingleMethod'));
    }

    #[Test]
    public function itDeliberatelyDoesNotProvideCallableMetrics(): void
    {
        self::assertNotContains(\Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableMetricsProviderInterface::class, class_implements($this->collector));
    }

    #[Test]
    public function itKeepsDistinctPropertySharingForSameFileDeclarations(): void
    {
        $this->collectMetrics(<<<'PHP'
<?php
namespace App;
class Twin {
    private int $a = 0;
    public function one(): int { return $this->a; }
    public function two(): int { return $this->a; }
}
if (false) {
    class Twin {
        private int $a = 0;
        private int $b = 0;
        public function one(): int { return $this->a; }
        public function two(): int { return $this->b; }
    }
}
PHP);

        $visitor = $this->collector->getVisitor();
        self::assertInstanceOf(TccLccVisitor::class, $visitor);
        $classes = array_values($visitor->getClassData());
        self::assertCount(2, $classes);
        self::assertSame([1.0, 0.0], array_map(static fn(TccLccClassData $class): float => $class->calculateTcc(), $classes));
    }

    #[Test]
    public function itReadsNullsafeAndLiteralDynamicPropertyAccessesAsOwnAccesses(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php
namespace App;
class Plain { private $x; private $y;
  public function a() { return $this->y; } public function b() { $this->x; } public function c() { $this->x; } }
class Nullsafe { private $x; private $y;
  public function a() { return $this->y; } public function b() { $this?->x; } public function c() { $this?->x; } }
class Dynamic { private $x; private $y;
  public function a() { return $this->y; } public function b() { $this->{'x'}; } public function c() { $this->{'x'}; } }
PHP);

        self::assertEqualsWithDelta(0.333, $metrics->get('cohesion.tcc:App\Plain'), 0.001);
        self::assertSame($metrics->get('cohesion.tcc:App\Plain'), $metrics->get('cohesion.tcc:App\Nullsafe'));
        self::assertSame($metrics->get('cohesion.tcc:App\Plain'), $metrics->get('cohesion.tcc:App\Dynamic'));
    }

    #[Test]
    public function itTreatsAConstructorAndDestructorAsSuchWhateverTheirLetterCase(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php
namespace App;
class Shouting { public function __CONSTRUCT(private int $y = 0) {} public function a() { return 1; } public function b() { return 2; } public function __DESTRUCT() { $this->y; } }
PHP);

        self::assertSame(2, $metrics->get('cohesion.pure-method-count:App\Shouting'));
        self::assertSame(0.0, $metrics->get('cohesion.tcc:App\Shouting'));
    }

    private function collectMetrics(string $code): MetricBag
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $parser->parse($code) ?? [];

        $traverser = new NodeTraverser();
        $traverser->addVisitor($this->collector->getVisitor());
        $traverser->traverse($ast);

        self::assertSame([], $this->collector->collect(new SplFileInfo(__FILE__), $ast)->all());
        $visitor = $this->collector->getVisitor();
        self::assertInstanceOf(TccLccVisitor::class, $visitor);
        $metrics = new MetricBag();
        foreach ($visitor->getClassData() as $classData) {
            $wire = new MetricBag();
            foreach (CohesionFactWire::tccRows($classData) as $row) {
                $wire = $wire->withEntry(TccLccCollector::FACTS, $row);
            }
            $wire = unserialize(serialize($wire));
            self::assertInstanceOf(MetricBag::class, $wire);
            $data = CohesionFactWire::tccFromRows($wire->entries(TccLccCollector::FACTS));
            if (\count($data->getMethods()) < 2 || $data->getPropertyCount() === 0) {
                continue;
            }
            $name = $data->namespace !== null && $data->namespace !== '' ? $data->namespace . '\\' . $data->className : $data->className;
            $metrics = $metrics
                ->with('cohesion.tcc:' . $name, round($data->calculateTcc(), 3))
                ->with('cohesion.lcc:' . $name, round($data->calculateLcc(), 3));
            $pure = 0;
            foreach ($data->getMethods() as $method) {
                if ($data->getPropertiesAccessedBy($method) === []) {
                    ++$pure;
                }
            }
            $metrics = $metrics->with('cohesion.pure-method-count:' . $name, $pure);
        }

        return $metrics;
    }
}
