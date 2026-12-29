<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\DependencyModel\Unit;

use Error;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\AttributeSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\TypeShape;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use ReflectionClass;

#[CoversClass(Dependency::class)]
#[CoversClass(DependencyLocation::class)]
#[CoversClass(DependencyType::class)]
final class DependencyTest extends TestCase
{
    #[Test]
    public function itTransfersConstructorFactsAndPreservesCanonicalEndpoints(): void
    {
        $file = RelativePath::fromString('a.php');
        $source = DeclarationPath::of(SymbolPath::forClass('', 'Example'), $file, DeclarationOrdinal::fromRank(2));
        $logical = new LogicalClassPath(SymbolPath::forClass('', 'EXAMPLE'));
        $target = new LogicalClassPath(SymbolPath::forClass('', 'Port'));
        $location = new DependencyLocation($file, 42);
        $typed = Dependency::ofType($source, $target, DependencyType::TypeHint, $location, TypeShape::Union, true)
            ->withLogicalEndpoints($logical, $target);
        $attribute = Dependency::ofAttribute($source, $target, $location, AttributeSite::Method, true);

        self::assertSame([$file, 42], $location->__serialize());
        self::assertSame([$source, $logical, $target, DependencyType::TypeHint, $location, TypeShape::Union, 4], $typed->__serialize());
        [$first, $second] = unserialize(serialize([$typed, $attribute]));
        self::assertEquals($typed, $first);
        self::assertEquals($attribute, $second);
        self::assertTrue($first->isSignature());
        self::assertSame('EXAMPLE', $first->sourceLogical()->toString());
        self::assertSame($first->source, $second->source);
        self::assertSame($first->target, $second->target);
        self::assertSame($first->location, $second->location);
        self::assertSame($first->source->file, $first->location->file());
    }

    #[Test]
    public function itRejectsNonPositiveWorkerLines(): void
    {
        $location = (new ReflectionClass(DependencyLocation::class))->newInstanceWithoutConstructor();
        $this->expectException(InvalidArgumentException::class);
        $location->__unserialize([RelativePath::fromString('a.php'), 0]);
    }

    #[Test]
    public function itDescribesEveryRelationAndIdentifiesStrongCoupling(): void
    {
        $descriptions = $strong = [];
        foreach (DependencyType::cases() as $type) {
            $descriptions[$type->value] = $type->description();
            if ($type->isStrongCoupling()) {
                $strong[] = $type->value;
            }
        }

        self::assertSame([
            'extends' => 'extends class',
            'implements' => 'implements interface',
            'trait_use' => 'uses trait',
            'new' => 'instantiates',
            'static_call' => 'calls static method',
            'static_property_fetch' => 'accesses static property',
            'class_const_fetch' => 'accesses class constant',
            'type_hint' => 'uses as type hint',
            'catch' => 'catches exception',
            'instanceof' => 'checks instanceof',
            'attribute' => 'uses attribute',
            'attribute_argument' => 'uses in attribute argument',
            'property_type' => 'uses as property type',
            'constant_type' => 'uses as class constant type',
            'docblock' => 'references in PHPDoc',
        ], $descriptions);
        self::assertSame(['extends', 'implements', 'trait_use'], $strong);
    }

    #[Test]
    public function itConstructorWithAllProperties(): void
    {
        $location = new Location(RelativePath::fromString('src/Service/UserService.php'), 42);
        $source = DeclarationPath::of(SymbolPath::fromClassFqn('App\Service\UserService'), RelativePath::fromString('src/Service/UserService.php'), DeclarationOrdinal::fromRank(0));
        $target = new LogicalClassPath(SymbolPath::fromClassFqn('App\Repository\UserRepository'));
        $dependency = Dependency::ofKind(
            source: $source,
            target: $target,
            type: DependencyType::New_,
            location: $location,
        );

        self::assertSame($source, $dependency->source);
        self::assertSame($target, $dependency->target);
        self::assertSame(DependencyType::New_, $dependency->type);
        self::assertSame($location, $dependency->location);
    }

    #[DataProvider('strongCouplingDataProvider')]
    #[Test]
    public function itIsStrongCoupling(DependencyType $type, bool $expectedIsStrongCoupling): void
    {
        $dependency = $this->dependency('App\Service\UserService', 'App\Repository\UserRepository', $type, new Location(RelativePath::fromString('test.php')));

        self::assertSame($expectedIsStrongCoupling, $dependency->isStrongCoupling());
    }

    /**
     * @return iterable<string, array{DependencyType, bool}>
     */
    public static function strongCouplingDataProvider(): iterable
    {
        yield 'extends is strong' => [DependencyType::Extends, true];
        yield 'implements is strong' => [DependencyType::Implements, true];
        yield 'trait use is strong' => [DependencyType::TraitUse, true];
        yield 'new is not strong' => [DependencyType::New_, false];
        yield 'static call is not strong' => [DependencyType::StaticCall, false];
        yield 'type hint is not strong' => [DependencyType::TypeHint, false];
        yield 'attribute is not strong' => [DependencyType::Attribute, false];
        yield 'attribute argument is not strong' => [DependencyType::AttributeArgument, false];
        yield 'docblock is not strong' => [DependencyType::Docblock, false];
    }

    #[DataProvider('toStringDataProvider')]
    #[Test]
    public function itToString(
        string $sourceClass,
        string $targetClass,
        DependencyType $type,
        Location $location,
        string $expected,
    ): void {
        $dependency = $this->dependency($sourceClass, $targetClass, $type, $location);

        self::assertSame($expected, $dependency->toString());
    }

    /**
     * @return iterable<string, array{string, string, DependencyType, Location, string}>
     */
    public static function toStringDataProvider(): iterable
    {
        yield 'documented type' => [
            'App\OrderList',
            'App\Order',
            DependencyType::Docblock,
            new Location(RelativePath::fromString('src/OrderList.php'), 7),
            'App\OrderList references in PHPDoc App\Order at src/OrderList.php:7',
        ];

        yield 'new dependency with line' => [
            'App\Service\UserService',
            'App\Repository\UserRepository',
            DependencyType::New_,
            new Location(RelativePath::fromString('src/Service/UserService.php'), 42),
            'App\Service\UserService instantiates App\Repository\UserRepository at src/Service/UserService.php:42',
        ];

        yield 'extends dependency' => [
            'App\Service\UserService',
            'App\Service\BaseService',
            DependencyType::Extends,
            new Location(RelativePath::fromString('src/Service/UserService.php'), 10),
            'App\Service\UserService extends class App\Service\BaseService at src/Service/UserService.php:10',
        ];

        yield 'implements dependency' => [
            'App\Service\UserService',
            'App\Contract\ServiceInterface',
            DependencyType::Implements,
            new Location(RelativePath::fromString('src/Service/UserService.php'), 8),
            'App\Service\UserService implements interface App\Contract\ServiceInterface at src/Service/UserService.php:8',
        ];

        yield 'dependency without line' => [
            'App\Model\User',
            'App\Trait\Timestampable',
            DependencyType::TraitUse,
            new Location(RelativePath::fromString('src/Model/User.php')),
            'App\Model\User uses trait App\Trait\Timestampable at src/Model/User.php',
        ];

        yield 'attribute argument dependency' => [
            'App\Entity\User',
            'App\Repository\UserRepository',
            DependencyType::AttributeArgument,
            new Location(RelativePath::fromString('src/Entity/User.php'), 7),
            'App\Entity\User uses in attribute argument App\Repository\UserRepository at src/Entity/User.php:7',
        ];
    }

    #[Test]
    public function itRefusesAWriteToAConstructedDependency(): void
    {
        $dependency = $this->dependency('Source', 'Target', DependencyType::New_, new Location(RelativePath::fromString('test.php')));

        self::expectException(Error::class);
        self::expectExceptionMessage('Cannot modify readonly property');

        // @phpstan-ignore assign.propertyProtectedSet
        $dependency->type = DependencyType::Extends;
    }

    #[Test]
    public function itRewritesLogicalEndpointsWithoutChangingTheExactSource(): void
    {
        $dependency = $this->dependency('App\\HTTP\\Source', 'Vendor\\HTTP\\Target', DependencyType::New_, new Location(RelativePath::fromString('test.php')));
        $rewritten = $dependency->withLogicalEndpoints(
            new LogicalClassPath(SymbolPath::fromClassFqn('App\\Http\\Source')),
            new LogicalClassPath(SymbolPath::fromClassFqn('Vendor\\Http\\Target')),
        );

        self::assertSame($dependency->source, $rewritten->source);
        self::assertSame('App\\Http\\Source', $rewritten->sourceLogical()->toString());
        self::assertSame('Vendor\\Http\\Target', $rewritten->targetLogical()->toString());
        self::assertSame($dependency->type, $rewritten->type);
        self::assertSame($dependency->location, $rewritten->location);
    }

    private function dependency(string $source, string $target, DependencyType $type, Location $location): Dependency
    {
        return Dependency::ofKind(
            DeclarationPath::of(SymbolPath::fromClassFqn($source), $location->file ?? RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0)),
            new LogicalClassPath(SymbolPath::fromClassFqn($target)),
            $type,
            $location,
        );
    }
}
