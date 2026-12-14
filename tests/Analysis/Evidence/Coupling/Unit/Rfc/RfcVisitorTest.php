<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Coupling\Unit\Rfc;

use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Coupling\Rfc\RfcClassFacts;
use Qualimetrix\Analysis\Evidence\Coupling\Rfc\RfcVisitor;
use Qualimetrix\Core\Ast\CaptureMarking;
use Qualimetrix\Tests\Analysis\Evidence\Coupling\Support\Rfc\RfcMeasurement;

#[CoversClass(RfcVisitor::class)]
final class RfcVisitorTest extends TestCase
{
    /**
     * @param array<string, array{'coupling.rfc': int, own: int, external: int}> $expected
     */
    #[Test]
    #[DataProvider('provideRfcCases')]
    public function itCalculatesRfcCorrectly(string $code, array $expected): void
    {
        $classesData = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]));

        foreach ($expected as $classFqn => $expectedData) {
            self::assertArrayHasKey($classFqn, $classesData, "Missing data for class $classFqn");

            $data = $classesData[$classFqn];
            self::assertSame(
                $expectedData['coupling.rfc'],
                $data->get('coupling.rfc'),
                "RFC mismatch for $classFqn",
            );
            self::assertSame(
                $expectedData['own'],
                $data->get('coupling.rfc-own'),
                "Own methods count mismatch for $classFqn",
            );
            self::assertSame(
                $expectedData['external'],
                $data->get('coupling.rfc-external'),
                "External methods count mismatch for $classFqn",
            );
        }
    }

    /**
     * @return iterable<string, array{code: string, expected: array<string, array{'coupling.rfc': int, own: int, external: int}>}>
     */
    public static function provideRfcCases(): iterable
    {
        // Empty class
        yield 'empty class' => [
            'code' => <<<'PHP'
<?php
class EmptyClass {}
PHP,
            'expected' => [
                'EmptyClass' => ['coupling.rfc' => 0, 'own' => 0, 'external' => 0],
            ],
        ];

        // Simple class with only own methods, no external calls
        yield 'simple calculator' => [
            'code' => <<<'PHP'
<?php
class Calculator
{
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }

    public function subtract(int $a, int $b): int
    {
        return $a - $b;
    }
}
PHP,
            'expected' => [
                'Calculator' => ['coupling.rfc' => 2, 'own' => 2, 'external' => 0],
            ],
        ];

        // Class with external method calls
        yield 'order service with external calls' => [
            'code' => <<<'PHP'
<?php
class OrderService
{
    public function createOrder(int $userId): void
    {
        $user = $this->userRepo->find($userId);          // +1 external
        $order = $this->orderFactory->create($user);     // +1 external
    }

    public function processPayment(): void
    {
        $this->paymentGateway->charge();                 // +1 external
    }
}
// M = 2, R = 3, RFC = 5
PHP,
            'expected' => [
                'OrderService' => ['coupling.rfc' => 5, 'own' => 2, 'external' => 3],
            ],
        ];

        // Duplicate external calls should be counted once
        yield 'duplicate external calls' => [
            'code' => <<<'PHP'
<?php
class Logger
{
    public function logInfo(string $message): void
    {
        $this->writer->write('INFO: ' . $message);       // +1 external
    }

    public function logError(string $message): void
    {
        $this->writer->write('ERROR: ' . $message);      // Same method, should not add +1
    }
}
// M = 2, R = 1 (write counted once), RFC = 3
PHP,
            'expected' => [
                'Logger' => ['coupling.rfc' => 3, 'own' => 2, 'external' => 1],
            ],
        ];

        // Internal calls ($this->method()) should not count as external
        yield 'internal method calls' => [
            'code' => <<<'PHP'
<?php
class InternalCalls
{
    public function publicMethod(): void
    {
        $this->privateHelper();      // Internal call, not counted
    }

    private function privateHelper(): void
    {
        // ...
    }
}
// M = 2, R = 0, RFC = 2
PHP,
            'expected' => [
                'InternalCalls' => ['coupling.rfc' => 2, 'own' => 2, 'external' => 0],
            ],
        ];

        // Static calls should be counted
        yield 'static calls' => [
            'code' => <<<'PHP'
<?php
class StaticCalls
{
    public function doSomething(): void
    {
        Factory::create();           // +1 external
        Cache::get('key');           // +1 external
    }
}
// M = 1, R = 2, RFC = 3
PHP,
            'expected' => [
                'StaticCalls' => ['coupling.rfc' => 3, 'own' => 1, 'external' => 2],
            ],
        ];

        // self::, static::, parent:: should not be counted as external
        yield 'internal static calls' => [
            'code' => <<<'PHP'
<?php
class InternalStatic
{
    public function method(): void
    {
        self::helper();              // Internal, not counted
        static::anotherHelper();     // Internal, not counted
    }

    private static function helper(): void {}
    private static function anotherHelper(): void {}
}
// M = 3, R = 0, RFC = 3
PHP,
            'expected' => [
                'InternalStatic' => ['coupling.rfc' => 3, 'own' => 3, 'external' => 0],
            ],
        ];

        // Global function calls should be counted
        yield 'global function calls' => [
            'code' => <<<'PHP'
<?php
class GlobalFunctions
{
    public function process(array $data): array
    {
        array_map(fn($x) => $x * 2, $data);    // +1 external
        strlen('test');                         // +1 external
        return $data;
    }
}
// M = 1, R = 2, RFC = 3
PHP,
            'expected' => [
                'GlobalFunctions' => ['coupling.rfc' => 3, 'own' => 1, 'external' => 2],
            ],
        ];

        // Constructor calls (new SomeClass())
        yield 'constructor calls' => [
            'code' => <<<'PHP'
<?php
class Factory
{
    public function createUser(): void
    {
        $user = new User();              // +1 external
        $order = new Order();            // +1 external
    }
}
// M = 1, R = 2, RFC = 3
PHP,
            'expected' => [
                'Factory' => ['coupling.rfc' => 3, 'own' => 1, 'external' => 2],
            ],
        ];

        // Abstract declarations are members of M.
        yield 'abstract methods' => [
            'code' => <<<'PHP'
<?php
abstract class AbstractClass
{
    public function concreteMethod(): void
    {
        $this->logger->log('test');      // +1 external
    }

    abstract public function abstractMethod(): void;
}
// M = 2 (abstract and concrete), R = 1, RFC = 3
PHP,
            'expected' => [
                'AbstractClass' => ['coupling.rfc' => 3, 'own' => 2, 'external' => 1],
            ],
        ];

        // Interface methods should be counted as own methods
        yield 'interface' => [
            'code' => <<<'PHP'
<?php
interface UserInterface
{
    public function getName(): string;
    public function getEmail(): string;
}
// M = 2 (interface methods count as own), R = 0, RFC = 2
PHP,
            'expected' => [
                'UserInterface' => ['coupling.rfc' => 2, 'own' => 2, 'external' => 0],
            ],
        ];

        // Multiple classes in one file
        yield 'multiple classes' => [
            'code' => <<<'PHP'
<?php
namespace App;

class First
{
    public function method1(): void
    {
        Logger::log('test');         // +1 external
    }
}

class Second
{
    public function method1(): void
    {
        Cache::get('key');           // +1 external
    }

    public function method2(): void
    {
        Cache::set('key', 'value');  // +1 external
    }
}
PHP,
            'expected' => [
                'App\First' => ['coupling.rfc' => 2, 'own' => 1, 'external' => 1],
                'App\Second' => ['coupling.rfc' => 4, 'own' => 2, 'external' => 2],
            ],
        ];

        // Namespaced class
        yield 'namespaced class' => [
            'code' => <<<'PHP'
<?php
namespace App\Service;

class UserService
{
    public function getUser(int $id): void
    {
        $this->repository->find($id);    // +1 external
        Logger::info('User fetched');    // +1 external
    }
}
PHP,
            'expected' => [
                'App\Service\UserService' => ['coupling.rfc' => 3, 'own' => 1, 'external' => 2],
            ],
        ];

        // Anonymous classes should be ignored
        yield 'anonymous classes ignored' => [
            'code' => <<<'PHP'
<?php
class OuterClass
{
    public function createAnonymous()
    {
        return new class {
            public function complexMethod(): void
            {
                // This should not be tracked
                Logger::log('test');
                Cache::get('key');
            }
        };
    }

    public function normalMethod(): void
    {
        Database::query('SELECT * FROM users');  // +1 external
    }
}
// M = 2, R = 1 (only normalMethod's external call), RFC = 3
PHP,
            'expected' => [
                'OuterClass' => ['coupling.rfc' => 3, 'own' => 2, 'external' => 1],
            ],
        ];

        // Method containing a closure — external calls after closure should still be tracked
        yield 'method with closure tracks calls after closure' => [
            'code' => <<<'PHP'
<?php
class WithClosure
{
    public function process(): void
    {
        $this->logger->info('start');                  // +1 external (info)
        $fn = function () {
            $this->helper->doSomething();              // +1 external (doSomething)
        };
        $this->logger->debug('end');                   // +1 external (debug)
    }
}
// M = 1, R = 3, RFC = 4
PHP,
            'expected' => [
                'WithClosure' => ['coupling.rfc' => 4, 'own' => 1, 'external' => 3],
            ],
        ];

        // Method containing an anonymous class — calls after anonymous class should still be tracked
        yield 'method with anonymous class tracks calls after it' => [
            'code' => <<<'PHP'
<?php
class WithAnonymousClass
{
    public function build(): void
    {
        $this->factory->prepare();                     // +1 external (prepare)
        $obj = new class {
            public function inner(): void
            {
                SomeService::run();                    // anonymous class, not tracked
            }
        };
        $this->factory->finalize();                    // +1 external (finalize)
    }
}
// M = 1, R = 2, RFC = 3
PHP,
            'expected' => [
                'WithAnonymousClass' => ['coupling.rfc' => 3, 'own' => 1, 'external' => 2],
            ],
        ];

        // Trait with concrete methods should count own methods
        yield 'trait with concrete methods' => [
            'code' => <<<'PHP'
<?php
namespace App;

trait LoggerTrait
{
    public function log(string $message): void
    {
        $this->writer->write($message);          // +1 external
    }

    public function logError(string $message): void
    {
        $this->writer->write('ERROR: ' . $message); // same external (write)
    }

    abstract public function getWriter(): object;
}
// M = 3 (abstract and concrete), R = 1, RFC = 4
PHP,
            'expected' => [
                'App\LoggerTrait' => ['coupling.rfc' => 4, 'own' => 3, 'external' => 1],
            ],
        ];

        // Backed enums include their three implicit methods in M.
        yield 'backed enum includes implicit methods' => [
            'code' => <<<'PHP'
<?php
namespace App;

enum Status: string
{
    case Active = 'active';
    case Inactive = 'inactive';

    public function getLabel(): string
    {
        return strtoupper($this->value);          // +1 external (strtoupper)
    }

    public function isActive(): bool
    {
        return $this === self::Active;
    }
}
// M = 5 (two declared plus cases/from/tryFrom), R = 1, RFC = 6
PHP,
            'expected' => [
                'App\Status' => ['coupling.rfc' => 6, 'own' => 5, 'external' => 1],
            ],
        ];

        yield 'enum implicit methods are own responses only for the enum itself' => [
            'code' => <<<'PHP'
<?php
namespace App;

enum Suit: string
{
    case H = 'h';

    public function a(): self
    {
        return Suit::from('h');
    }

    public function b(): ?self
    {
        return self::tryFrom('x');
    }

    public function c(): array
    {
        return static::cases();
    }
}

final class SuitConsumer
{
    public function find(): Suit
    {
        return Suit::from('h');
    }
}
PHP,
            'expected' => [
                'App\Suit' => ['coupling.rfc' => 6, 'own' => 6, 'external' => 0],
                'App\SuitConsumer' => ['coupling.rfc' => 2, 'own' => 1, 'external' => 1],
            ],
        ];

        yield "another enum's implicit method remains an external response" => [
            'code' => <<<'PHP'
<?php
namespace App;

enum Suit: string
{
    case H = 'h';

    public function fromOther(): Rank
    {
        return Rank::from(1);
    }
}

enum Rank: int
{
    case Ace = 1;

    public function fromOther(): Suit
    {
        return Suit::from('h');
    }
}
PHP,
            'expected' => [
                'App\Suit' => ['coupling.rfc' => 5, 'own' => 4, 'external' => 1],
                'App\Rank' => ['coupling.rfc' => 5, 'own' => 4, 'external' => 1],
            ],
        ];

        yield 'pure enum has cases as its only implicit method' => [
            'code' => <<<'PHP'
<?php
namespace App;

enum Suit
{
    case Hearts;

    public function label(): string
    {
        return 'suit';
    }
}
PHP,
            'expected' => [
                'App\Suit' => ['coupling.rfc' => 2, 'own' => 2, 'external' => 0],
            ],
        ];

        yield 'enum implicit cases method replaces a trait method body' => [
            'code' => <<<'PHP'
<?php
namespace App;

trait DeclaresCases
{
    public static function cases(): array
    {
        External::calledOnlyByTheTraitBody();

        return [];
    }
}

enum Suit
{
    use DeclaresCases;

    case Hearts;
}
PHP,
            'expected' => [
                'App\DeclaresCases' => ['coupling.rfc' => 2, 'own' => 1, 'external' => 1],
                'App\Suit' => ['coupling.rfc' => 1, 'own' => 1, 'external' => 0],
            ],
        ];

        // Unknown receivers share the method-name fallback.
        yield 'different receivers same method name' => [
            'code' => <<<'PHP'
<?php
class MultiRepo
{
    public function saveAll(): void
    {
        $this->userRepo->save();
        $this->orderRepo->save();
        $this->cacheRepo->save();
    }
}
// M = 1, R = 1, RFC = 2
PHP,
            'expected' => [
                'MultiRepo' => ['coupling.rfc' => 2, 'own' => 1, 'external' => 1],
            ],
        ];

        // Same receiver and method in different methods should still dedup
        yield 'same receiver same method deduplicates' => [
            'code' => <<<'PHP'
<?php
class CachedService
{
    public function getUser(): void
    {
        $this->cache->get('user');    // +1 external (cache->get)
    }

    public function getOrder(): void
    {
        $this->cache->get('order');   // same external (cache->get), not counted again
    }
}
// M = 2, R = 1, RFC = 3
PHP,
            'expected' => [
                'CachedService' => ['coupling.rfc' => 3, 'own' => 2, 'external' => 1],
            ],
        ];

        // Complex real-world example
        yield 'complex order processor' => [
            'code' => <<<'PHP'
<?php
namespace App\Service;

class OrderProcessor
{
    public function process($order): void
    {
        $user = $this->userRepo->find($order->userId);      // +1
        $this->validator->validate($order);                  // +1
        $items = $this->inventoryService->checkStock($order->items); // +1
        $this->priceCalculator->calculate($order);           // +1
        $this->discountService->apply($order, $user);        // +1
        $payment = $this->paymentGateway->process($order);   // +1
        $this->notificationService->notify($user, $order);   // +1
        $this->logger->info('Order processed');              // +1
        $this->eventBus->dispatch(new OrderCreated($order)); // +2 (dispatch + __construct)
    }
}
// M = 1, R = 10, RFC = 11
PHP,
            'expected' => [
                'App\Service\OrderProcessor' => ['coupling.rfc' => 11, 'own' => 1, 'external' => 10],
            ],
        ];
    }

    /**
     * NullsafeMethodCall should count in RFC response set.
     */
    #[Test]
    public function itCountsNullsafeMethodCallInRfc(): void
    {
        $code = <<<'PHP'
<?php
class NullsafeService
{
    public function process(?object $obj): void
    {
        $obj?->method();
    }
}
PHP;

        $classesData = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]));

        self::assertArrayHasKey('NullsafeService', $classesData);
        $data = $classesData['NullsafeService'];
        // M = 1, R = 1 (nullsafe method call), RFC = 2
        self::assertSame(2, $data->get('coupling.rfc'));
        self::assertSame(1, $data->get('coupling.rfc-own'));
        self::assertSame(1, $data->get('coupling.rfc-external'));
    }

    /**
     * Multiple nullsafe method calls with different names should count separately.
     */
    #[Test]
    public function itCountsMultipleNullsafeCallsSeparately(): void
    {
        $code = <<<'PHP'
<?php
class NullsafeMulti
{
    public function process(?object $obj): void
    {
        $obj?->first();
        $obj?->second();
    }
}
PHP;

        $classesData = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]));

        self::assertArrayHasKey('NullsafeMulti', $classesData);
        $data = $classesData['NullsafeMulti'];
        // M = 1, R = 2 (two different nullsafe calls), RFC = 3
        self::assertSame(3, $data->get('coupling.rfc'));
        self::assertSame(1, $data->get('coupling.rfc-own'));
        self::assertSame(2, $data->get('coupling.rfc-external'));
    }

    /**
     * Missing constructor targets retain the method-name fallback.
     */
    #[Test]
    public function itKeepsUnreadConstructorsDistinctFromKnownExternalConstructors(): void
    {
        $code = <<<'PHP'
<?php
class SelfFactory
{
    public function createSelf(): self
    {
        return new self();
    }

    public function createStatic(): static
    {
        return new static();
    }

    public function createParent(): void
    {
        new parent();
    }

    public function createExternal(): void
    {
        new SomeOther();
    }
}
PHP;

        $classesData = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]));

        self::assertArrayHasKey('SelfFactory', $classesData);
        $data = $classesData['SelfFactory'];
        // self/static retain SelfFactory; unread parent and SomeOther are distinct targets.
        self::assertSame(7, $data->get('coupling.rfc'));
        self::assertSame(4, $data->get('coupling.rfc-own'));
        self::assertSame(3, $data->get('coupling.rfc-external'));
    }

    /**
     * Unknown receivers in method chains share each method-name response.
     */
    #[Test]
    public function itSharesUnknownMethodChainResponseNames(): void
    {
        $code = <<<'PHP'
<?php
class ChainService
{
    public function process(): void
    {
        $this->a->getB()->save();   // method chain: save() on complex receiver
        $this->c->getD()->save();   // different chain: save() on different complex receiver
    }
}
PHP;

        $classesData = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]));

        self::assertArrayHasKey('ChainService', $classesData);
        $data = $classesData['ChainService'];
        // M = 1; getB, getD and the shared unknown save response contribute R = 3.
        self::assertSame(3, $data->get('coupling.rfc-external'));
    }

    /**
     * Nullsafe and regular method calls on the same receiver+method should dedup.
     */
    #[Test]
    public function itDeduplicatesNullsafeAndRegularCalls(): void
    {
        $code = <<<'PHP'
<?php
class NullsafeDedup
{
    public function process(): void
    {
        $this->repo->save();    // regular call
        $this->repo?->save();   // nullsafe call — same semantic method
    }
}
PHP;

        $classesData = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]));

        self::assertArrayHasKey('NullsafeDedup', $classesData);
        $data = $classesData['NullsafeDedup'];
        // M = 1, R = 1 (repo->save deduplicates), RFC = 2
        self::assertSame(2, $data->get('coupling.rfc'));
        self::assertSame(1, $data->get('coupling.rfc-own'));
        self::assertSame(1, $data->get('coupling.rfc-external'));
    }

    #[Test]
    public function itCountsPropertyHooksAndTheirLexicallyNestedCallableCalls(): void
    {
        $code = <<<'PHP'
<?php
class Profile
{
    public string $name {
        get => $this->repository->load();
        set (string $value) {
            $callback = static fn() => $this->normalizer->normalize($value);
            $callback();
        }
    }
}
PHP;

        $visitor = new RfcVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        CaptureMarking::mark($ast);
        \Qualimetrix\Core\Ast\NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $data = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]))['Profile'];

        // Two hooks are own callables; load() and normalize() are external calls.
        self::assertSame(4, $data->get('coupling.rfc'));
        self::assertSame(2, $data->get('coupling.rfc-own'));
        self::assertSame(2, $data->get('coupling.rfc-external'));
    }

    #[Test]
    public function itCountsPromotedPropertyHooks(): void
    {
        $code = <<<'PHP'
<?php
class Profile
{
    public function __construct(
        public string $name {
            set (string $value) => $this->normalizer->normalize($value);
        },
    ) {}
}
PHP;

        $visitor = new RfcVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        CaptureMarking::mark($ast);
        \Qualimetrix\Core\Ast\NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $data = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]))['Profile'];

        self::assertSame(3, $data->get('coupling.rfc'));
        self::assertSame(2, $data->get('coupling.rfc-own'));
        self::assertSame(1, $data->get('coupling.rfc-external'));
    }

    #[Test]
    public function itDoesNotTreatCapturesOrCloneWithAsRfcExecution(): void
    {
        $code = <<<'PHP'
<?php
class Captures
{
    public function __construct(public mixed $callback = prepare(...))
    {
    }

    public function capture(object $service): void
    {
        external(...);
        $service->run(...);
        Factory::build(...);
        clone($service, ['source' => $service]);
    }
}
PHP;

        $visitor = new RfcVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        CaptureMarking::mark($ast);
        \Qualimetrix\Core\Ast\NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $data = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]))['Captures'];

        // M = 2; first-class callable captures and clone-with create values but
        // do not invoke external RFC response targets.
        self::assertSame(2, $data->get('coupling.rfc'));
        self::assertSame(2, $data->get('coupling.rfc-own'));
        self::assertSame(0, $data->get('coupling.rfc-external'));
    }

    #[Test]
    public function itDoesNotTreatPartialApplicationsAsRfcExecution(): void
    {
        $code = <<<'PHP'
<?php
class Partials
{
    public function capture(?object $service): void
    {
        external(?);
        $service->run(?, 1);
        $service?->run(?);
        Factory::build(?, n: ?);
        external(?, ...);
    }
}
PHP;

        $data = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]))['Partials'];

        // M = 1; a partial application creates a Closure and invokes no target.
        self::assertSame(1, $data->get('coupling.rfc'));
        self::assertSame(1, $data->get('coupling.rfc-own'));
        self::assertSame(0, $data->get('coupling.rfc-external'));
    }

    #[Test]
    public function itTreatsCapturesCalledAtOnceAsRfcExecution(): void
    {
        $code = <<<'PHP'
<?php
class Partials
{
    public function capture(object $service, int $x): void
    {
        $x |> external(?);
        $x |> $service->run(...);
        (Factory::build(?, 1))($x);
        $later = $service->stop(...);
    }
}
PHP;

        $data = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]))['Partials'];

        // M = 1; external(), run() and build() are called, stop() is only captured.
        self::assertSame(4, $data->get('coupling.rfc'));
        self::assertSame(3, $data->get('coupling.rfc-external'));
    }

    #[Test]
    public function itTreatsCapturesInABranchOfAConsumerAsRfcExecution(): void
    {
        $code = <<<'PHP'
<?php
class Partials
{
    public function capture(object $service, int $x, bool $c): void
    {
        $x |> ($c ? external(...) : $service->run(?));
        $x |> (other(...) ?? never(...));
        $later = $c ? $service->stop(...) : null;
    }
}
PHP;

        $data = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]))['Partials'];

        // M = 1; external(), run() and other() may be called; never() and stop() are not.
        self::assertSame(4, $data->get('coupling.rfc'));
        self::assertSame(3, $data->get('coupling.rfc-external'));
    }

    #[Test]
    public function itCountsAStringLiteralCalleeAsTheFunctionItNames(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Strings
{
    public function m(): void
    {
        'strlen'('a');
        \strlen('b');
        '\trim'('c');
    }
}
PHP;

        $data = RfcMeasurement::byName(RfcMeasurement::measure(['Case.php' => $code]))['App\Strings'];

        // M = 1; strlen() twice, trim() once.
        self::assertSame(3, $data->get('coupling.rfc'));
    }

    #[Test]
    public function itClearsStateOnReset(): void
    {
        $visitor = new RfcVisitor();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        $code1 = <<<'PHP'
<?php
class First
{
    public function method(): void
    {
        Logger::log('test');
    }
}
PHP;

        $ast1 = $parser->parse($code1) ?? [];
        \Qualimetrix\Core\Ast\NameResolution::resolve($ast1);
        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast1);

        self::assertArrayHasKey('First', self::byName($visitor->getClassesData()));

        // Reset
        $visitor->reset();

        $code2 = <<<'PHP'
<?php
class Second
{
    public function method(): void {}
}
PHP;

        $ast2 = $parser->parse($code2) ?? [];
        \Qualimetrix\Core\Ast\NameResolution::resolve($ast2);
        $traverser2 = new NodeTraverser();
        $traverser2->addVisitor($visitor);
        $traverser2->traverse($ast2);

        $classesData = self::byName($visitor->getClassesData());

        // Should only contain Second class
        self::assertArrayNotHasKey('First', $classesData);
        self::assertArrayHasKey('Second', $classesData);
    }

    /**
     * @param array<int, RfcClassFacts> $classes
     *
     * @return array<string, RfcClassFacts>
     */
    private static function byName(array $classes): array
    {
        $result = [];
        foreach ($classes as $data) {
            $name = $data->namespace !== null && $data->namespace !== ''
                ? $data->namespace . '\\' . $data->className
                : $data->className;
            self::assertArrayNotHasKey($name, $result);
            $result[$name] = $data;
        }

        return $result;
    }
}
