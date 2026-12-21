<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract;

/**
 * Enumerates all possible types of dependencies between classes/types.
 *
 * Each dependency type represents a specific way one class can reference another.
 * This classification is used for accurate coupling analysis.
 */
enum DependencyType: string
{
    /**
     * Class extends another class.
     * Example: class Foo extends Bar {}
     */
    case Extends = 'extends';

    /**
     * Class implements an interface.
     * Example: class Foo implements BarInterface {}
     */
    case Implements = 'implements';

    /**
     * Trait use inside a class.
     * Example: class Foo { use BarTrait; }
     */
    case TraitUse = 'trait_use';

    /**
     * Object instantiation.
     * Example: new Foo()
     */
    case New_ = 'new';

    /**
     * Static method call.
     * Example: Foo::bar()
     */
    case StaticCall = 'static_call';

    /**
     * Static property access.
     * Example: Foo::$bar
     */
    case StaticPropertyFetch = 'static_property_fetch';

    /**
     * Class constant access.
     * Example: Foo::BAR
     */
    case ClassConstFetch = 'class_const_fetch';

    /**
     * Type hint in parameter, return type, or property.
     * Example: function foo(Bar $bar): Baz {}
     */
    case TypeHint = 'type_hint';

    /**
     * Catch block exception type.
     * Example: catch (FooException $e) {}
     */
    case Catch_ = 'catch';

    /**
     * Instanceof check.
     * Example: $x instanceof Foo
     */
    case Instanceof_ = 'instanceof';

    /**
     * PHP 8 Attribute usage.
     * Example: #[Foo]
     */
    case Attribute = 'attribute';

    /**
     * Class reference inside an attribute's arguments, whatever expression
     * spells it: a class constant, an enum case, `new`, or a closure body or
     * signature. The attribute's own name stays {@see self::Attribute}.
     * Example: #[Entity(repositoryClass: FooRepository::class)]
     */
    case AttributeArgument = 'attribute_argument';

    /**
     * Typed property declaration.
     * Example: private Foo $bar;
     */
    case PropertyType = 'property_type';

    /**
     * Typed class constant declaration.
     * Example: public const Foo VALUE = ...;
     */
    case ConstantType = 'constant_type';

    /** A class name in a documented type, located at the tag line. */
    case Docblock = 'docblock';

    /**
     * Returns human-readable description of the dependency type.
     */
    public function description(): string
    {
        return match ($this) {
            self::Extends => 'extends class',
            self::Implements => 'implements interface',
            self::TraitUse => 'uses trait',
            self::TypeHint => 'uses as type hint',
            self::Attribute => 'uses attribute',
            self::PropertyType => 'uses as property type',
            self::ConstantType => 'uses as class constant type',
            self::Docblock => 'references in PHPDoc',
            default => self::expressionDescription($this),
        };
    }

    /**
     * @param self::New_|self::StaticCall|self::StaticPropertyFetch|self::ClassConstFetch|self::Catch_|self::Instanceof_|self::AttributeArgument $type
     */
    private static function expressionDescription(self $type): string
    {
        return match ($type) {
            self::New_ => 'instantiates',
            self::StaticCall => 'calls static method',
            self::StaticPropertyFetch => 'accesses static property',
            self::ClassConstFetch => 'accesses class constant',
            self::Catch_ => 'catches exception',
            self::Instanceof_ => 'checks instanceof',
            self::AttributeArgument => 'uses in attribute argument',
        };
    }

    /**
     * Returns true if this dependency type creates a strong coupling.
     *
     * Strong coupling includes inheritance and trait use, which are
     * harder to change than other dependency types.
     */
    public function isStrongCoupling(): bool
    {
        return match ($this) {
            self::Extends, self::Implements, self::TraitUse => true,
            default => false,
        };
    }
}
