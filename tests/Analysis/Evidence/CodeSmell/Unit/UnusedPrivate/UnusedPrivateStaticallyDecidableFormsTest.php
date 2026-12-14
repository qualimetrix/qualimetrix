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
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\LiteralCallableUse;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\OwnClassReference;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\OwnMemberText;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\SameClassParameters;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\UnusedPrivateClassData;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\UnusedPrivateVisitor;
use Qualimetrix\Core\Ast\NameResolution;

#[CoversClass(OwnClassReference::class)]
#[CoversClass(OwnMemberText::class)]
#[CoversClass(SameClassParameters::class)]
#[CoversClass(LiteralCallableUse::class)]
#[CoversClass(UnusedPrivateVisitor::class)]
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
            ],
            'h' => [
                'nullsafe call' => 'return $this?->h();',
                'nullsafe first-class callable' => 'return $this?->h(...);',
                'nullsafe call on new self' => 'return (new self)?->h();',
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
            ],
            'C' => [
                'constant through $this' => 'return $this::C;',
                'literal dynamic constant' => 'return self::{"C"};',
                'self-typed parameter' => 'return $o::C;',
                'constant() with self text' => 'return constant("self::C");',
                'constant() with own class name text' => 'return constant(self::class . "::C");',
                'constant() with qualified own name' => 'return constant("App\\\\Own::C");',
                'qualified constant()' => 'return \constant("static::C");',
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
        yield 'parameter typed with another class' => ['p', 'return $z->p;'];
        yield 'reassigned self-typed parameter' => ['p', '$o = $this->other(); return $o->p;'];
        yield 'self-typed parameter assigned by foreach' => ['p', 'foreach ($list as $o) {} return $o->p;'];
        yield 'self-typed parameter destructured' => ['p', '[$o] = $list; return $o->p;'];
        yield 'callable array with a foreign class' => ['h', 'return [\Other::class, "h"];'];
        yield 'callable array with three integer keys' => ['h', 'return [0 => $this, 1 => "h", 2 => 1];'];
        yield 'callable array with a duplicated key' => ['h', 'return [0 => $this, 0 => "h"];'];
        yield 'get_class of a foreign object' => ['h', 'return [get_class($z), "h"];'];
        yield 'ReflectionMethod with a foreign object' => ['h', 'return new \ReflectionMethod($z, "h");'];
        yield 'constant() of a foreign class' => ['C', 'return constant("Other::C");'];
        yield 'namespace-relative get_class is another function' => ['h', 'return [namespace\\get_class($this), "h"];'];
        yield 'namespace-relative constant() is another function' => ['C', 'return namespace\\constant("self::C");'];
        yield 'nullsafe call on a foreign receiver' => ['h', 'return $z?->h();'];
        yield 'dynamic non-literal name' => ['p', 'return $this->{$name};'];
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
        $visitor = new UnusedPrivateVisitor();
        (new NodeTraverser($visitor))->traverse($ast);
        $classes = array_values($visitor->getClassData());
        self::assertCount(1, $classes);

        return $classes[0];
    }
}
