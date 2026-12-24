<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Unit\UnusedPrivate;

use Generator;
use LogicException;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\MemberReference\LiteralCallableUse;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\MemberReference\OwnClassReference;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\MemberReference\OwnMemberText;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\TraitUsageResolver;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\UnusedPrivateClassData;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\UnusedPrivateVisitor;
use Qualimetrix\Core\Ast\CaptureMarking;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Ast\OwnObjectVariables;
use Qualimetrix\Core\Ast\VariableScope\LocalScope;

#[CoversClass(OwnClassReference::class)]
#[CoversClass(OwnMemberText::class)]
#[CoversClass(OwnObjectVariables::class)]
#[CoversClass(LiteralCallableUse::class)]
#[CoversClass(LocalScope::class)]
#[CoversClass(UnusedPrivateVisitor::class)]
#[CoversClass(TraitUsageResolver::class)]
final class UnusedPrivateStaticallyDecidableFormsTest extends TestCase
{
    /** @return Generator<string, array{string, string}> member kind and the body of use_() */
    public static function provideUsedForms(): Generator
    {
        $forms = [
            'p' => [
                'nullsafe property' => 'return $this?->p;',
                'literal dynamic property' => 'return $this->{"p"};',
                'literal dynamic property element' => 'return $this->{"p"}[0];',
                'literal dynamic static property' => 'return self::${"p"};',
                'static property through $this' => 'return $this::$p;',
                'self-typed parameter' => 'return $o->p;',
                'nullsafe on self-typed parameter' => 'return $o?->p;',
                'nullable self parameter' => 'return $n->p;',
                'self-or-null parameter' => 'return $u->p;',
                'own-name parameter' => 'return $w->p;',
                'new self' => 'return (new self)->p;',
                'new static' => 'return (new static)->p;',
                'clone of $this' => 'return (clone $this)->p;',
                'self-typed parameter, a closure writes its own variable' => '$cb = function ($o) { $o = null; }; $cb2 = function () { $o = 1; }; return $o->p;',
                'self-typed parameter, an arrow function writes its own copy' => '$cb = fn() => $o = null; return $o->p;',
                'self-typed parameter, a nested function writes its own variable' => 'function inner() { $o = null; } return $o->p;',
                'local assigned $this once' => '$self = $this; return $self->p;',
                'local assigned $this once, read in a later branch' => '$self = $this; if ($name) { return $self->p; } return 1;',
                'local assigned $this, captured by value in a closure' => '$self = $this; return function () use ($self) { return $self->p; };',
                'local assigned $this, read in an arrow function' => '$self = $this; return fn() => $self->p;',
                'self-typed parameter read in an arrow function' => 'return fn() => $o->p;',
                'self-typed parameter captured by value in a closure' => 'return function () use ($o) { return $o->p; };',
            ],
            'h' => [
                'nullsafe call' => 'return $this?->h();',
                'nullsafe first-class callable' => 'return $this?->h(...);',
                'nullsafe call on new self' => 'return (new self)?->h();',
                'local assigned $this once' => '$self = $this; return $self->h();',
                'callable array on a local assigned $this' => '$self = $this; return [$self, "h"];',
                'literal dynamic method' => 'return $this->{"h"}();',
                'static call through $this' => 'return $this::h();',
                'self-typed parameter' => 'return $o->h();',
                'nullsafe on self-typed parameter' => 'return $o?->h();',
                'clone of $this' => 'return (clone $this)->h();',
                'integer keys' => 'return [0 => $this, 1 => "h"];',
                'integer keys in reverse order' => 'return [1 => "h", 0 => $this];',
                'get_class($this) callable' => 'return [get_class($this), "h"];',
                'fully qualified get_class($this) callable' => 'return [\\get_class($this), "h"];',
                'get_called_class() callable' => 'return [get_called_class(), "h"];',
                'concatenated class name callable' => 'return self::class . "::h";',
                'ReflectionMethod with object' => 'return new \ReflectionMethod($this, "h");',
                'ReflectionMethod with class name' => 'return new \ReflectionMethod(self::class, "h");',
                'ReflectionMethod with concatenated name' => 'return new \ReflectionMethod(self::class . "::h");',
                'ReflectionMethod with named arguments' => 'return new \ReflectionMethod(method: "h", objectOrMethod: $this);',
                'ReflectionMethod in another letter case' => 'return new \reflectionmethod($this, "h");',
                'get_class through the pipe' => 'return [$this |> get_class(...), "h"];',
                'get_class capture called at once' => 'return [(get_class(...))($this), "h"];',
                'get_class with a named argument' => 'return [get_class(object: $this), "h"];',
                'get_class of a self-typed parameter' => 'return [get_class($o), "h"];',
                'class name of a self-typed parameter' => 'return [$o::class, "h"];',
                'numeric string keys' => 'return ["0" => $this, "1" => "h"];',
                'conditional owner' => 'return [$name ? $this : self::class, "h"];',
                'conditional self-typed parameter' => 'return [$name ? $z : $o, "h"];',
                'own name string and member text' => 'return "self" . "::h";',
                'qualified own name string and member text' => 'return "App\\\\Own" . "::h";',
            ],
            'C' => [
                'constant through $this' => 'return $this::C;',
                'literal dynamic constant' => 'return self::{"C"};',
                'self-typed parameter' => 'return $o::C;',
                'constant() with self text' => 'return constant("self::C");',
                'constant() with own class name text' => 'return constant(self::class . "::C");',
                'constant() with qualified own name' => 'return constant("App\\\\Own::C");',
                'qualified constant()' => 'return \constant("static::C");',
                'constant() with own name string and member text' => 'return constant("self" . "::C");',
                'constant() with a named argument' => 'return constant(name: "self::C");',
            ],
        ];

        foreach ($forms as $member => $bodies) {
            foreach ($bodies as $label => $body) {
                yield "$member: $label" => [$member, $body];
            }
        }
    }

    #[Test]
    #[DataProvider('provideUsedForms')]
    public function itCountsStaticallyDecidableFormsAsUse(string $member, string $body): void
    {
        $class = $this->analyse($member, $body);

        self::assertSame([], $class->getUnusedMethods() + $class->getUnusedProperties() + $class->getUnusedConstants());
    }

    /** @return Generator<string, array{string, string}> */
    public static function provideForms(): Generator
    {
        yield 'parameter typed with another class' => ['h', 'return [$z, "h"];'];
        yield 'self-typed parameter rebound through a by-reference closure use' => ['h', '$cb = function () use (&$o) { $o = null; }; return [$o, "h"];'];
        yield 'reassigned self-typed parameter' => ['h', '$o = $this->other(); return [$o, "h"];'];
        yield 'self-typed parameter assigned by foreach' => ['h', 'foreach ($list as $o) {} return [$o, "h"];'];
        yield 'self-typed parameter destructured' => ['h', '[$o] = $list; return [$o, "h"];'];
        yield 'callable array with a foreign class' => ['h', 'return [\Other::class, "h"];'];
        yield 'callable array with three integer keys' => ['h', 'return [0 => $this, 1 => "h", 2 => 1];'];
        yield 'callable array with a duplicated key' => ['h', 'return [0 => $this, 0 => "h"];'];
        yield 'get_class of a foreign object' => ['h', 'return [get_class($z), "h"];'];
        yield 'ReflectionMethod with a foreign object' => ['h', 'return new \ReflectionMethod($z, "h");'];
        yield 'constant() of a foreign class' => ['C', 'return constant("Other::C");'];
        yield 'namespace-relative get_class is another function' => ['h', 'return [namespace\\get_class($this), "h"];'];
        yield 'namespace-relative constant() is another function' => ['C', 'return namespace\\constant("self::C");'];
        yield 'unqualified ReflectionMethod in a namespace is another class' => ['h', 'return new ReflectionMethod($this, "h");'];
        yield 'ReflectionMethod with named arguments and a foreign object' => ['h', 'return new \ReflectionMethod(objectOrMethod: $z, method: "h");'];
        yield 'get_class of a foreign object through the pipe' => ['h', 'return [$z |> get_class(...), "h"];'];
        yield 'get_class with an argument of another name' => ['h', 'return [get_class(value: $this), "h"];'];
        yield 'numeric string keys beyond a pair' => ['h', 'return ["0" => $this, "2" => "h"];'];
        yield 'conditional between foreign owners' => ['h', 'return [$name ? $z : \Other::class, "h"];'];
        yield 'untyped variable' => ['h', 'return [$q, "h"];'];
        yield 'dynamic non-literal name' => ['p', 'return $this->{$name};'];
        yield 'local reassigned after $this' => ['h', '$self = $this; $self = $z; return [$self, "h"];'];
        yield 'local a closure rebinds' => ['h', '$self = $this; return function () use ($self) { $self = new \stdClass(); return [$self, "h"]; };'];
        yield 'local a closure does not import' => ['h', '$self = $this; return function () { return [$self, "h"]; };'];
        yield 'closure parameter shadowing a self-typed parameter' => ['h', 'return function ($o) { return [$o, "h"]; };'];
    }

    #[Test]
    #[DataProvider('provideForms')]
    public function itKeepsReportingWhenTheFormNamesAnotherReceiver(string $member, string $body): void
    {
        $class = $this->analyse($member, $body);

        $unused = array_merge(
            array_keys($class->getUnusedMethods()),
            array_keys($class->getUnusedProperties()),
            array_keys($class->getUnusedConstants()),
        );
        self::assertContains($member, $unused);
    }

    /** @return Generator<string, array{string}> the body of a method of a trait the class uses */
    public static function provideTraitForms(): Generator
    {
        yield 'callable array on $this' => ['return [$this, "h"];'];
        yield 'callable array on self::class' => ['return [self::class, "h"];'];
        yield 'callable text as an argument' => ['return array_map("self::h", []);'];
        yield 'concatenated callable text' => ['return self::class . "::h";'];
        yield 'ReflectionMethod' => ['return new \\ReflectionMethod($this, "h");'];
        yield 'self-typed parameter' => ['return $o->h();'];
        yield 'local assigned $this once' => ['$self = $this; return [$self, "h"];'];
        yield 'self-typed parameter of an arrow function' => ['return fn(self $p) => $p->h();'];
        yield 'local assigned new self in a closure' => ['return function () { $s = new self(); return $s->h(); };'];
        yield 'self-typed parameter read in an arrow function' => ['return fn() => $o->h();'];
    }

    /** @return Generator<string, array{string}> the body of a method of a trait the class uses */
    public static function provideForeignTraitForms(): Generator
    {
        yield 'closure parameter shadowing a self-typed parameter' => ['return function (\\stdClass $o) { return [$o, "h"]; };'];
        yield 'variable a closure does not import' => ['$self = $this; return function () { return [$self, "h"]; };'];
        yield '$this of an anonymous class' => ['return new class { public function m() { return [$this, "h"]; } };'];
    }

    #[Test]
    public function itReadsTheParameterDefaultsOfASameFileTraitMethod(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
trait Helps {
    public function help($v = self::K) { return $v; }
}
class Own {
    use Helps;
    private const K = 1;
}
PHP;
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);
        $visitor = new UnusedPrivateVisitor();
        (new NodeTraverser($visitor))->traverse($ast);

        self::assertSame([], self::classesOf($visitor)[0]->getUnusedConstants());
    }

    #[Test]
    #[DataProvider('provideForeignTraitForms')]
    public function itKeepsReportingAForeignReceiverInASameFileTraitBody(string $body): void
    {
        self::assertArrayHasKey('h', $this->analyseTrait($body)->getUnusedMethods());
    }

    #[Test]
    #[DataProvider('provideTraitForms')]
    public function itCountsAUseInASameFileTraitBody(string $body): void
    {
        self::assertSame([], $this->analyseTrait($body)->getUnusedMethods());
    }

    /** @return list<UnusedPrivateClassData> */
    private static function classesOf(UnusedPrivateVisitor $visitor): array
    {
        return array_values(array_filter($visitor->getClassData(), static fn(UnusedPrivateClassData $data): bool => !$data->isTrait));
    }

    private function analyseTrait(string $body): UnusedPrivateClassData
    {
        $code = <<<PHP
<?php
namespace App;
trait Helps {
    public function help(self \$o) { $body }
}
class Own {
    use Helps;
    private function h() { return 1; }
}
PHP;
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);
        $visitor = new UnusedPrivateVisitor();
        (new NodeTraverser($visitor))->traverse($ast);
        $classes = self::classesOf($visitor);
        self::assertCount(1, $classes);

        return $classes[0];
    }

    private function analyse(string $member, string $body): UnusedPrivateClassData
    {
        $declaration = match ($member) {
            'p' => 'private $p = 1;',
            'h' => 'private function h() { return 1; }',
            'C' => 'private const C = 1;',
            default => throw new LogicException('Unknown member kind'),
        };
        $code = <<<PHP
<?php
namespace App;
class Own {
    $declaration
    public function use_(self \$o, ?self \$n, self|null \$u, Own \$w, \\stdClass \$z, array \$list = [], ?string \$name = null) { $body }
    public function other() { return \$this; }
}
PHP;
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);
        $visitor = new UnusedPrivateVisitor();
        (new NodeTraverser($visitor))->traverse($ast);
        $classes = self::classesOf($visitor);
        self::assertCount(1, $classes);

        return $classes[0];
    }
}
