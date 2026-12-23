<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration\Collection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomCollector;
use Qualimetrix\Analysis\Evidence\Coupling\Rfc\RfcCollector;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\FileMeasurement\CompositeCollector;
use Qualimetrix\Analysis\Run\Collection\DeclarationTraversal;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;
use Qualimetrix\Infrastructure\Ast\PhpFileParser;
use SplFileInfo;

#[CoversClass(CompositeCollector::class)]
#[CoversClass(DeclarationTraversal::class)]
final class TraversalPathAgreementTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx-paths-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src', 0o777, true);
        file_put_contents($this->root . '/src/Dup.php', <<<'PHP'
            <?php

            namespace App;

            if (\PHP_VERSION_ID > 80000) {
                class Greeter implements Port
                {
                }
            } else {
                class Greeter implements Port
                {
                }
            }
            PHP);
    }

    protected function tearDown(): void
    {
        unlink($this->root . '/src/Dup.php');
        rmdir($this->root . '/src');
        rmdir($this->root);
    }

    #[Test]
    public function itDiscriminatesDuplicateDeclarationPaths(): void
    {
        $checkPath = $this->edgeSourcesFromCheckPath();

        self::assertSame([
            'declaration:class:App\Greeter@src/Dup.php',
            'declaration:class:App\Greeter@src/Dup.php#1',
        ], $checkPath, 'the check path must discriminate the two declarations');
        $file = new SplFileInfo($this->root . '/src/Dup.php');
        $path = PathFactory::published(AbsolutePath::fromString($file->getPathname()), $this->projectRoot());
        $previous = self::movement()->traverse($file, (string) file_get_contents($file->getPathname()), $path);
        self::assertSame($checkPath, self::canonicalSources($previous['dependencies']));
    }

    private static function movement(): DeclarationTraversal
    {
        return new DeclarationTraversal(new PhpFileParser(), new DependencyVisitor(DocumentedTypeSyntaxFactory::create()), new DeclarationRegistrarFactory());
    }

    #[Test]
    public function itPreservesOrderedNativeAndDocumentedOccurrencesOnEveryPath(): void
    {
        $source = <<<'PHP'
            <?php
            namespace App;
            use Vendor\Order as Item;
            /** @var Item */ trait Shared {}
            if ($flag) {
                /**
                 * @template T of Upper
                 * @template-covariant U of Bound
                 * @template-contravariant V super Lower
                 * @extends Base<T>
                 * @implements Port<U>
                 * @property Value $p
                 * @property-read Readable $r
                 * @property-write Writable $w
                 * @method Output find(Input $i)
                 */
                class Owner extends Base implements Port {
                    /** @use Shared<V> */ use Shared;
                    /**
                     * @param list<Item> $items
                     * @return class-string<Item>
                     * @throws Failure
                     */
                    function handle(array $items): Item { return new Item(); }
                }
            } else {
                /**
                 * @template Item of Lost
                 * @property Broken
                 */
                class Owner {
                    /** @return Item|Kept */ function read(): Item {}
                }
            }
            PHP;
        $file = new SplFileInfo($this->root . '/src/Dup.php');
        file_put_contents($file->getPathname(), $source);
        $path = PathFactory::published(AbsolutePath::fromString($file->getPathname()), $this->projectRoot());
        $collector = new CompositeCollector(
            [new LcomCollector(), new RfcCollector()],
            new DeclarationRegistrarFactory(),
            [],
            new DependencyVisitor(DocumentedTypeSyntaxFactory::create()),
        );
        foreach ([$collector, $collector->forDeclarations(static fn(string $source): bool => false)] as $mode) {
            $mode->reset();
            $mode->measureSource($source);
            $output = $mode->collect($file, (new PhpFileParser())->parseContent($file, $source), $path);
            self::assertEvidence($output->dependencies, $output->classLikeDeclarations);
        }
        $previous = self::movement()->traverse($file, $source, $path);
        self::assertEvidence($previous['dependencies'], $previous['declarations']);
    }

    /**
     * @param list<Dependency> $edges
     * @param list<ClassLikeDeclaration> $declarations
     */
    private static function assertEvidence(array $edges, array $declarations): void
    {
        $trait = 'declaration:class:App\Shared@src/Dup.php';
        $first = 'declaration:class:App\Owner@src/Dup.php';
        $second = $first . '#1';
        self::assertSame([
            [$trait, 'App\Shared', 'trait', false, false],
            [$first, 'App\Owner', 'class', false, false],
            [$second, 'App\Owner', 'class', false, false],
        ], array_map(static fn(ClassLikeDeclaration $fact): array => [
            $fact->declaration->toCanonical(), $fact->logical->symbolPath->toString(), $fact->type->value,
            $fact->declaresToString, $fact->aliasesTraitMethodAsToString,
        ], $declarations));

        $actual = [];
        foreach ($edges as $edge) {
            self::assertSame($edge->source->logical->toString(), $edge->sourceLogical()->toString());
            self::assertSame('src/Dup.php', $edge->location->file()?->value());
            self::assertNull($edge->attributeSite);
            self::assertFalse($edge->describesNestedAnonymousClass);
            self::assertFalse($edge->interfaceExtends);
            $actual[] = [$edge->source->toCanonical(), $edge->type->value, $edge->targetLogical()->toString(), $edge->location->line(), $edge->shape?->value];
        }
        self::assertSame([
            [$trait, 'docblock', 'Vendor\Order', 4, null],
            [$first, 'extends', 'App\Base', 17, null],
            [$first, 'implements', 'App\Port', 17, null],
            [$first, 'docblock', 'App\Upper', 7, null],
            [$first, 'docblock', 'App\Bound', 8, null],
            [$first, 'docblock', 'App\Lower', 9, null],
            [$first, 'docblock', 'App\Base', 10, null],
            [$first, 'docblock', 'App\Port', 11, null],
            [$first, 'docblock', 'App\Value', 12, null],
            [$first, 'docblock', 'App\Readable', 13, null],
            [$first, 'docblock', 'App\Writable', 14, null],
            [$first, 'docblock', 'App\Output', 15, null],
            [$first, 'docblock', 'App\Input', 15, null],
            [$first, 'docblock', 'App\Shared', 18, null],
            [$first, 'trait_use', 'App\Shared', 18, null],
            [$first, 'docblock', 'Vendor\Order', 20, null],
            [$first, 'docblock', 'Vendor\Order', 21, null],
            [$first, 'docblock', 'App\Failure', 22, null],
            [$first, 'type_hint', 'Vendor\Order', 24, 'single'],
            [$first, 'new', 'Vendor\Order', 24, null],
            [$second, 'docblock', 'App\Kept', 32, null],
            [$second, 'type_hint', 'Vendor\Order', 32, 'single'],
        ], $actual);
    }

    /** @return list<string> */
    private function edgeSourcesFromCheckPath(): array
    {
        $file = new SplFileInfo($this->root . '/src/Dup.php');
        $ast = (new PhpFileParser())->parseContent($file, (string) file_get_contents($file->getPathname()));
        $collector = new CompositeCollector([], new DeclarationRegistrarFactory(), [], new DependencyVisitor(DocumentedTypeSyntaxFactory::create()));

        return self::canonicalSources(
            $collector->collect($file, $ast, PathFactory::published(AbsolutePath::fromString($file->getPathname()), $this->projectRoot()))->dependencies,
        );
    }

    private function projectRoot(): AbsolutePath
    {
        // The graph path canonicalizes its root, and the temporary directory
        // lives behind a symlink on macOS: an uncanonicalized root would make
        // the two paths disagree about the file, not about the numbering.
        return AbsolutePath::fromString($this->root)->canonicalize();
    }

    /**
     * @param list<Dependency> $dependencies
     *
     * @return list<string>
     */
    private static function canonicalSources(array $dependencies): array
    {
        $sources = array_map(
            static fn(Dependency $dependency): string => $dependency->source->toCanonical(),
            $dependencies,
        );
        sort($sources);

        return $sources;
    }
}
