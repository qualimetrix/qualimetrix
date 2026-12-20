<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\DependencyModel\Unit\Extraction\Docblock;

use PhpParser\Comment\Doc;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Nop;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DocumentedTypeSyntaxInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Docblock\DocumentedClassName;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Docblock\DocumentedTypes;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;

#[CoversClass(DocumentedTypes::class)]
#[CoversClass(DocumentedClassName::class)]
final class DocumentedTypesTest extends TestCase
{
    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('types')]
    public function itSelectsOnlyClassReferencesAtThePhysicalTagLine(string $tag, array $expected): void
    {
        $syntax = DocumentedTypeSyntaxFactory::create();
        $comment = new Doc("/** Summary\r\n * $tag\r\n */", 41, 12);
        [$bindings, $references] = self::parse($syntax, $comment);
        $syntax->observe(new Namespace_(new Name('App')));
        self::assertNotNull($bindings);
        $actual = [];
        foreach ($references as [$name, $line]) {
            $target = DocumentedClassName::resolve($name, $syntax, $bindings);
            if ($target !== null) {
                $actual[] = [$target, $line];
            }
        }
        self::assertSame(array_map(static fn(string $name): array => [$name, 42], $expected), $actual);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function types(): iterable
    {
        yield 'param' => ['@param list<Order> $items prose Mentions', ['App\Order']];
        yield 'typeless' => ['@param $items Mentions', []];
        yield 'return' => ['@return class-string<Unknown>', ['App\Unknown']];
        yield 'var' => ['@var ?Item[] $items', ['App\Item']];
        yield 'throws' => ['@throws \Failure|LocalFailure', ['Failure', 'App\LocalFailure']];
        foreach (['property', 'property-read', 'property-write'] as $name) {
            yield $name => ['@' . $name . ' Item $name', ['App\Item']];
        }
        yield 'method' => ['@method static Result find<T of Base>(T $x, Input $y = DefaultType::X) Prose', ['App\Result', 'App\Base', 'App\Input']];
        yield 'method template return' => ['@method T go<T of Foo>(T $x, $untyped)', ['App\Foo']];
        yield 'template' => ['@template T of Upper = DefaultType', ['App\Upper']];
        yield 'covariant' => ['@template-covariant T of Bound<T>', ['App\Bound']];
        yield 'contravariant' => ['@template-contravariant T super Lower', ['App\Lower']];
        foreach (['extends', 'implements', 'use'] as $name) {
            yield $name => ['@' . $name . ' Base<Arg>', ['App\Base', 'App\Arg']];
        }
        yield 'intersection and union' => ['@return (A&B)|C', ['App\A', 'App\B', 'App\C']];
        yield 'multiline' => ["@return array{\r\n *   Key: Foo,\r\n *   other: object{Label: Bar},\r\n *   ...<K, V>\r\n * }", ['App\Foo', 'App\Bar', 'App\K', 'App\V']];
        yield 'unsealed template' => ['@return array{...<K of Foo, K>}|K', ['App\Foo', 'App\K']];
        yield 'callable' => ['@return array{cb: callable<T of Base>(T, Arg): Result, other: T}', ['App\Base', 'App\Arg', 'App\Result', 'App\T']];
        yield 'conditional' => ['@return (A is B ? C : D)', ['App\A', 'App\B', 'App\C', 'App\D']];
        yield 'parameter conditional' => ['@return ($a is B ? C : D)', ['App\B', 'App\C', 'App\D']];
        yield 'offset and constant' => ['@return Values[Index]|Kind::VALUE', ['App\Values', 'App\Index', 'App\Kind']];
        yield 'map' => ['@return class-string-map<K of Bound, K>|K', ['App\Bound', 'App\K']];
        yield 'implicit map template' => ['@return class-string-map<K, Collection<K>>|K', ['App\Collection', 'App\K']];
        yield 'inline template' => ['@return Pair<K of Base, K>|K', ['App\Pair', 'App\Base', 'App\K']];
        yield 'literals' => ["@return 'text'|42|int<min, max>|max", ['App\max']];
        yield 'variance' => ['@return Box<covariant TItem, contravariant T, *>', ['App\Box', 'App\TItem', 'App\T']];
        yield 'pseudo' => ['@return non-empty-list<value-of<Dict>>|positive-int|array-key', ['App\Dict']];
        yield 'phpstan keywords' => ['@return number|empty|__stringandstringable|__stringnotstringable|\Vendor\Number', ['Vendor\Number']];
        yield 'new type' => ['@return new<Factory>|Vendor\NewThing', ['App\Factory', 'App\Vendor\NewThing']];
        yield 'qualified special' => ['@return \self|\STATIC|\parent|namespace\self|\Vendor\SelfReference', ['Vendor\SelfReference']];
        yield 'builtins' => ['@return mixed|never|void|bool|boolean|true|false|null|int|integer|float|double|real|string|array|object|iterable|list|scalar|numeric|resource|callable|self|parent|static|$this', []];
        yield 'unsupported' => ["@see Foo\r\n * @mixin Bar\r\n * @phpstan-return Baz\r\n * @psalm-property X \$x", []];
    }

    #[Test]
    public function itUsesPhysicalLinesAfterMultilineLiterals(): void
    {
        foreach (["\n", "\r\n"] as $eol) {
            $text = implode($eol, ['/**', ' * "first', ' * second"', ' * @return Target', ' */']);
            self::assertSame([[], [['Target', 14]]], self::parse(DocumentedTypeSyntaxFactory::create(), new Doc($text, 11)));
        }
    }

    #[Test]
    public function itWithholdsBindingsWhenAnAliasSwallowsATemplate(): void
    {
        $comment = new Doc("/**\n * @phpstan-type Broken array<\n * @template T\n */", 1);
        self::assertSame([null, []], self::parse(DocumentedTypeSyntaxFactory::create(), $comment));
    }

    #[Test]
    public function itSeparatesInvalidBlocksFromUnrecoverableBindings(): void
    {
        $syntax = DocumentedTypeSyntaxFactory::create();
        $known = new Doc("/**\n * @return Lost\n * @property Broken\n * @template T\n * @phpstan-import-type X from P as Y\n */", 1, 0);
        self::assertSame([['T' => true, 'Y' => true], []], self::parse($syntax, $known));
        self::assertSame([['Alias' => true], []], self::parse($syntax, new Doc("/** @return Lost\n * @phpstan-type Alias bad< */", 1, 0)));
        foreach (['@template T of', '@phpstan-import-type X from P as', '@phpstan-type'] as $broken) {
            self::assertSame([null, []], self::parse($syntax, new Doc("/** @return Lost\n * $broken */", 1, 0)));
        }
        self::assertSame([null, []], self::parse($syntax, new Doc('missing opening token', 1, 0)));
        self::assertSame([[], [['Kept', 9]]], self::parse($syntax, new Doc('/** @return Kept */', 9, 20)));
    }

    /** @return array{array<string, true>|null, list<array{string, int}>} */
    private static function parse(DocumentedTypeSyntaxInterface $syntax, Doc $comment): array
    {
        $syntax->reset();
        $node = new Nop(['comments' => [new Doc($comment->getText(), $comment->getStartLine(), 0)]]);
        $result = iterator_to_array(DocumentedTypes::parse($syntax, $node));

        return $result[0];
    }
}
