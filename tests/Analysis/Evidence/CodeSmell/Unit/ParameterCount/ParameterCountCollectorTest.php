<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Unit\ParameterCount;

use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CodeSmell\ParameterCount\ParameterCountCollector;
use Qualimetrix\Analysis\Evidence\CodeSmell\ParameterCount\ParameterCountVisitor;
use Qualimetrix\Analysis\Evidence\CodeSmell\ParameterCount\ValueObjectClassification;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Run\Collection\FileProcessor;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolLevel;
use SplFileInfo;

/**
 * One half of the isVoConstructor story: detection, and the flag reaching the
 * per-method MetricBag. The threshold branch that reads the flag is asserted in
 * LongParameterListRuleTest against a hand-built bag, and the seam between the
 * two - real collector output driving the real rule - in
 * LongParameterListVoPropagationTest. Deleting a case here without reading those
 * leaves the omission direction, which no case there covers, unguarded.
 */
#[CoversClass(ParameterCountCollector::class)]
#[CoversClass(ParameterCountVisitor::class)]
#[CoversClass(ValueObjectClassification::class)]
final class ParameterCountCollectorTest extends TestCase
{
    private ParameterCountCollector $collector;

    protected function setUp(): void
    {
        $this->collector = new ParameterCountCollector();
    }

    #[Test]
    public function itReturnsCollectorName(): void
    {
        self::assertSame('parameter-count', $this->collector->getName());
    }

    #[Test]
    public function itProvidesExpectedMetricKeys(): void
    {
        self::assertSame(['code-smell.parameter-count', 'code-smell.is-vo-constructor', 'code-smell.is-injection-constructor'], $this->collector->provides());
    }

    #[Test]
    public function itCountsZeroForMethodWithNoParameters(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Service;

class Calculator
{
    public function reset(): void
    {
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(0, $metrics->get('code-smell.parameter-count:App\Service\Calculator::reset'));
    }

    #[Test]
    public function itCountsThreeForMethodWithThreeParameters(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Service;

class Calculator
{
    public function add(int $a, int $b, int $c): int
    {
        return $a + $b + $c;
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(3, $metrics->get('code-smell.parameter-count:App\Service\Calculator::add'));
    }

    #[Test]
    public function itCountsPromotedPropertiesAsParameters(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Service;

class UserService
{
    public function __construct(
        private readonly string $name,
        private readonly int $age,
        private readonly string $email,
        private readonly bool $active,
    ) {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(4, $metrics->get('code-smell.parameter-count:App\Service\UserService::__construct'));
    }

    #[Test]
    public function itCountsParametersForGlobalFunction(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Utils;

function formatName(string $first, string $last): string
{
    return $first . ' ' . $last;
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(2, $metrics->get('code-smell.parameter-count:App\Utils\formatName'));
    }

    #[Test]
    public function itCountsVariadicParameterAsOne(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Logger
{
    public function log(string $message, mixed ...$context): void
    {
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(2, $metrics->get('code-smell.parameter-count:App\Logger::log'));
    }

    #[Test]
    public function itCountsParametersWithDefaultValues(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Config
{
    public function setup(string $name = 'default', int $timeout = 30, bool $debug = false): void
    {
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(3, $metrics->get('code-smell.parameter-count:App\Config::setup'));
    }

    #[Test]
    public function itCountsParametersForMultipleMethods(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Service
{
    public function noParams(): void
    {
    }

    public function oneParam(int $a): void
    {
    }

    public function threeParams(int $a, int $b, int $c): void
    {
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(0, $metrics->get('code-smell.parameter-count:App\Service::noParams'));
        self::assertSame(1, $metrics->get('code-smell.parameter-count:App\Service::oneParam'));
        self::assertSame(3, $metrics->get('code-smell.parameter-count:App\Service::threeParams'));
    }

    #[Test]
    public function itClearsStateOnReset(): void
    {
        $code1 = <<<'PHP'
<?php

namespace App;

class First
{
    public function method(int $a, int $b): void
    {
    }
}
PHP;

        $code2 = <<<'PHP'
<?php

namespace App;

class Second
{
    public function otherMethod(string $name): void
    {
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
        self::assertNull($metrics->get('code-smell.parameter-count:App\First::method'));
        self::assertSame(1, $metrics->get('code-smell.parameter-count:App\Second::otherMethod'));
    }

    #[Test]
    public function itReturnsCorrectMetricDefinitions(): void
    {
        $definitions = $this->collector->getMetricDefinitions();

        self::assertCount(3, $definitions);

        $definition = $definitions[0];
        self::assertSame('code-smell.parameter-count', $definition->name);
        self::assertSame(SymbolLevel::Callable, $definition->collectedAt);

        // Check Class_ level aggregations
        $classStrategies = $definition->getStrategiesForLevel(SymbolLevel::Class_);
        self::assertCount(2, $classStrategies);
        self::assertContains(AggregationStrategy::Max, $classStrategies);
        self::assertContains(AggregationStrategy::Average, $classStrategies);

        // Check Namespace_ level aggregations
        $namespaceStrategies = $definition->getStrategiesForLevel(SymbolLevel::Namespace_);
        self::assertCount(3, $namespaceStrategies);
        self::assertContains(AggregationStrategy::Max, $namespaceStrategies);
        self::assertContains(AggregationStrategy::Average, $namespaceStrategies);
        self::assertContains(AggregationStrategy::Percentile95, $namespaceStrategies);

        // Check Project level aggregations
        $projectStrategies = $definition->getStrategiesForLevel(SymbolLevel::Project);
        self::assertCount(3, $projectStrategies);
        self::assertContains(AggregationStrategy::Max, $projectStrategies);
        self::assertContains(AggregationStrategy::Average, $projectStrategies);
        self::assertContains(AggregationStrategy::Percentile95, $projectStrategies);

        // Check isVoConstructor metric definition
        $voDefinition = $definitions[1];
        self::assertSame('code-smell.is-vo-constructor', $voDefinition->name);
        self::assertSame(SymbolLevel::Callable, $voDefinition->collectedAt);
        self::assertSame([], $voDefinition->aggregations);

        $injectionDefinition = $definitions[2];
        self::assertSame('code-smell.is-injection-constructor', $injectionDefinition->name);
        self::assertSame(SymbolLevel::Callable, $injectionDefinition->collectedAt);
        self::assertSame([], $injectionDefinition->aggregations);
    }

    #[Test]
    public function itCountsParametersForInterfaceMethod(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Contracts;

interface ServiceInterface
{
    public function execute(string $command, array $options): void;
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(2, $metrics->get('code-smell.parameter-count:App\Contracts\ServiceInterface::execute'));
    }

    #[Test]
    public function itCountsParametersForAbstractMethod(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

abstract class AbstractHandler
{
    abstract public function handle(string $input, int $priority, bool $force): mixed;
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(3, $metrics->get('code-smell.parameter-count:App\AbstractHandler::handle'));
    }

    #[Test]
    public function itDetectsVoConstructorForReadonlyClassWithAllPromotedEmptyBody(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Dto;

readonly class UserDto
{
    public function __construct(
        public string $name,
        public string $email,
        public int $age,
        public bool $active,
    ) {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(4, $metrics->get('code-smell.parameter-count:App\Dto\UserDto::__construct'));
        self::assertSame(1, $metrics->get('code-smell.is-vo-constructor:App\Dto\UserDto::__construct'));
    }

    /**
     * @return iterable<string, array{string, string, bool, bool}>
     */
    public static function provideConstructorFlags(): iterable
    {
        $params = 'private object $a, private object $b';
        yield 'service constructor' => ['class S { public function __construct(' . $params . ') {} }', 'S::__construct', true, false];
        yield 'constructor in another letter case' => ['class S { public function __CONSTRUCT(' . $params . ') {} }', 'S::__CONSTRUCT', true, false];
        yield 'readonly service with hidden dependencies' => ['final readonly class S { public function __construct(' . $params . ') {} }', 'S::__construct', true, false];
        yield 'value-object constructor' => ['final readonly class S { public function __construct(public string $a, public string $b) {} }', 'S::__construct', false, true];
        yield 'one exposed field alongside a private service' => ['final readonly class S { public function __construct(public int $id, private Logger $logger) {} }', 'S::__construct', false, true];
        yield 'abstract constructor' => ['abstract class S { abstract public function __construct(object $a, object $b); }', 'S::__construct', true, false];
        yield 'interface constructor' => ['interface S { public function __construct(object $a, object $b); }', 'S::__construct', true, false];
        yield 'trait constructor' => ['trait S { public function __construct(' . $params . ') {} }', 'S::__construct', true, false];
        yield 'anonymous class constructor' => ['function f() { return new class { public function __construct(' . $params . ') {} }; }', '{anonymous#0}::__construct', true, false];
        yield 'method with many parameters' => ['class S { public function run(object $a, object $b, object $c, object $d, object $e, object $f, object $g): void {} }', 'S::run', false, false];
        yield 'global function named like a constructor' => ['function __construct(object $a, object $b) {}', '__construct', false, false];
    }

    #[Test]
    #[DataProvider('provideConstructorFlags')]
    public function itPublishesTheInjectionConstructorFlagOnlyForConstructorsThatAreNotValueObjects(string $declaration, string $member, bool $injection, bool $valueObject): void
    {
        $metrics = $this->collectMetrics("<?php\n\nnamespace App;\n\n" . $declaration);
        $methodsWithMetrics = $this->collectMethodsWithMetrics("<?php\n\nnamespace App;\n\n" . $declaration);

        $perCallable = null;
        foreach ($methodsWithMetrics as $callable) {
            $logical = $callable->declarationPath->logical;
            if (($logical->type !== null ? $logical->type . '::' : '') . $logical->member === $member) {
                $perCallable = $callable;
            }
        }
        self::assertNotNull($perCallable, $member);

        self::assertSame($injection, $perCallable->metrics->has('code-smell.is-injection-constructor'));
        self::assertSame($valueObject, $perCallable->metrics->has('code-smell.is-vo-constructor'));
        $key = 'code-smell.is-injection-constructor:App\\' . $member;
        self::assertSame($injection, $metrics->has($key), $key);
        if ($injection) {
            self::assertSame(1, $perCallable->metrics->get('code-smell.is-injection-constructor'));
        }
    }

    #[Test]
    public function itDetectsAVoConstructorWhoseNameIsSpelledInAnotherCase(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php

namespace App\Dto;

readonly class UserDto
{
    public function __Construct(public string $name, public string $email) {}
}
PHP);

        self::assertSame(1, $metrics->get('code-smell.is-vo-constructor:App\Dto\UserDto::__Construct'));
    }

    #[Test]
    public function itDetectsVoConstructorForFinalReadonlyClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Dto;

final readonly class Point
{
    public function __construct(
        public float $x,
        public float $y,
        public float $z,
    ) {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('code-smell.is-vo-constructor:App\Dto\Point::__construct'));
    }

    /**
     * A readonly class with all-promoted, empty-body construction is a value object only when it exposes some
     * of that state; with every promoted property hidden it is a service holding its dependencies.
     */
    #[Test]
    #[DataProvider('provideExposureCases')]
    public function itClassifiesAVoConstructorByExposedState(string $body, bool $expectedVo): void
    {
        $metrics = $this->collectMetrics("<?php\n\nnamespace App;\n\n" . $body);

        self::assertSame($expectedVo ? 1 : null, $metrics->get('code-smell.is-vo-constructor:App\\Subject::__construct'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideExposureCases(): iterable
    {
        yield 'hidden injected dependencies with behaviour' => [<<<'PHP'
interface Sink { public function write(string $value): void; }
final readonly class Subject
{
    public function __construct(private Sink $a, private Sink $b, private Sink $c, private Sink $d, private Sink $e, private Sink $f, private Sink $g) {}
    public function deliver(string $value): void { $this->a->write($value); $this->g->write($value); }
}
PHP, false];
        yield 'private fields read through getters' => [<<<'PHP'
final readonly class Subject
{
    public function __construct(private string $table, private int $position) {}
    public function getTable(): string { return $this->table; }
    public function getPosition(): int { return $this->position; }
}
PHP, true];
        yield 'getter declared before the constructor' => [<<<'PHP'
final readonly class Subject
{
    public function table(): string { return $this->table; }
    public function __construct(private string $table, private int $position) {}
}
PHP, true];
        yield 'one public field among private ones' => [<<<'PHP'
final readonly class Subject
{
    public function __construct(public string $name, private string $cache, private int $hits) {}
}
PHP, true];
        yield 'readonly modifier alone reads publicly' => [<<<'PHP'
final readonly class Subject
{
    public function __construct(readonly string $name, private int $hits) {}
}
PHP, true];
        yield 'private set alone reads publicly' => [<<<'PHP'
final readonly class Subject
{
    public function __construct(private(set) string $name) {}
}
PHP, true];
        yield 'protected read with private set stays hidden' => [<<<'PHP'
final readonly class Subject
{
    public function __construct(protected private(set) string $name) {}
}
PHP, false];
        yield 'returned from a closure inside a method' => [<<<'PHP'
final readonly class Subject
{
    public function __construct(private string $name) {}
    public function reader(): \Closure { return function (): string { return $this->name; }; }
}
PHP, false];
        yield 'an arrow function handed to a cache by a service' => [<<<'PHP'
interface Cache { public function get(string $key, \Closure $load): object; }
final readonly class Subject
{
    public function __construct(private Cache $cache, private object $loader) {}
    public function run(string $key): object { return $this->cache->get($key, fn() => $this->loader); }
}
PHP, false];
        yield 'a method return after a closure still counts' => [<<<'PHP'
final readonly class Subject
{
    public function __construct(private string $name) {}
    public function name(): string { $trim = static fn(string $v): string => trim($v); return $this->name; }
}
PHP, true];
        yield 'yielded by an arrow function inside a method' => [<<<'PHP'
final readonly class Subject
{
    public function __construct(private string $name) {}
    public function reader(): \Closure { return fn(): string => $this->name; }
}
PHP, false];
        yield 'a getter from a used trait is not seen' => [<<<'PHP'
trait NameAccess { public function name(): string { return $this->name; } }
final readonly class Subject
{
    use NameAccess;
    public function __construct(private string $name) {}
}
PHP, false];
        yield 'a sibling class getter does not expose this class' => [<<<'PHP'
final readonly class Other
{
    public function __construct(private string $name) {}
    public function name(): string { return $this->name; }
}
final readonly class Subject
{
    public function __construct(private string $name) {}
}
PHP, false];
        yield 'a nested readonly value object does not expose its host' => [<<<'PHP'
final readonly class Subject
{
    public function __construct(private string $name) {}
    public function inner(): object { return new readonly class ('x') { public function __construct(public string $label) {} }; }
}
PHP, false];
        yield 'returned only by a nested anonymous class' => [<<<'PHP'
final readonly class Subject
{
    public function __construct(private string $name) {}
    public function inner(): object { return new class { private string $name = 'x'; public function name(): string { return $this->name; } }; }
}
PHP, false];
        yield 'only derived values returned' => [<<<'PHP'
final readonly class Subject
{
    public function __construct(private Name $name, private string $table) {}
    public function name(): string { return $this->name->value; }
    public function toArray(): array { return ['table' => $this->table]; }
}
PHP, false];
        yield 'a top-level closure returning a property does not disturb the class' => [<<<'PHP'
$reader = function () { return $this->name; };
final readonly class Subject
{
    public function __construct(private string $name) {}
}
PHP, false];
    }

    #[Test]
    public function itDoesNotDetectVoConstructorForNonReadonlyClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Service;

class UserService
{
    public function __construct(
        public readonly string $name,
        public readonly int $age,
    ) {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(2, $metrics->get('code-smell.parameter-count:App\Service\UserService::__construct'));
        self::assertNull($metrics->get('code-smell.is-vo-constructor:App\Service\UserService::__construct'));
    }

    #[Test]
    public function itDoesNotDetectVoConstructorWhenMixedPromotedAndNonPromoted(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Dto;

readonly class MixedDto
{
    public function __construct(
        public string $name,
        string $temporary,
    ) {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertNull($metrics->get('code-smell.is-vo-constructor:App\Dto\MixedDto::__construct'));
    }

    #[Test]
    public function itDoesNotDetectVoConstructorWhenBodyHasLogic(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Dto;

readonly class ValidatedDto
{
    public function __construct(
        public string $name,
        public int $age,
    ) {
        assert($age >= 0);
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertNull($metrics->get('code-smell.is-vo-constructor:App\Dto\ValidatedDto::__construct'));
    }

    #[Test]
    public function itDoesNotDetectVoConstructorWhenBodyHasParentCall(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Dto;

readonly class ChildDto
{
    public function __construct(
        public string $name,
        public int $age,
    ) {
        parent::__construct();
    }
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertNull($metrics->get('code-smell.is-vo-constructor:App\Dto\ChildDto::__construct'));
    }

    #[Test]
    public function itDetectsVoConstructorWithDefaultValues(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Dto;

readonly class ConfigDto
{
    public function __construct(
        public string $name = 'default',
        public int $timeout = 30,
        public bool $debug = false,
    ) {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('code-smell.is-vo-constructor:App\Dto\ConfigDto::__construct'));
    }

    #[Test]
    public function itAppliesVoDetectionOnlyToConstructMethod(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Dto;

readonly class SomeDto
{
    public function __construct(
        public string $name,
    ) {}

    public function process(string $a, string $b): void {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('code-smell.is-vo-constructor:App\Dto\SomeDto::__construct'));
        self::assertNull($metrics->get('code-smell.is-vo-constructor:App\Dto\SomeDto::process'));
    }

    #[Test]
    public function itDetectsVoConstructorForAbstractReadonlyClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Dto;

abstract readonly class BaseDto
{
    public function __construct(
        public string $id,
        public string $type,
    ) {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->get('code-smell.is-vo-constructor:App\Dto\BaseDto::__construct'));
    }

    #[Test]
    public function itProducesNoMetricsForReadonlyClassWithNoConstructor(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Dto;

readonly class EmptyDto
{
}
PHP;

        $metrics = $this->collectMetrics($code);

        // No constructor means no parameterCount and no voConstructor metrics
        self::assertNull($metrics->get('code-smell.parameter-count:App\Dto\EmptyDto::__construct'));
        self::assertNull($metrics->get('code-smell.is-vo-constructor:App\Dto\EmptyDto::__construct'));
    }

    #[Test]
    public function itDoesNotDetectVoConstructorForEmptyConstructor(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Dto;

readonly class NoParamDto
{
    public function __construct() {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(0, $metrics->get('code-smell.parameter-count:App\Dto\NoParamDto::__construct'));
        // Zero-param constructor is not a VO constructor (no promoted properties)
        self::assertNull($metrics->get('code-smell.is-vo-constructor:App\Dto\NoParamDto::__construct'));
    }

    #[Test]
    public function itSkipsAnonymousClassMethodsInsideNamedClass(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

class Outer
{
    public function before(int $a, int $b, int $c): void {}

    public function factory(): object
    {
        return new class {
            public function inner(int $x): void {}
        };
    }

    public function after(int $a, int $b): void {}
}
PHP;

        $metrics = $this->collectMetrics($code);

        // Methods of Outer should have correct FQN with class context preserved
        self::assertSame(3, $metrics->get('code-smell.parameter-count:App\Outer::before'));
        self::assertSame(0, $metrics->get('code-smell.parameter-count:App\Outer::factory'));
        self::assertSame(2, $metrics->get('code-smell.parameter-count:App\Outer::after'));

        // Anonymous class methods should NOT appear in metrics
        self::assertNull($metrics->get('code-smell.parameter-count:App\Outer::inner'));
    }

    // -- getCallablesWithMetrics() per-symbol propagation ----------------------
    //
    // Regression coverage: FileProcessor builds per-symbol metrics exclusively
    // from CallableWithMetrics (see getCallablesWithMetrics()), not from the
    // file-level MetricBag produced by collect(). isVoConstructor must be
    // present on the per-method MetricBag returned here, or LongParameterListRule
    // never sees it and falls back to the non-VO thresholds at analysis time.

    #[Test]
    public function itIncludesVoConstructorFlagInPerMethodMetricsForVoConstructor(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Dto;

final readonly class UserDto
{
    public function __construct(
        public string $name,
        public string $email,
        public int $age,
    ) {}
}
PHP;

        $methodsWithMetrics = $this->collectMethodsWithMetrics($code);
        $construct = $this->findCallableWithMetrics($methodsWithMetrics, 'UserDto', '__construct');

        self::assertSame(3, $construct->metrics->get('code-smell.parameter-count'));
        self::assertSame(1, $construct->metrics->get('code-smell.is-vo-constructor'));
    }

    #[Test]
    public function itOmitsVoConstructorFlagInPerMethodMetricsForNonVoConstructor(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Service;

class UserService
{
    public function __construct(
        public readonly string $name,
        public readonly int $age,
    ) {}
}
PHP;

        $methodsWithMetrics = $this->collectMethodsWithMetrics($code);
        $construct = $this->findCallableWithMetrics($methodsWithMetrics, 'UserService', '__construct');

        self::assertSame(2, $construct->metrics->get('code-smell.parameter-count'));
        self::assertNull($construct->metrics->get('code-smell.is-vo-constructor'));
    }

    #[Test]
    public function itOmitsVoConstructorFlagInPerMethodMetricsForRegularMethod(): void
    {
        $code = <<<'PHP'
<?php

namespace App\Dto;

final readonly class UserDto
{
    public function __construct(
        public string $name,
    ) {}

    public function withName(string $name): self
    {
        return new self($name);
    }
}
PHP;

        $methodsWithMetrics = $this->collectMethodsWithMetrics($code);
        $withName = $this->findCallableWithMetrics($methodsWithMetrics, 'UserDto', 'withName');

        self::assertSame(1, $withName->metrics->get('code-smell.parameter-count'));
        self::assertNull($withName->metrics->get('code-smell.is-vo-constructor'));
    }

    /**
     * @return list<\Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics>
     */
    private function collectMethodsWithMetrics(string $code): array
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $parser->parse($code) ?? [];

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $indexAwareVisitor = $this->collector->getVisitor();
        self::assertInstanceOf(DeclarationIndexAwareInterface::class, $indexAwareVisitor);
        $indexAwareVisitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($this->collector->getVisitor());
        $traverser->traverse($ast);

        return $this->collector->getCallablesWithMetrics(RelativePath::fromString('src/Callable.php'));
    }

    /**
     * @param list<\Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics> $methodsWithMetrics
     */
    private function findCallableWithMetrics(array $methodsWithMetrics, string $class, string $method): \Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics
    {
        foreach ($methodsWithMetrics as $methodWithMetrics) {
            $logical = $methodWithMetrics->declarationPath->logical;
            if ($logical->type === $class && $logical->member === $method) {
                return $methodWithMetrics;
            }
        }

        self::fail(\sprintf('No CallableWithMetrics found for %s::%s', $class, $method));
    }

    private function collectMetrics(string $code): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $parser->parse($code) ?? [];

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $indexAwareVisitor2 = $this->collector->getVisitor();
        self::assertInstanceOf(DeclarationIndexAwareInterface::class, $indexAwareVisitor2);
        $indexAwareVisitor2->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($this->collector->getVisitor());
        $traverser->traverse($ast);

        return $this->collector->collect(new SplFileInfo(__FILE__), $ast);
    }
}
