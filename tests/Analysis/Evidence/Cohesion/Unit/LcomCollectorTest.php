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
use Qualimetrix\Analysis\Evidence\Cohesion\Contract\LcomCollectionConfiguration;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomClassData;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomCollector;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Symbol\SymbolLevel;
use SplFileInfo;

#[CoversClass(LcomCollector::class)]
#[CoversClass(LcomVisitor::class)]
#[CoversClass(LcomClassData::class)]
final class LcomCollectorTest extends TestCase
{
    private LcomCollector $collector;

    private LcomCollectionConfiguration $configuration;

    protected function setUp(): void
    {
        $this->collector = new LcomCollector();
        $this->configuration = LcomCollectionConfiguration::defaults();
    }

    #[Test]
    public function itGetsName(): void
    {
        self::assertSame('lcom', $this->collector->getName());
    }

    #[Test]
    public function itProvides(): void
    {
        $provides = $this->collector->provides();

        self::assertSame([LcomCollector::FACTS], $provides);
    }

    #[Test]
    public function itOmitsLcomForEmptyClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class EmptyClass
{
}
PHP;

        $metrics = $this->collectMetrics($code);

        // An empty graph has no LCOM value.
        self::assertNull($metrics->get('cohesion.lcom:App\EmptyClass'));
    }

    #[Test]
    public function itReturnsOneLcomForClassWithSingleMethod(): void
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

        // Single method = LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\SingleMethod'));
    }

    #[Test]
    public function itReturnsOneLcomForPerfectlyCohesiveClass(): void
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

        // All methods share $data property = LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\CohesiveClass'));
    }

    #[Test]
    public function itReturnsTwoLcomForTwoDisconnectedGroups(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class DisconnectedClass
{
    private $property1;
    private $property2;

    public function method1a(): void
    {
        $this->property1 = 1;
    }

    public function method1b()
    {
        return $this->property1;
    }

    public function method2a(): void
    {
        $this->property2 = 2;
    }

    public function method2b()
    {
        return $this->property2;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Two groups: (method1a, method1b) and (method2a, method2b) = LCOM 2
        self::assertSame(2, $metrics->get('cohesion.lcom:App\DisconnectedClass'));
    }

    #[Test]
    public function itReturnsHighLcomForCompletelyDisconnectedMethods(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class NoSharedProperties
{
    private $a;
    private $b;
    private $c;

    public function methodA()
    {
        return $this->a;
    }

    public function methodB()
    {
        return $this->b;
    }

    public function methodC()
    {
        return $this->c;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Each method uses different property = LCOM 3
        self::assertSame(3, $metrics->get('cohesion.lcom:App\NoSharedProperties'));
    }

    #[Test]
    public function itCalculatesLcomForMethodsWithNoPropertyAccess(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class StatelessClass
{
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }

    public function multiply(int $a, int $b): int
    {
        return $a * $b;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Methods don't access any properties - each is its own component = LCOM 2
        self::assertSame(2, $metrics->get('cohesion.lcom:App\StatelessClass'));
    }

    #[Test]
    public function itReturnsOneLcomForPartiallyConnectedGraph(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class PartiallyConnected
{
    private $shared;
    private $unique;

    public function method1()
    {
        return $this->shared;
    }

    public function method2()
    {
        $this->shared = 1;
        return $this->unique;
    }

    public function method3()
    {
        return $this->unique;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // method1 -- method2 (share $shared)
        // method2 -- method3 (share $unique)
        // All connected = LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\PartiallyConnected'));
    }

    #[Test]
    public function itIgnoresInterface(): void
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

        // Interfaces are ignored - LCOM is not meaningful for interfaces (no properties, no implementations)
        self::assertNull($metrics->get('cohesion.lcom:App\MyInterface'));
    }

    #[Test]
    public function itCapturesTraitFacts(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

trait MyTrait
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
}
PHP;

        $this->collectMetrics($code);

        $visitor = $this->collector->getVisitor();
        self::assertInstanceOf(LcomVisitor::class, $visitor);
        $traits = array_values($visitor->getClassData());
        self::assertCount(1, $traits);
        self::assertSame('MyTrait', $traits[0]->className);
        self::assertContains('setData', $traits[0]->getMethods());
        self::assertContains('getData', $traits[0]->getMethods());
    }

    #[Test]
    public function itIgnoresAnonymousClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Factory
{
    private $config;

    public function create(): object
    {
        $this->config;
        return new class {
            private $inner;
            public function method1() { return $this->inner; }
            public function method2() { $this->inner = 1; }
        };
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Factory has 1 method = LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\Factory'));
        // Anonymous class should not appear
        self::assertNull($metrics->get('cohesion.lcom:'));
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

        // Both methods share $data = LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:GlobalClass'));
    }

    #[Test]
    public function itCalculatesLcomForMultipleClasses(): void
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

        self::assertSame(1, $metrics->get('cohesion.lcom:App\First'));
        self::assertSame(2, $metrics->get('cohesion.lcom:App\Second'));
    }

    #[Test]
    public function itResetsState(): void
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

        // Should only contain metrics from second file
        self::assertNull($metrics->get('cohesion.lcom:App\First'));
        self::assertSame(1, $metrics->get('cohesion.lcom:App\Second'));
    }

    #[Test]
    public function itGetsMetricDefinitions(): void
    {
        self::assertSame([], $this->collector->getMetricDefinitions());
        $definitions = (new CohesionCompositionCollector())->getMetricDefinitions();

        self::assertCount(7, $definitions);

        $def = $definitions[0];
        self::assertSame('cohesion.lcom', $def->name);
        self::assertSame(SymbolLevel::Class_, $def->collectedAt);

        $namespaceStrategies = $def->getStrategiesForLevel(SymbolLevel::Namespace_);
        self::assertContains(AggregationStrategy::Average, $namespaceStrategies);
        self::assertContains(AggregationStrategy::Max, $namespaceStrategies);
        self::assertContains(AggregationStrategy::Percentile95, $namespaceStrategies);

        $projectStrategies = $def->getStrategiesForLevel(SymbolLevel::Project);
        self::assertContains(AggregationStrategy::Average, $projectStrategies);
        self::assertContains(AggregationStrategy::Max, $projectStrategies);
        self::assertContains(AggregationStrategy::Percentile95, $projectStrategies);
    }

    #[Test]
    public function itCalculatesHighLcomForGodClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class GodClass
{
    private $db;
    private $cache;
    private $logger;
    private $mailer;
    private $validator;

    public function findUser() { return $this->db; }
    public function saveUser() { $this->db = 1; }

    public function cacheGet() { return $this->cache; }
    public function cacheSet() { $this->cache = 1; }

    public function log() { $this->logger = 1; }
    public function getLog() { return $this->logger; }

    public function sendEmail() { $this->mailer = 1; }

    public function validate() { return $this->validator; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // 4-5 groups depending on connections
        // db: findUser, saveUser
        // cache: cacheGet, cacheSet
        // logger: log, getLog
        // mailer: sendEmail
        // validator: validate
        self::assertSame(5, $metrics->get('cohesion.lcom:App\GodClass'));
    }

    #[Test]
    public function itConnectsMethodsViaMethodCalls(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class MethodCallCohesion
{
    public function doWork(): void
    {
        $this->helper();
    }

    public function doOtherWork(): void
    {
        $this->helper();
    }

    private function helper(): void
    {
        // shared helper with no property access
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // doWork -> helper, doOtherWork -> helper => all connected via helper = LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\MethodCallCohesion'));
    }

    #[Test]
    public function itConnectsAllMethodsViaCallChain(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class MethodCallChain
{
    public function a(): void
    {
        $this->b();
    }

    public function b(): void
    {
        $this->c();
    }

    public function c(): void
    {
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // a -> b -> c => all in one component = LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\MethodCallChain'));
    }

    #[Test]
    public function itConnectsMethodsViaCallWithoutSharedProperties(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class DirectMethodCall
{
    public function caller(): void
    {
        $this->callee();
    }

    public function callee(): void
    {
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // caller calls callee => connected = LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\DirectMethodCall'));
    }

    #[Test]
    public function itExcludesStaticMethodsFromLcom(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithStaticMethod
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

        // Static method excluded; getData and setData share $data = LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\WithStaticMethod'));
    }

    #[Test]
    public function itDoesNotCreateEdgesForSelfAndStaticCalls(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class StaticCallClass
{
    private $a;
    private $b;

    public function methodA(): void
    {
        $this->a = 1;
        self::staticHelper();
    }

    public function methodB(): void
    {
        $this->b = 1;
        static::anotherStaticHelper();
    }

    public static function staticHelper(): void
    {
    }

    public static function anotherStaticHelper(): void
    {
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // methodA uses $a, methodB uses $b, self::/static:: do not create edges
        // Static methods excluded from graph, methodA and methodB disconnected = LCOM 2
        self::assertSame(2, $metrics->get('cohesion.lcom:App\StaticCallClass'));
    }

    #[Test]
    public function itConnectsAsciiFoldedInstanceCallsThroughThisSelfAndStatic(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php
namespace App;
class ViaThis
{
    public function first(): void { $this->SeCoNd(); }
    private function second(): int { return $this->value; }
}
class ViaStaticSyntax
{
    private $a;
    private $b;
    public function first(): void { $this->a = 1; self::HELPER(); }
    public function second(): void { $this->b = 1; static::helper(); }
    private function helper(): int { return 42; }
}
PHP);

        self::assertSame(1, $metrics->get('cohesion.lcom:App\ViaThis'));
        self::assertSame(1, $metrics->get('cohesion.lcom:App\ViaStaticSyntax'));
    }

    #[Test]
    public function itOmitsLcomWhenOnlyStaticMethods(): void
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

        // All methods are static, so the LCOM graph has no vertices.
        self::assertNull($metrics->get('cohesion.lcom:App\AllStatic'));
    }

    #[Test]
    public function itExcludesAbstractMethodsFromLcom(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

abstract class AbstractClass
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

    abstract public function process(): void;
    abstract public function validate(): bool;
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Abstract methods have no body and no property access — they should NOT
        // be added to the LCOM graph. Only getData and setData counted, both share $data => LCOM 1.
        // Without fix: abstract methods would be disconnected nodes => LCOM 3.
        self::assertSame(1, $metrics->get('cohesion.lcom:App\AbstractClass'));
    }

    #[Test]
    public function itIgnoresEnum(): void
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

        // Enums cannot have instance properties, so LCOM (method-property cohesion)
        // is meaningless for them. They should be completely ignored.
        self::assertNull($metrics->get('cohesion.lcom:App\Status'));
    }

    #[Test]
    public function itDoesNotProduceLcomMetricsForEnum(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class RealClass
{
    private $data;
    public function method() { return $this->data; }
}

enum Color
{
    case Red;
    case Blue;

    public function label(): string
    {
        return $this->name;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Class metrics should be present
        self::assertSame(1, $metrics->get('cohesion.lcom:App\RealClass'));
        // Enum should not produce LCOM metrics
        self::assertNull($metrics->get('cohesion.lcom:App\Color'));
    }

    #[Test]
    public function itReturnsOneLcomForNullObjectPattern(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class NullLogger
{
    public function log(string $message): void {}
    public function warning(string $message): void {}
    public function error(string $message): void {}
    public function debug(string $message): void {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        // All methods have empty bodies (trivial) => LCOM 1, not 4
        self::assertSame(1, $metrics->get('cohesion.lcom:App\NullLogger'));
    }

    #[Test]
    public function itReturnsOneLcomForTrivialReturnMethods(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class NullCache
{
    public function get(string $key): ?string { return null; }
    public function has(string $key): bool { return false; }
    public function set(string $key, string $value): void {}
    public function delete(string $key): bool { return true; }
    public function getMultiple(array $keys): array { return []; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // All methods are trivial (return null/scalar/constant/empty array or empty body)
        self::assertSame(1, $metrics->get('cohesion.lcom:App\NullCache'));
    }

    #[Test]
    public function itCalculatesLcomForClassWithMixedTrivialAndNonTrivialMethods(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Service
{
    private int $count = 0;

    public function increment(): void { $this->count++; }
    public function reset(): void {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        // One non-trivial method exists => normal LCOM calculation
        // increment uses $count, reset is empty but class is not all-trivial
        // increment and reset are disconnected => LCOM 2
        self::assertSame(2, $metrics->get('cohesion.lcom:App\Service'));
    }

    #[Test]
    public function itTreatsNonEmptyArrayOfConstantsReturnAsTrivialAndStateless(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Config
{
    public function getDefaults(): array { return ['debug' => false]; }
    public function getTypes(): array { return ['string', 'int']; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Both methods return arrays of constants — they are stateless constants,
        // merged into one virtual node => LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\Config'));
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
        // They don't share properties = LCOM 2
        self::assertSame(2, $metrics->get('cohesion.lcom:App\DynamicAccess'));
    }

    #[Test]
    public function itDoesNotCorruptMethodTrackingForAnonymousClass(): void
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

        // Both methodA and methodB access $sharedProp => connected => LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\OuterClass'));
    }

    // ──────────────────────────────────────────────────────────────────
    // Stateless method grouping tests
    // ──────────────────────────────────────────────────────────────────

    #[Test]
    public function itReducesLcomByGroupingStatelessMethods(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Rule
{
    private $config;

    public function getName(): string { return 'foo'; }
    public function getDescription(): string { return 'bar'; }
    public function analyze(): void { $this->config; }
    public function validate(): void { $this->config; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // getName and getDescription are stateless constants => merged into 1 virtual node
        // analyze and validate share $config => 1 component
        // Virtual node not connected to stateful group => LCOM 2
        // Without grouping: LCOM would be 4 (getName, getDescription each separate + analyze/validate)
        // Was 4, now 2
        self::assertSame(2, $metrics->get('cohesion.lcom:App\Rule'));
    }

    #[Test]
    public function itReturnsOneLcomWhenAllMethodsAreStateless(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class MetadataOnly
{
    public function getName(): string { return 'test'; }
    public function getDescription(): string { return 'desc'; }
    public function priority(): int { return 1; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // All methods are stateless constants => merged into 1 virtual node => LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\MetadataOnly'));
    }

    #[Test]
    public function itKeepsStandardLcomCalculationWhenNoStatelessMethods(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class AllStateful
{
    private $a;
    private $b;

    public function methodA(): void { $this->a = 1; }
    public function methodB(): void { $this->b = 1; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // No stateless methods — standard LCOM calculation: 2 disconnected groups
        self::assertSame(2, $metrics->get('cohesion.lcom:App\AllStateful'));
    }

    #[Test]
    public function itDoesNotTreatGetterAccessingPropertyAsStateless(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithGetter
{
    private $name;
    private $other;

    public function getName(): string { return $this->name; }
    public function getOther(): string { return $this->other; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Both methods access properties => NOT stateless => LCOM 2
        self::assertSame(2, $metrics->get('cohesion.lcom:App\WithGetter'));
    }

    #[Test]
    public function itDoesNotTreatMethodCallingInstanceMethodAsStateless(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithDelegation
{
    private $data;

    public function process(): string { return $this->format(); }
    public function format(): string { return $this->data; }
    public function getName(): string { return 'test'; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // process calls $this->format() => NOT stateless (has method call)
        // format accesses $data => NOT stateless
        // getName returns constant => stateless
        // process->format share edge, both connected with data => 1 component
        // getName merged into virtual stateless node => separate component
        // LCOM = 2 (stateful group + stateless virtual)
        self::assertSame(2, $metrics->get('cohesion.lcom:App\WithDelegation'));
    }

    #[Test]
    public function itDoesNotMakeMethodStatefulDueToStaticCalls(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithStaticCall
{
    public function getName(): string
    {
        return 'test';
    }

    public function getLabel(): string
    {
        return self::DEFAULT_LABEL;
    }

    private const DEFAULT_LABEL = 'default';

    public static function factory(): self
    {
        return new self();
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // getName: returns scalar => stateless
        // getLabel: returns self::X => stateless
        // factory: static => excluded from graph
        // Both stateless merged into 1 virtual node => LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\WithStaticCall'));
    }

    #[Test]
    public function itCalculatesThreeLcomForOneStatelessAndTwoDisconnectedStatefulGroups(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class ThreeGroups
{
    private $db;
    private $cache;

    public function getName(): string { return 'service'; }
    public function query(): void { $this->db = 1; }
    public function cache(): void { $this->cache = 1; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // getName is stateless => virtual node (1)
        // query uses $db (1), cache uses $cache (1) => 2 disconnected stateful
        // Total: 3 components
        self::assertSame(3, $metrics->get('cohesion.lcom:App\ThreeGroups'));
    }

    #[Test]
    public function itConnectsStatefulMethodCallingStatelessToVirtualNode(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithStatelessCall
{
    private $data;

    public function getName(): string { return 'test'; }
    public function getDescription(): string { return 'desc'; }

    public function process(): void
    {
        $name = $this->getName();
        $this->data = $name;
    }

    public function read(): void
    {
        $this->data;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Called getName keeps its own vertex; uncalled getDescription is the virtual vertex.
        self::assertSame(2, $metrics->get('cohesion.lcom:App\WithStatelessCall'));
    }

    #[Test]
    public function itTreatsReturnSelfConstantAsStateless(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithConstants
{
    public const NAME = 'test';
    public const TYPE = 'service';

    public function getName(): string { return self::NAME; }
    public function getType(): string { return static::TYPE; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Both methods return class constants => stateless, merged => LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\WithConstants'));
    }

    #[Test]
    public function itTreatsReturnArrayOfConstantsAsStateless(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithConstantArray
{
    public function getOptions(): array
    {
        return [self::KEY => 'value', 'other' => true];
    }

    public function getDefaults(): array
    {
        return ['a', 'b', 'c'];
    }

    private const KEY = 'key';
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Both methods return arrays of constants => stateless, merged => LCOM 1
        self::assertSame(1, $metrics->get('cohesion.lcom:App\WithConstantArray'));
    }

    #[Test]
    public function itTreatsReturnForeignClassConstantAsStateless(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class OtherClass
{
    public const TYPE = 'service';
}

class WithForeignConstant
{
    public const NAME = 'test';

    public function getName(): string { return self::NAME; }
    public function getType(): string { return OtherClass::TYPE; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Regression: a foreign class constant (OtherClass::TYPE) reads no instance
        // state just like self::NAME, so getType() must merge into the same stateless
        // virtual node as getName() instead of standing as its own isolated component.
        self::assertSame(1, $metrics->get('cohesion.lcom:App\WithForeignConstant'));
    }

    #[Test]
    public function itDoesNotTreatDynamicConstantNameAsStateless(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithDynamicConstantName
{
    public const NAME = 'value';

    private string $prop = 'NAME';

    public function getViaDynamicName(): string { return self::{$this->prop}; }

    public function getName(): string { return 'test'; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Regression: self::{$this->prop} (PHP 8.3+ dynamic constant name) reads
        // $this->prop through the NAME operand, not just the class operand that
        // isConstantExpression() checks — so it must NOT merge into the same
        // stateless virtual node as getName(). Two components => LCOM 2.
        self::assertSame(2, $metrics->get('cohesion.lcom:App\WithDynamicConstantName'));
    }

    #[Test]
    public function itDoesNotTreatMethodAccessingPropertyViaCallAsStateless(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithPropertyViaCall
{
    private $config;

    public function getValue(): string
    {
        return $this->config->get('key');
    }

    public function getName(): string { return 'test'; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // getValue accesses $this->config (property access) => NOT stateless
        // getName returns constant => stateless => virtual node
        // Two components => LCOM 2
        self::assertSame(2, $metrics->get('cohesion.lcom:App\WithPropertyViaCall'));
    }

    #[Test]
    public function itMergesStatelessMethodCallingAnotherStatelessInternally(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class StatelessCalling
{
    private $data;

    public function getLabel(): string { return 'label'; }
    public function getFullLabel(): string { return 'full-label'; }
    public function process(): void { $this->data = 1; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // getLabel and getFullLabel: both stateless => merged into virtual
        // process: accesses $data => separate
        // LCOM = 2 (virtual + process)
        self::assertSame(2, $metrics->get('cohesion.lcom:App\StatelessCalling'));
    }

    #[Test]
    public function itGroupsUncalledStatelessMethodsWithoutTrivialExemption(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class AllTrivial
{
    public function a(): void {}
    public function b(): void { return; }
    public function c(): ?string { return null; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // The graph has one virtual vertex for uncalled stateless methods.
        self::assertSame(1, $metrics->get('cohesion.lcom:App\AllTrivial'));
    }

    #[Test]
    public function itDoesNotTreatMatchReturningDifferentConstantsAsStateless(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithMatch
{
    private $type;

    public function getLabel(): string
    {
        return match($this->type) {
            'a' => 'Alpha',
            'b' => 'Beta',
            default => 'Unknown',
        };
    }

    public function getName(): string { return 'test'; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // getLabel: accesses $this->type => NOT stateless (has property access)
        // getName: returns constant => stateless
        // LCOM = 2
        self::assertSame(2, $metrics->get('cohesion.lcom:App\WithMatch'));
    }

    #[Test]
    public function itRespectsExcludeMethodsFromConfig(): void
    {
        $this->configuration = new LcomCollectionConfiguration(['GETNAME']);

        $code = <<<'PHP'
<?php

namespace App;

class Service
{
    private $data;

    public function doWork(): void
    {
        $this->data = 1;
    }

    public function getName(): string
    {
        return 'service';
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // With getName excluded: only doWork remains => LCOM 1
        // Without exclusion: doWork uses $data (1 component), getName is stateless (virtual node) => LCOM 2
        self::assertSame(1, $metrics->get('cohesion.lcom:App\Service'));
    }

    #[Test]
    public function itExcludesConstructorWithExplicitPropertyAssignmentFromLcom(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class ShapeD
{
    private array $mapA = [];
    private array $mapB = [];

    public function __construct(array $mapA = [], array $mapB = [])
    {
        $this->mapA = $mapA;
        $this->mapB = $mapB;
    }

    public function readsA(string $k): int { return $this->mapA[$k] ?? 0; }
    public function connector(string $k): int { return ($this->mapA[$k] ?? 0) + ($this->mapB[$k] ?? 0); }
    public function readsB(string $k): int { return $this->mapB[$k] ?? 0; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // connector shares both properties with readsA and readsB => one component.
        // The constructor is excluded from the graph, so it cannot add a second one.
        self::assertSame(1, $metrics->get('cohesion.lcom:App\ShapeD'));
    }

    #[Test]
    public function itExcludesPromotedConstructorFromLcom(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class ShapeE
{
    public function __construct(private array $mapA = [], private array $mapB = []) {}

    public function readsA(string $k): int { return $this->mapA[$k] ?? 0; }
    public function connector(string $k): int { return ($this->mapA[$k] ?? 0) + ($this->mapB[$k] ?? 0); }
    public function readsB(string $k): int { return $this->mapB[$k] ?? 0; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Regression: a promoted-property constructor never emits a PropertyFetch
        // node, so before the fix it landed in the graph as an isolated vertex
        // and inflated LCOM to 2, even though connector ties the other three
        // methods into one component just like in ShapeD above.
        self::assertSame(1, $metrics->get('cohesion.lcom:App\ShapeE'));
    }

    #[Test]
    public function itExcludesDestructorFromLcom(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class WithDestructor
{
    private $handle;
    private $log;

    public function __construct(private readonly string $path) {}

    public function __destruct()
    {
        $this->log = 'closed';
    }

    public function open(): void { $this->handle = fopen($this->path, 'r'); }
    public function read(): mixed { return $this->handle; }
}
PHP;

        $metrics = $this->collectMetrics($code);

        // __destruct touches only $log, a property no other method shares.
        // If it were not excluded from the graph, it would land as its own
        // isolated component (LCOM 2: {open, read} + {__destruct}).
        self::assertSame(1, $metrics->get('cohesion.lcom:App\WithDestructor'));
    }

    #[Test]
    public function itDropsValidatorsOnlyTheConstructorCallsFromLcom(): void
    {
        $metrics = $this->collectMetrics(self::constructorValidators(''));

        // v1..v4 touch no property and are reached only from the constructor:
        // they leave the graph with it, instead of forming four components.
        self::assertSame(1, $metrics->get('cohesion.lcom:App\C'));
    }

    #[Test]
    public function itKeepsAConstructorValidatorThatAnotherMethodAlsoCalls(): void
    {
        $metrics = $this->collectMetrics(self::constructorValidators('public function revalidate(array $c): void { $this->v1($c); }'));

        // v1 stays through revalidate(), which shares no property: {x, y, z} + {revalidate, v1}.
        self::assertSame(2, $metrics->get('cohesion.lcom:App\C'));
    }

    private static function constructorValidators(string $extraMethod): string
    {
        return <<<PHP
<?php
namespace App;

final class C
{
    private array \$a;
    private array \$b;

    public function __construct(array \$cfg)
    {
        \$this->v1(\$cfg); \$this->v2(\$cfg); \$this->v3(\$cfg); \$this->v4(\$cfg);
        \$this->a = \$cfg['a'];
        \$this->b = \$cfg['b'];
    }

    private function v1(array \$c): void { if (!isset(\$c['a'])) { throw new \\RuntimeException('a'); } }
    private function v2(array \$c): void { if (!isset(\$c['b'])) { throw new \\RuntimeException('b'); } }
    private function v3(array \$c): void { if (!isset(\$c['c'])) { throw new \\RuntimeException('c'); } }
    private function v4(array \$c): void { if (!isset(\$c['d'])) { throw new \\RuntimeException('d'); } }

    public function x(): array { return \$this->a; }
    public function y(): array { return \$this->b; }
    public function z(): int { return \\count(\$this->a) + \\count(\$this->b); }
    {$extraMethod}
}
PHP;
    }

    #[Test]
    public function itDeliberatelyDoesNotProvideCallableMetrics(): void
    {
        self::assertNotContains(\Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableMetricsProviderInterface::class, class_implements($this->collector));
    }

    #[Test]
    public function itKeepsDistinctCohesionGraphsForSameFileDeclarations(): void
    {
        $this->collectMetrics(<<<'PHP'
<?php
namespace App;
class Twin {
    private int $a = 0;
    public function one(): void { $this->a++; }
}
if (false) {
    class Twin {
        private int $a = 0;
        private int $b = 0;
        public function one(): void { $this->a++; }
        public function two(): void { $this->b++; }
    }
}
PHP);

        $visitor = $this->collector->getVisitor();
        self::assertInstanceOf(LcomVisitor::class, $visitor);
        $classes = array_values($visitor->getClassData());
        self::assertCount(2, $classes);
        self::assertSame([1, 2], array_map(static fn(LcomClassData $class): int => $class->calculateLcom([], 0), $classes));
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

        self::assertSame(2, $metrics->get('cohesion.lcom:App\Plain'));
        self::assertSame(2, $metrics->get('cohesion.lcom:App\Nullsafe'));
        self::assertSame(2, $metrics->get('cohesion.lcom:App\Dynamic'));
    }

    private function collectMetrics(string $code): MetricBag
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $traverser->addVisitor($this->collector->getVisitor());
        $traverser->traverse($ast);

        self::assertSame([], $this->collector->collect(new SplFileInfo(__FILE__), $ast)->all());
        $visitor = $this->collector->getVisitor();
        self::assertInstanceOf(LcomVisitor::class, $visitor);
        $metrics = new MetricBag();
        foreach ($visitor->getClassData() as $classData) {
            $wire = (new MetricBag());
            foreach (CohesionFactWire::lcomRows($classData) as $row) {
                $wire = $wire->withEntry(LcomCollector::FACTS, $row);
            }
            $wire = unserialize(serialize($wire));
            self::assertInstanceOf(MetricBag::class, $wire);
            $data = CohesionFactWire::lcomFromRows($wire->entries(LcomCollector::FACTS));
            $name = $data->namespace !== null && $data->namespace !== '' ? $data->namespace . '\\' . $data->className : $data->className;
            if ($data->lcomMethodCount($this->configuration->excludedMethods, 0) > 0) {
                $metrics = $metrics->with('cohesion.lcom:' . $name, $data->calculateLcom($this->configuration->excludedMethods, 0));
            }
        }

        return $metrics;
    }
}
