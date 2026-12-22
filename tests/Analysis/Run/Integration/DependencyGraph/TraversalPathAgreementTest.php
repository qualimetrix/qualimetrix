<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration\DependencyGraph;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomCollector;
use Qualimetrix\Analysis\Evidence\Coupling\Rfc\RfcCollector;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuild;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\FileMeasurement\CompositeCollector;
use Qualimetrix\Analysis\Run\Contract\Configuration\{AutoloadDevPolicy, GeneratedFilePolicy, ProjectScopeMeasurement, ProjectScopeState, RunConfiguration};
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\DependencyGraph\DependencyGraphAnalyzer;
use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\ProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\ProjectWalk;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;
use Qualimetrix\Infrastructure\Ast\PhpFileParser;
use SplFileInfo;

/**
 * Both traversal paths number one file the same way.
 *
 * The comparison is on `DeclarationPath` objects, not on rendered output: the
 * graph export carries logical paths, so no canonical declaration key appears
 * in it and comparing exports would prove something else. The graph path is
 * also the one path with no guard on it — `FileProcessor` is not on it — so
 * this is the whole of its evidence.
 */
#[CoversClass(DependencyGraphAnalyzer::class)]
#[CoversClass(CompositeCollector::class)]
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
    public function itGivesEdgeSourcesTheSameDeclarationPathOnBothPaths(): void
    {
        $checkPath = $this->edgeSourcesFromCheckPath();

        self::assertSame([
            'declaration:class:App\Greeter@src/Dup.php',
            'declaration:class:App\Greeter@src/Dup.php#1',
        ], $checkPath, 'the check path must discriminate the two declarations');
        self::assertSame($checkPath, self::canonicalSources($this->graphEvidence()[0]));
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
        self::assertEvidence(...$this->graphEvidence());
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

    #[Test]
    public function itStillReportsInvalidPhpAsAParseFailure(): void
    {
        file_put_contents($this->root . '/src/Dup.php', '<?php /** @return Broken< */ class {');
        self::assertSame([[], []], $this->graphEvidence([AnalysisFailureKind::Parse]));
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

    /**
     * @param list<AnalysisFailureKind> $failures
     *
     * @return array{list<Dependency>, list<ClassLikeDeclaration>}
     */
    private function graphEvidence(array $failures = []): array
    {
        $builder = new class (self::createStub(DependencyGraphInterface::class)) implements DependencyGraphBuilderInterface {
            /** @var list<Dependency> */
            public array $dependencies = [];

            /** @var list<ClassLikeDeclaration> */
            public array $declarations = [];

            public function __construct(private readonly DependencyGraphInterface $graph) {}

            public function build(array $dependencies, iterable $classLikeDeclarations): DependencyGraphBuild
            {
                $this->dependencies = $dependencies;
                $this->declarations = iterator_to_array($classLikeDeclarations, false);

                return new DependencyGraphBuild($this->graph, []);
            }
        };

        $analyzer = new DependencyGraphAnalyzer(
            new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter()),
            new PhpFileParser(),
            new DependencyVisitor(DocumentedTypeSyntaxFactory::create()),
            $builder,
            new DeclarationRegistrarFactory(),
        );
        $result = $analyzer->analyze($this->configuration());

        self::assertSame($failures, array_column($result->coverage->failures, 'kind'));

        return [$builder->dependencies, $builder->declarations];
    }

    private function configuration(): RunConfiguration
    {
        $root = $this->projectRoot();
        return new RunConfiguration([], $root, GeneratedFilePolicy::Exclude, new ProjectScopeMeasurement(universe: new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse(projectRoot: $root, pathsAuthored: true, denominator: [], prunedTargets: [], reasons: [], namespaceMapUsable: true, pathResolutions: [], manifestFacts: (new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader())->read($root)), paths: [$root], scopeState: ProjectScopeState::Covered, uncoveredRoots: []), [], AutoloadDevPolicy::Exclude);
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
