<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\DependencyGraph;

use PhpParser\Node;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyTraversalParticipantInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyResolver;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Run\Contract\Configuration\{AutoloadDevPolicy, GeneratedFilePolicy, ProjectScopeMeasurement, ProjectScopeState, RunConfiguration};
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Contract\DependencyGraph\DependencyGraphAnalysisResult;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\DependencyGraph\DependencyGraphAnalyzer;
use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\ProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\ProjectWalk;
use Qualimetrix\Analysis\Run\Discovery\ScopeFacts;
use Qualimetrix\Analysis\Run\Discovery\Selection\CandidateSelection;
use Qualimetrix\Core\Ast\FileParserInterface;
use Qualimetrix\Core\Ast\ParseException;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Ast\CachedFileParser;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;
use Qualimetrix\Infrastructure\Ast\PhpFileParser;
use Qualimetrix\Infrastructure\Cache\CacheConfigurationStore;
use Qualimetrix\Infrastructure\Cache\CacheInterface;
use Qualimetrix\Infrastructure\Cache\CacheKeyGenerator;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use ReflectionClass;
use RuntimeException;
use SplFileInfo;
use Throwable;

#[CoversClass(DependencyGraphAnalyzer::class)]
#[CoversClass(DependencyGraphAnalysisResult::class)]
final class DependencyGraphAnalyzerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/qmx-graph-analyzer-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $files = glob($this->tempDir . '/*.php');
        foreach ($files !== false ? $files : [] as $file) {
            unlink($file);
        }
        rmdir($this->tempDir);
    }

    #[Test]
    public function itReturnsGraphAndCanonicalCoverageForMixedDependencies(): void
    {
        file_put_contents(
            $this->tempDir . '/Service.php',
            '<?php namespace App; use Domain\\Model; final class Service { public function load(Model $model): void {} }',
        );
        file_put_contents($this->tempDir . '/Model.php', '<?php namespace Domain; final class Model {}');

        $result = $this->createAnalyzer($this->parser())->analyze(
            $this->configuration(),
        );

        self::assertTrue($result->coverage->isComplete());
        self::assertSame(2, $result->coverage->discoveredFiles());
        self::assertSame(['Model.php', 'Service.php'], array_map(
            static fn($path): string => $path->value(),
            $result->coverage->analyzedFiles,
        ));
        self::assertCount(1, $result->graph->getAllDependencies());
        self::assertSame('declaration:class:App\\Service@Service.php', $result->graph->getAllDependencies()[0]->source->toCanonical());
        self::assertSame('class:Domain\\Model', $result->graph->getAllDependencies()[0]->targetLogical()->toCanonical());
    }

    #[Test]
    public function itBuildsTheSameGraphAndCoverageFromCachedAndUncachedSyntax(): void
    {
        $source = '<?php namespace App; use Vendor\Base; class A extends Base {} class Alone {}';
        $file = new SplFileInfo($this->tempDir . '/Types.php');
        file_put_contents($file->getPathname(), $source);
        $parser = new PhpFileParser();
        $expected = $this->createAnalyzer($parser)->analyze($this->configuration());

        $keys = new CacheKeyGenerator();
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('get')->with($keys->generateForContent($source))
            ->willReturn($parser->parseContent($file, $source));
        $cache->expects(self::never())->method('set');
        $cached = new CachedFileParser($parser, $cache, $keys, new CacheConfigurationStore());
        $actual = $this->createAnalyzer($cached)->analyze($this->configuration());

        self::assertTrue($actual->coverage->isComplete());
        self::assertSame(1, $actual->coverage->analyzedFilesCount());
        self::assertCount(2, $actual->graph->getClassLikeDeclarations());
        self::assertCount(1, $actual->graph->getAllDependencies());
        self::assertEquals($expected->coverage, $actual->coverage);
        self::assertEquals($expected->graph->getClassLikeDeclarations(), $actual->graph->getClassLikeDeclarations());
        self::assertEquals($expected->graph->getAllDependencies(), $actual->graph->getAllDependencies());
    }

    #[Test]
    #[DataProvider('aliasResolutionCases')]
    public function itResolvesAnImportedClassNameUsingPhpCaseInsensitiveIdentity(string $source, string $target): void
    {
        file_put_contents(
            $this->tempDir . '/Controller.php',
            $source,
        );

        $result = $this->createAnalyzer($this->parser())->analyze($this->configuration());

        self::assertTrue($result->coverage->isComplete());
        self::assertCount(1, $result->graph->getAllDependencies());
        self::assertSame($target, $result->graph->getAllDependencies()[0]->targetLogical()->toString());
    }

    /** @return iterable<string, array{string, string}> */
    public static function aliasResolutionCases(): iterable
    {
        yield 'unaliased import in another case' => [
            '<?php namespace App\\Web; use App\\Domain\\Order; final class Controller { public function show(ORDER $order): void {} }',
            'App\\Domain\\Order',
        ];
        yield 'explicit alias in another case' => [
            '<?php namespace App\\Web; use App\\Domain\\Order as O; final class Controller { public function show(o $order): void {} }',
            'App\\Domain\\Order',
        ];
        yield 'group import alias in another case' => [
            '<?php namespace App\\Web; use App\\Domain\\{Order as O}; final class Controller { public function show(o $order): void {} }',
            'App\\Domain\\Order',
        ];
        yield 'first conflicting alias' => [
            '<?php namespace App\\Web; use A\\Order as O; use B\\Order as O; final class Controller { public function show(o $order): void {} }',
            'A\\Order',
        ];
    }

    #[Test]
    public function itBuildsTheCanonicalUniverseForEveryNamedClassLikeAndExternalTarget(): void
    {
        file_put_contents($this->tempDir . '/Kinds.php', <<<'PHP'
<?php
namespace { class GlobalType {} }
namespace App {
    use Vendor\External;
    class Service extends External { public function make(): object { return new class {}; } }
    interface Port {}
    trait Shared {}
    enum State {}
}
PHP);

        $result = $this->createAnalyzer($this->parser())->analyze(
            $this->configuration(),
        );
        $classes = array_map(
            static fn($path): string => $path->toCanonical(),
            $result->graph->getAllClasses(),
        );
        sort($classes);

        self::assertTrue($result->coverage->isComplete());
        self::assertSame([
            'class:App\Port',
            'class:App\Service',
            'class:App\Shared',
            'class:App\State',
            'class:GlobalType',
            'class:UnitEnum',
            'class:Vendor\External',
        ], $classes);
        self::assertSame(
            ['GlobalType', 'App\\Service', 'App\\Port', 'App\\Shared', 'App\\State'],
            array_map(
                static fn($declaration): string => $declaration->declaration->logical->toString(),
                $result->graph->getClassLikeDeclarations(),
            ),
        );
    }

    #[Test]
    public function itCarriesMixedSpellingEvidenceFromTheGraphBuild(): void
    {
        file_put_contents($this->tempDir . '/First.php', '<?php namespace App; final class Service {}');
        file_put_contents($this->tempDir . '/Second.php', '<?php namespace app; final class service {}');
        $analyzer = new DependencyGraphAnalyzer(
            new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter()),
            $this->parser(),
            new DependencyVisitor(DocumentedTypeSyntaxFactory::create(), new DependencyResolver()),
            new DependencyGraphBuilder(new UnplacedExternalClassSpelling()),
            new DeclarationRegistrarFactory(),
        );

        $result = $analyzer->analyze($this->configuration());

        self::assertCount(1, $result->mixedSpellings);
        self::assertSame('class', $result->mixedSpellings[0]->kind);
        self::assertSame(['App\\Service', 'app\\service'], $result->mixedSpellings[0]->spellings);
        self::assertSame(['App\\Service', 'App\\Service'], array_map(
            static fn($fact): string => $fact->logical->symbolPath->toString(),
            $result->graph->getClassLikeDeclarations(),
        ));
        self::assertSame(['App\\Service', 'app\\service'], array_map(
            static fn($fact): string => $fact->declaration->logical->toString(),
            $result->graph->getClassLikeDeclarations(),
        ));
    }

    #[Test]
    public function itClassifiesParseAndProcessingFailuresWithoutDiscardingSuccessfulFiles(): void
    {
        $good = $this->tempDir . '/Good.php';
        $parseFailure = $this->tempDir . '/ParseFailure.php';
        $processingFailure = $this->tempDir . '/ProcessingFailure.php';
        file_put_contents($good, '<?php namespace App; final class Good {}');
        file_put_contents($parseFailure, '<?php broken');
        file_put_contents($processingFailure, '<?php namespace App; final class ProcessingFailure {}');

        $delegate = $this->parser();
        $parser = new class ($delegate, $processingFailure) implements FileParserInterface {
            public function __construct(
                private readonly FileParserInterface $delegate,
                private readonly string $processingFailure,
            ) {}

            public function parseContent(SplFileInfo $file, string $content): array
            {
                if ($file->getPathname() === $this->processingFailure) {
                    throw new RuntimeException('Synthetic processing failure');
                }

                return $this->delegate->parseContent($file, $content);
            }
        };

        $result = $this->createAnalyzer($parser)->analyze(
            $this->configuration(),
        );

        self::assertFalse($result->coverage->isComplete());
        self::assertSame(3, $result->coverage->discoveredFiles());
        self::assertSame(1, $result->coverage->analyzedFilesCount());
        self::assertSame(2, $result->coverage->failedFilesCount());
        self::assertSame(AnalysisFailureKind::Parse, $result->coverage->failures[0]->kind);
        self::assertSame('ParseFailure.php', $result->coverage->failures[0]->path->value());
        self::assertSame(AnalysisFailureKind::Processing, $result->coverage->failures[1]->kind);
        self::assertSame('ProcessingFailure.php', $result->coverage->failures[1]->path->value());
        self::assertSame('Synthetic processing failure', $result->coverage->failures[1]->message);
        self::assertCount(1, $result->graph->getClassLikeDeclarations());
        self::assertSame('Good.php', $result->graph->getClassLikeDeclarations()[0]->declaration->file->value());
    }

    #[Test]
    public function itTakesItsTraversalParticipantAsTheDeclaredContract(): void
    {
        $constructor = (new ReflectionClass(DependencyGraphAnalyzer::class))->getConstructor();
        self::assertNotNull($constructor);
        $type = $constructor->getParameters()[2]->getType();

        self::assertSame(DependencyTraversalParticipantInterface::class, (string) $type);
    }

    #[Test]
    public function itKeepsRealDirectoryLinkRefusalsBeforeParsing(): void
    {
        symlink($this->tempDir, $this->tempDir . '/Link.php');
        $parser = $this->createMock(FileParserInterface::class);
        $parser->expects(self::never())->method('parseContent');

        $result = $this->createAnalyzer($parser)->analyze($this->configuration());

        self::assertFalse($result->coverage->isComplete());
        self::assertSame(0, $result->coverage->analyzedFilesCount());
        self::assertSame(1, $result->coverage->failedFilesCount());
        self::assertSame(AnalysisFailureKind::DirectorySymlink, $result->coverage->failures[0]->kind);
    }

    #[Test]
    public function itReportsADeletedCandidateAsUnreadableBeforeParsing(): void
    {
        $path = $this->tempDir . '/Deleted.php';
        $projectFiles = self::createStub(ProjectFilesInterface::class);
        $projectFiles->method('discover')->willReturn(new DiscoveredProjectFiles(
            [new SplFileInfo($path)],
            [],
            [],
            [],
            [],
            new ScopeFacts([], [], [], false),
            CandidateSelection::unavailable(1),
        ));
        $parser = $this->createMock(FileParserInterface::class);
        $parser->expects(self::never())->method('parseContent');
        $analyzer = new DependencyGraphAnalyzer(
            $projectFiles,
            $parser,
            new DependencyVisitor(DocumentedTypeSyntaxFactory::create(), new DependencyResolver()),
            AdjacencyGraphBuilder::builder(),
            new DeclarationRegistrarFactory(),
        );

        $result = $analyzer->analyze($this->configuration());

        self::assertFalse($result->coverage->isComplete());
        self::assertSame(1, $result->coverage->failedFilesCount());
        self::assertSame(AnalysisFailureKind::UnreadableFile, $result->coverage->failures[0]->kind);
        self::assertSame('Deleted.php', $result->coverage->failures[0]->path->value());
        self::assertSame([], $result->graph->getAllDependencies());
    }

    private function createAnalyzer(FileParserInterface $parser): DependencyGraphAnalyzer
    {
        return new DependencyGraphAnalyzer(
            new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter()),
            $parser,
            new DependencyVisitor(DocumentedTypeSyntaxFactory::create(), new DependencyResolver()),
            AdjacencyGraphBuilder::builder(),
            new DeclarationRegistrarFactory(),
        );
    }

    private function configuration(): RunConfiguration
    {
        $root = AbsolutePath::fromString($this->tempDir);
        return new RunConfiguration([], $root, GeneratedFilePolicy::Exclude, new ProjectScopeMeasurement(universe: new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse(projectRoot: $root, pathsAuthored: true, denominator: [], prunedTargets: [], reasons: [], namespaceMapUsable: true, pathResolutions: [], manifestFacts: (new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader())->read($root)), paths: [$root], scopeState: ProjectScopeState::Covered, uncoveredRoots: []), [], AutoloadDevPolicy::Exclude);
    }

    private function parser(): FileParserInterface
    {
        return new class implements FileParserInterface {
            /** @return list<Node> */
            public function parseContent(SplFileInfo $file, string $content): array
            {
                try {
                    return array_values((new ParserFactory())->createForNewestSupportedVersion()->parse($content) ?? []);
                } catch (Throwable $e) {
                    throw new ParseException(
                        AbsolutePath::fromString($file->getPathname()),
                        $e->getMessage(),
                        $e,
                    );
                }
            }
        };
    }
}
