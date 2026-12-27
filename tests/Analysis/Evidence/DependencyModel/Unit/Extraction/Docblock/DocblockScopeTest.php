<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\DependencyModel\Unit\Extraction\Docblock;

use PhpParser\Comment\Doc;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Docblock\DocblockScope;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;

#[CoversClass(DependencyVisitor::class)]
#[CoversClass(DocblockScope::class)]
final class DocblockScopeTest extends TestCase
{
    #[Test]
    public function itResolvesSitesOnEntryEvenWhenNoOneReadsTheImportResult(): void
    {
        $scope = new DocblockScope(DocumentedTypeSyntaxFactory::create());
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse(<<<'PHP'
            <?php
            use Vendor\Model as Alias;
            /** @return Alias|Alias|T */
            /** @template T */
            class Owner {}
            PHP) ?? [];
        $scope->enter($ast[0]);
        $scope->leave($ast[0]);
        $sites = $scope->enter($ast[1]);
        $scope->leave($ast[1]);
        $scope->reset();

        self::assertSame([['Vendor\Model', 3], ['Vendor\Model', 3]], $sites);
    }

    #[Test]
    public function itLetsOnlyClassImportsOverridePseudoTypesWithinTheirNamespace(): void
    {
        $source = <<<'PHP'
            <?php
            namespace App;
            use Vendor\Resource;
            use Vendor\{Double, Amount as Number, function f as Scalar, const C as Real};
            /** @return resource|Double|Number|Scalar|Real */
            class A {
                /** @template Resource
                 * @return Resource
                 */
                function shadowed() {}
            }
            namespace Other;
            /** @return Resource|Double|Number */
            class B {}
            PHP;
        self::assertSame([
            'App\A docblock Vendor\Resource:5',
            'App\A docblock Vendor\Double:5',
            'App\A docblock Vendor\Amount:5',
        ], $this->extract($source, new DependencyVisitor(DocumentedTypeSyntaxFactory::create())));
    }

    #[Test]
    public function itDistinguishesMentionedAndSwallowedTemplatesDuringRecovery(): void
    {
        $source = <<<'PHP'
            <?php
            use Vendor\Model as Alias;
            /** See @template for details.
             * @property Broken
             */
            class Plain {
                /** @return Alias */ function first() {}
            }
            /** @phpstan-type Broken array<
             *    @template Alias
             */
            class Uncertain {
                /** @return Alias|\Known */ function second() {}
            }
            PHP;
        foreach ([$source, str_replace("\n", "\r\n", $source)] as $text) {
            self::assertSame([
                'Plain docblock Vendor\Model:7',
                'Uncertain docblock Known:13',
            ], $this->extract($text, new DependencyVisitor(DocumentedTypeSyntaxFactory::create())));
        }
    }

    #[Test]
    public function itLimitsAmbiguityAfterExpensiveParsingToScopesWithPossibleBinders(): void
    {
        $type = str_repeat('Box<T of ', 12) . 'Leaf' . str_repeat('>', 12);
        $source = <<<PHP
            <?php
            use Vendor\Model as Alias;
            /** @return $type */
            class Plain {
                /** @return Alias */ function first() {}
            }
            /**
             * @return $type
             * @template Alias
             */
            class Uncertain {
                /** @return Alias|\Known */ function second() {}
            }
            /** @return Alias */ class Next {}
            PHP;
        self::assertSame([
            'Plain docblock Vendor\Model:5',
            'Uncertain docblock Known:12',
            'Next docblock Vendor\Model:14',
        ], $this->extract($source, new DependencyVisitor(DocumentedTypeSyntaxFactory::create())));
    }

    #[Test]
    public function itResolvesImportsAtEachSiteAndResetsBetweenBlocksAndFiles(): void
    {
        $visitor = new DependencyVisitor(DocumentedTypeSyntaxFactory::create());
        $source = <<<'PHP'
            <?php
            namespace App {
                /** @return Alias */ class Before {}
                use Vendor\{Model as Alias, function f as Func, const C as Key};
                /** @return alias|Alias\Child|ALIAS */ class After {
                    /** @return Func|Key|namespace\Alias|\Alias */ function run(Alias $x) {}
                }
            }
            namespace App { /** @return Alias */ class Again {} }
            namespace { use GlobalModel as Alias; /** @return Alias */ class Last {} }
            PHP;
        self::assertSame([
            'App\Before docblock App\Alias:3',
            'App\After docblock Vendor\Model:5',
            'App\After docblock Vendor\Model\Child:5',
            'App\After docblock Vendor\Model:5',
            'App\After docblock App\Func:6',
            'App\After docblock App\Key:6',
            'App\After docblock App\Alias:6',
            'App\After docblock Alias:6',
            'App\After type_hint Vendor\Model:6',
            'App\Again docblock App\Alias:9',
            'Last docblock GlobalModel:10',
        ], $this->extract($source, $visitor));

        foreach (['First', 'Other'] as $name) {
            self::assertSame(["Owner docblock $name:1"], $this->extract(
                "<?php use $name as Alias; /** @return Alias */ class Owner {}",
                $visitor,
                "$name.php",
            ));
        }
    }

    #[Test]
    public function itShadowsImportsAcrossBlocksEvenWhenPublicationFailsAndRestoresOnLeave(): void
    {
        $source = <<<'PHP'
            <?php
            namespace App;
            use Vendor\Item as T;
            use Vendor\Other as Local;
            /** @return T|Shape|Local|Remote|t|T\Child|\Local */
            /**
             * @template T of Lost
             * @phpstan-type Shape array{item: Lost}
             * @phpstan-import-type Remote from Provider as Local
             * @property Broken
             */
            class Owner {
                /** @return T|Shape|Local|Visible */ function read() {}
                /** @template Unknown of */
                function broken() {
                    /** @var Unknown|NeverGuess|T|Local|\Explicit|namespace\Qualified */ $x = new Native();
                }
                /** @return Unknown */ function restored() {}
            }
            /** @return T|Local */ class Next {}
            PHP;
        self::assertSame([
            'App\Owner docblock App\Remote:5',
            'App\Owner docblock Vendor\Item:5',
            'App\Owner docblock Vendor\Item\Child:5',
            'App\Owner docblock Local:5',
            'App\Owner docblock App\Visible:13',
            'App\Owner docblock Explicit:16',
            'App\Owner docblock App\Qualified:16',
            'App\Owner new App\Native:16',
            'App\Owner docblock App\Unknown:18',
            'App\Next docblock Vendor\Item:20',
            'App\Next docblock Vendor\Other:20',
        ], $this->extract($source));
    }

    #[Test]
    public function itDoesNotGuessAnImportAfterLosingABinder(): void
    {
        $source = <<<'PHP'
            <?php
            use External\Thing as T;
            /** @phpstan-import-type Remote from Provider as */
            class Broken {
                /** @return T|Unknown|\Known */ function test(T $t) {}
            }
            /** @return T */ class Healthy {}
            PHP;
        self::assertSame([
            'Broken docblock Known:5',
            'Broken type_hint External\Thing:5',
            'Healthy docblock External\Thing:7',
        ], $this->extract($source));
    }

    #[Test]
    public function itKeepsLostBindingsUnknownAfterLaterValidBlocksUntilTheNodeEnds(): void
    {
        $source = <<<'PHP'
            <?php
            use Vendor\Item as T;
            class Owner {
                /** @return T|U|\Explicit */
                /** @template Missing of */
                /** @template U */
                function broken() {
                    /** @var T|U|\Qualified */ $v = null;
                }
                /** @return T|U */ function healthy() {}
            }
            PHP;
        self::assertSame([
            'Owner docblock Explicit:4',
            'Owner docblock Qualified:8',
            'Owner docblock Vendor\Item:10',
            'Owner docblock U:10',
        ], $this->extract($source));
    }

    #[Test]
    public function itIgnoresTrailingCommentsAndEmptyStatements(): void
    {
        $source = <<<'PHP'
            <?php
            class Owner {
                function run() {
                    /** @var EmptyStatement */ ;
                    /** @var Attached */ $value = null;
                    /** @var Trailing */
                }
                /** @var Leftover */
            }
            PHP;
        self::assertSame(['Owner docblock Attached:5'], $this->extract($source));
    }

    #[Test]
    public function itKeepsSignatureAndNodeBindingsLocalAndPreservesRepeatedSites(): void
    {
        $source = <<<'PHP'
            <?php
            /** @psalm-template ClassT of Ignored */
            /** @phpstan-type Alias array{a: Lost} */
            /** @method M make<M of Bound>(M $x) */
            class Owner {
                /** @return T|Alias|ClassT|M|Owner|\Owner */
                /** @template T */
                /** @template T */
                function outer() {
                    $f = /** @template U */ function () {
                        /** @var T|U|M */ $v = null;
                    };
                    /** @var T|U|U */ $v = null;
                }
                /** @return T */ function next() {}
            }
            PHP;
        self::assertSame([
            'Owner docblock Bound:4',
            'Owner docblock M:6',
            'Owner docblock M:11',
            'Owner docblock U:13',
            'Owner docblock U:13',
            'Owner docblock T:15',
        ], $this->extract($source));
    }

    #[Test]
    public function itUsesNamedOwnersAndSuspendsDocumentationInsideFunctionsAndAnonymousClasses(): void
    {
        $source = <<<'PHP'
            <?php
            /** @return Lost */ namespace N;
            /** @return Lost */ function free() { /** @var Lost */ $x = 1; }
            $fn = /** @return Lost */ fn() => 1;
            /** @return Face */ interface Port {}
            /** @return Value */ enum Kind {}
            /** @return Shared */ trait Mix {}
            /** @template T */ class Host {
                /** @use Mix<Arg> */ use Mix;
                public function __construct(/** @var Promoted */ public array $v) {}
                public string $p { /** @return Hook */ get => ''; }
                function run() {
                    /** @return Lost */ function inside() { /** @var Lost */ $i = 1; }
                    /** @var Statement */ $a = new class {
                        /** @return Lost */ function inner() {
                            /** @var Lost */ $b = new class { /** @var Lost */ public $p; };
                            /** @return T */ class Nested {}
                            /** @var Lost */ $c = 1;
                        }
                    };
                    $f = /** @return Arrow|T */ fn() => 1;
                    /* @var Lost */ $i = 1;
                }
            }
            PHP;
        self::assertSame([
            'N\Port docblock N\Face:5',
            'N\Kind implements UnitEnum:6',
            'N\Kind docblock N\Value:6',
            'N\Mix docblock N\Shared:7',
            'N\Nested docblock N\T:17',
            'N\Host docblock N\Mix:9',
            'N\Host docblock N\Arg:9',
            'N\Host trait_use N\Mix:9',
            'N\Host docblock N\Promoted:10',
            'N\Host docblock N\Hook:11',
            'N\Host docblock N\Statement:14',
            'N\Host docblock N\Arrow:21',
        ], $this->extract($source));
    }

    #[Test]
    public function itRecordsDocumentationOutsideTheNativeAttributeArgumentFlag(): void
    {
        $source = <<<'PHP'
            <?php
            #[Mark(static function (Param $p) {
                /** @var Documented */ $x = new Native();
                $f = /** @return Result */ #[Nested(Arg::class)] fn(): Ret => null;
            })]
            class Host {}
            PHP;
        self::assertSame([
            'Host attribute Mark:2',
            'Host attribute_argument Param:2',
            'Host docblock Documented:3',
            'Host attribute_argument Native:3',
            'Host docblock Result:4',
            'Host attribute Nested:4',
            'Host attribute_argument Ret:4',
            'Host attribute_argument Arg:4',
        ], $this->extract($source));
    }

    #[Test]
    public function itClearsTheNamespaceAndImportsAfterInterruptedTraversal(): void
    {
        $syntax = DocumentedTypeSyntaxFactory::create();
        $visitor = new DependencyVisitor($syntax);
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php namespace Previous; use Vendor\Model as Alias;') ?? [];
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $visitor->beginFile(RelativePath::fromString('Previous.php'), $registrar->index());
        self::assertInstanceOf(Namespace_::class, $ast[0]);
        $visitor->enterNode($ast[0]);
        $visitor->enterNode($ast[0]->stmts[0]);
        self::assertSame('Vendor\Model', $syntax->resolve('Alias'));
        self::assertSame('Previous\LocalType', $syntax->resolve('LocalType'));

        self::assertSame(
            ['Next docblock Alias:1', 'Next docblock LocalType:1'],
            $this->extract('<?php /** @return Alias|LocalType */ class Next {}', $visitor),
        );
    }

    #[Test]
    public function itClaimsOnlyPositionedCommentsAndResetsAfterInterruptedTraversal(): void
    {
        $visitor = new DependencyVisitor(DocumentedTypeSyntaxFactory::create());
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php /** @template T */ class Open {}') ?? [];
        $registrar->beforeTraverse($ast);
        $visitor->beginFile(RelativePath::fromString('Open.php'), $registrar->index());
        $visitor->enterNode($ast[0]);
        self::assertSame(['Next docblock T:1'], $this->extract('<?php /** @return T */ class Next {}', $visitor));

        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php class A { public $p; }') ?? [];
        $doc = new Doc('/** @return Hit */', 1, 0);
        $ast[0]->setAttribute('comments', [$doc, new Doc('/** @return Missing */'), new Doc('/** @return Zero */', 0, 7)]);
        self::assertInstanceOf(\PhpParser\Node\Stmt\Class_::class, $ast[0]);
        $ast[0]->stmts[0]->setAttribute('comments', [$doc]);
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $visitor->beginFile(RelativePath::fromString('A.php'), $registrar->index());
        (new NodeTraverser($registrar, $visitor))->traverse($ast);
        self::assertCount(1, $visitor->dependencies());
        self::assertSame('Hit', $visitor->dependencies()[0]->targetLogical()->toString());
    }

    /** @return list<string> */
    private function extract(string $source, ?DependencyVisitor $visitor = null, string $file = 'Example.php'): array
    {
        $visitor ??= new DependencyVisitor(DocumentedTypeSyntaxFactory::create());
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
        NameResolution::resolve($ast);
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $visitor->beginFile(RelativePath::fromString($file), $registrar->index());
        (new NodeTraverser($registrar, $visitor))->traverse($ast);
        $actual = [];
        foreach ($visitor->dependencies() as $edge) {
            $actual[] = $edge->sourceLogical()->toString() . ' ' . $edge->type->value . ' ' . $edge->targetLogical()->toString() . ':' . $edge->location->line();
        }

        return $actual;
    }
}
