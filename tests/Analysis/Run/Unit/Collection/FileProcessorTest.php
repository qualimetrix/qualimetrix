<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Collection;

use LogicException;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyResolver;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableMetricsProviderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassMetricsProviderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceMetricProviderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\FileMeasurement\CompositeCollector;
use Qualimetrix\Analysis\Evidence\Size\LocCollector;
use Qualimetrix\Analysis\Finding\Contract\Control\ControlScope;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\SuppressionType;
use Qualimetrix\Analysis\Policy\Inline\Extraction\SourceControlExtractor;
use Qualimetrix\Analysis\Run\Collection\CollectionObservation;
use Qualimetrix\Analysis\Run\Collection\FileProcessor;
use Qualimetrix\Analysis\Run\Collection\SequentialProcessor;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceRequest;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Core\Ast\FileParserInterface;
use Qualimetrix\Core\Ast\ParseException;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\CallableKind;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Ast\CachedFileParser;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;
use Qualimetrix\Infrastructure\Cache\CacheConfigurationStore;
use Qualimetrix\Infrastructure\Cache\CacheInterface;
use Qualimetrix\Infrastructure\Cache\CacheKeyGenerator;
use Qualimetrix\Infrastructure\Cache\Contract\CacheConfiguration;
use SplFileInfo;

#[CoversClass(FileProcessor::class)]
final class FileProcessorTest extends TestCase
{
    private FileParserInterface&Stub $parser;

    /** A real project root: the processor reads the file it is handed. */
    private string $root;

    protected function setUp(): void
    {
        $this->parser = self::createStub(FileParserInterface::class);
        $root = sys_get_temp_dir() . '/qmx-file-processor-' . bin2hex(random_bytes(6));
        mkdir($root, 0o755, true);
        $this->root = (string) realpath($root);
        file_put_contents($this->root . '/test.php', "<?php\n");
    }

    protected function tearDown(): void
    {
        $files = glob($this->root . '/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    private function makeProcessor(CompositeCollector $collector): FileProcessor
    {
        $processor = new FileProcessor($this->parser, $collector, new SourceControlExtractor());
        $processor->setProjectRoot(AbsolutePath::fromString($this->root));

        return $processor;
    }

    #[Test]
    public function itProvesTheCacheLookupBytesEvenWhenGitDoesNotMatch(): void
    {
        $root = AbsolutePath::fromString($this->root);
        $file = new SplFileInfo('test.php');
        $source = "<?php\n// @generated\n";
        file_put_contents($this->root . '/test.php', $source);
        $store = new CacheConfigurationStore();
        $store->replace(new CacheConfiguration($root));
        $keys = new CacheKeyGenerator();
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('get')->with($keys->generateForContent($source))->willReturn([]);
        $inner = $this->createMock(FileParserInterface::class);
        $inner->expects(self::never())->method('parseContent');
        $processor = new FileProcessor(
            new CachedFileParser($inner, $cache, $keys, $store),
            new CompositeCollector([], new DeclarationRegistrarFactory()),
            new SourceControlExtractor(),
        );
        $processor->setProjectRoot($root);
        $capture = new CollectionObservation(false, ['test.php' => true]);
        $version = $this->createMock(SourceVersionInterface::class);
        $version->expects(self::once())->method('matches')->with($source)->willReturn(false);
        $process = new SequentialProcessor($processor, $root, ['test.php' => $version], $capture->begin([$file], $root));
        $result = $process($file);
        self::assertTrue($result->isSuccessful());
        self::assertNull($result->matchedVersion);
        $capture->finish([$result]);
        $proof = $capture->requestedOutcomes['test.php']->proof;
        self::assertNotNull($proof);
        self::assertTrue($proof->generated);
        self::assertSame(\strlen($source), $proof->length);
        self::assertSame(hash('sha256', $source), $proof->sha256);
    }

    #[Test]
    public function itThrowsLogicExceptionWhenProcessCalledBeforeSetProjectRoot(): void
    {
        // Phase 6 review MEDIUM: assert() was no-op under zend.assertions=-1
        // and let process() fall through to a TypeError. Explicit throw now
        // guarantees a clean LogicException whether assertions are enabled
        // or not.
        $processor = new FileProcessor($this->parser, new CompositeCollector([], new DeclarationRegistrarFactory()), new SourceControlExtractor());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('projectRoot must be set');

        $processor->process(new SplFileInfo($this->root . '/test.php'));
    }

    #[Test]
    public function itProcessesFileSuccessfully(): void
    {
        $file = new SplFileInfo($this->root . '/test.php');
        $ast = [];
        $fileBag = MetricBag::fromArray(['size.loc' => 50]);

        $this->parser->method('parseContent')->willReturn($ast);

        $collector = $this->createMock(MetricCollectorInterface::class);
        $collector->method('provides')->willReturn(['size.loc']);
        $collector->method('getVisitor')->willReturn(new class extends NodeVisitorAbstract {});
        $collector->method('collect')->willReturn($fileBag);
        $collector->expects(self::once())->method('reset');

        $compositeCollector = new CompositeCollector([$collector], new DeclarationRegistrarFactory());

        $processor = $this->makeProcessor($compositeCollector);
        $result = $processor->process($file);

        self::assertTrue($result->isSuccessful());
        self::assertNull($result->matchedVersion);
        self::assertSame('test.php', $result->filePath->value());
        self::assertSame(50, $result->fileBag()->get('size.loc'));
    }

    /**
     * A comment between a declaration's attributes and the declaration
     * reaches no node of the AST, so extraction finds it in the source — and
     * that source has to be the bytes the AST was parsed from, not a second
     * read of a file that may have changed in between.
     */
    #[Test]
    public function itHandsTheParserAndTheExtractorTheSameBytes(): void
    {
        $source = "<?php\n#[\\Deprecated]\n/** @qmx-ignorr complexity.ccn */\nfunction run(): void {}\n";
        file_put_contents($this->root . '/test.php', $source);
        $parsed = [];
        $this->parser->method('parseContent')->willReturnCallback(function (SplFileInfo $file, string $content) use (&$parsed): array {
            $parsed[] = $content;
            file_put_contents($file->getPathname(), "<?php\n");

            return $this->parseLiteral($content);
        });

        $version = $this->createMock(SourceVersionInterface::class);
        $version->expects(self::once())->method('matches')->with($source)->willReturn(true);
        $version->method('key')->willReturn('parsed');
        $result = $this->makeProcessor(new CompositeCollector([new LocCollector()], new DeclarationRegistrarFactory()))
            ->process(new SplFileInfo($this->root . '/test.php'), new SourceRequest($version));

        self::assertSame('parsed', $result->matchedVersion?->key);
        self::assertSame([$source], $parsed);
        self::assertTrue($result->isSuccessful());
        self::assertSame(4, $result->fileBag()->get('size.loc'));
        self::assertCount(1, $result->suppressions());
        self::assertSame(3, $result->suppressions()[0]->line);
        self::assertNotNull($result->suppressions()[0]->refusal);
    }

    #[Test]
    #[TestWith(['', true, false])]
    #[TestWith(["\xEF\xBB\xBF<?php\n// @generated\r\n", true, true])]
    #[TestWith(["<?php\r\n// prose about @generated\n", true, false])]
    #[TestWith(["<?php\r// comment\n", false, false])]
    #[TestWith(["<?php\n// @generated\r", false, true])]
    public function itSeparatesExactByteMatchesFromLineCompatibility(string $source, bool $compatible, bool $generated): void
    {
        $file = new SplFileInfo($this->root . '/test.php');
        file_put_contents($file->getPathname(), $source);
        $this->parser->method('parseContent')->willReturn([]);
        $processor = $this->makeProcessor(new CompositeCollector([], new DeclarationRegistrarFactory()));
        $version = self::createStub(SourceVersionInterface::class);
        $version->method('matches')->willReturnCallback(static fn(string $bytes): bool => $bytes === $source);
        $version->method('key')->willReturn('expected');
        $match = $processor->process($file, new SourceRequest($version))->matchedVersion;
        self::assertNotNull($match);
        self::assertSame('expected', $match->key);
        self::assertSame($compatible, $match->lineCompatible);
        self::assertSame($generated, $match->generated);

        file_put_contents($file->getPathname(), str_repeat(' ', max(1, \strlen($source))));
        $edited = $processor->process($file, new SourceRequest($version));
        self::assertTrue($edited->isSuccessful());
        self::assertNull($edited->matchedVersion);
    }

    /**
     * Extraction cannot run without the bytes, so a parser that answers for a
     * file the processor could not read does not turn it into a file with no
     * directives.
     */
    #[Test]
    public function itFailsAFileItCouldNotReadEvenWhenTheParserAnswers(): void
    {
        $this->parser->method('parseContent')->willReturnCallback(static function (): never {
            self::fail('Unreadable source must be refused before parsing');
        });

        $version = $this->createMock(SourceVersionInterface::class);
        $version->expects(self::never())->method('matches');
        $result = $this->makeProcessor(new CompositeCollector([], new DeclarationRegistrarFactory()))
            ->process(new SplFileInfo($this->root . '/missing.php'), new SourceRequest($version));

        self::assertNull($result->matchedVersion);
        self::assertFalse($result->isSuccessful());
        self::assertSame(FileProcessingFailureKind::UnreadableFile, $result->failureKind());
        self::assertSame('File does not exist or is not a regular file', $result->error());
    }

    #[Test]
    public function itReturnsFailureOnParseException(): void
    {
        file_put_contents($this->root . '/invalid.php', "<?php\nfunction (\n");
        $file = new SplFileInfo($this->root . '/invalid.php');

        $this->parser->method('parseContent')->willThrowException(
            new ParseException(AbsolutePath::fromString($this->root . '/invalid.php'), 'Syntax error'),
        );

        $compositeCollector = new CompositeCollector([], new DeclarationRegistrarFactory());

        $processor = $this->makeProcessor($compositeCollector);
        $version = $this->createMock(SourceVersionInterface::class);
        $version->expects(self::never())->method('matches');
        $result = $processor->process($file, new SourceRequest($version));

        self::assertNull($result->matchedVersion);
        self::assertFalse($result->isSuccessful());
        self::assertSame(FileProcessingFailureKind::Parse, $result->failureKind());
        self::assertSame('invalid.php', $result->filePath->value());
        self::assertStringContainsString('Syntax error', $result->error());
    }

    #[Test]
    public function itExtractsMethodMetricsFromCollectors(): void
    {
        $file = new SplFileInfo($this->root . '/test.php');
        $ast = $this->parseLiteral('<?php class Service { public function calculate(): void {} }');
        $method = $this->singleNode($ast, Node\Stmt\ClassMethod::class);

        $this->parser->method('parseContent')->willReturn($ast);

        $symbolPath = SymbolPath::forMethod('App', 'Service', 'calculate');
        $methodBag = MetricBag::fromArray(['complexity.ccn' => 5]);

        $methodWithMetrics = new CallableWithMetrics(
            DeclarationPath::of($symbolPath, RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0)),
            $method->getStartFilePos(),
            CallableKind::Method,
            null,
            null,
            DeclarationPath::of(SymbolPath::forClass('App', 'Service'), DeclarationPath::of($symbolPath, RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0))->file, DeclarationOrdinal::fromRank(0)),
            $methodBag,
        );

        // Create a mock that implements both interfaces
        $collector = $this->createMockCollectorWithMethodMetrics([$methodWithMetrics]);

        $compositeCollector = new CompositeCollector([$collector], new DeclarationRegistrarFactory());

        $processor = $this->makeProcessor($compositeCollector);
        $result = $processor->process($file);

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->callableMetrics());
        self::assertSame($methodWithMetrics, $result->callableMetrics()[0]);
    }

    #[Test]
    public function itExtractsClassMetricsFromCollectors(): void
    {
        $file = new SplFileInfo($this->root . '/test.php');
        $ast = $this->parseLiteral('<?php class Service {}');
        $class = $this->singleNode($ast, Node\Stmt\Class_::class);

        $this->parser->method('parseContent')->willReturn($ast);

        $symbolPath = SymbolPath::forClass('App', 'Service');
        $classBag = MetricBag::fromArray(['complexity.wmc' => 25]);

        $classWithMetrics = new ClassWithMetrics(
            declarationPath: DeclarationPath::of($symbolPath, RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(1)),
            startFilePos: $class->getStartFilePos(),
            line: $class->getStartLine(),
            metrics: $classBag,
        );

        $collector = $this->createMockCollectorWithClassMetrics([$classWithMetrics]);

        $compositeCollector = new CompositeCollector([$collector], new DeclarationRegistrarFactory());

        $processor = $this->makeProcessor($compositeCollector);
        $result = $processor->process($file);

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->classMetrics());
        self::assertArrayHasKey($classWithMetrics->subject->toCanonical(), $result->classMetrics());
        self::assertSame(25, $result->classMetrics()[$classWithMetrics->subject->toCanonical()]['metrics']->get('complexity.wmc'));
    }

    #[Test]
    public function itExtractsNamespaceMetricsFromCollectors(): void
    {
        $file = new SplFileInfo($this->root . '/test.php');
        $this->parser->method('parseContent')->willReturn([]);
        $namespace = new NamespaceWithMetrics('App', 3, MetricBag::fromArray(['size.loc' => 8]));
        $collector = $this->createMockCollectorWithNamespaceMetrics([$namespace]);

        $result = $this->makeProcessor(new CompositeCollector([$collector], new DeclarationRegistrarFactory()))->process($file);

        self::assertTrue($result->isSuccessful());
        self::assertSame(8, $result->namespaceMetrics()['ns:App']['metrics']->get('size.loc'));
        self::assertSame(3, $result->namespaceMetrics()['ns:App']['line']);
    }

    #[Test]
    public function itCollectsDependenciesWithDependencyVisitor(): void
    {
        $file = new SplFileInfo($this->root . '/test.php');
        $ast = [];

        $this->parser->method('parseContent')->willReturn($ast);

        // Use real DependencyVisitor with DependencyResolver
        $dependencyResolver = new DependencyResolver();
        $dependencyVisitor = new DependencyVisitor(DocumentedTypeSyntaxFactory::create(), $dependencyResolver);

        $compositeCollector = new CompositeCollector([], new DeclarationRegistrarFactory(), [], $dependencyVisitor);

        $processor = $this->makeProcessor($compositeCollector);
        $result = $processor->process($file);

        // With empty AST, no dependencies should be collected
        self::assertTrue($result->isSuccessful());
        self::assertCount(0, $result->dependencies());
    }

    #[Test]
    public function itPreservesClosuresWithDeclarationIdentity(): void
    {
        $file = new SplFileInfo($this->root . '/test.php');
        $ast = $this->parseLiteral('<?php $value = function (): void {};');
        $closure = $this->singleNode($ast, Node\Expr\Closure::class);

        $this->parser->method('parseContent')->willReturn($ast);

        $closurePath = SymbolPath::forGlobalFunction('', '{closure:0}');
        $methodWithMetrics = new CallableWithMetrics(
            DeclarationPath::of($closurePath, RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0)),
            $closure->getStartFilePos(),
            CallableKind::AnonymousCallable,
            'closure',
            null,
            null,
            MetricBag::fromArray(['complexity.ccn' => 3]),
        );

        $collector = $this->createMockCollectorWithMethodMetrics([$methodWithMetrics]);

        $compositeCollector = new CompositeCollector([$collector], new DeclarationRegistrarFactory());

        $processor = $this->makeProcessor($compositeCollector);
        $result = $processor->process($file);

        self::assertTrue($result->isSuccessful());
        self::assertSame([$methodWithMetrics], $result->callableMetrics());
    }

    #[Test]
    public function itPreservesCallableSourceLineWhenCollectorPayloadsMerge(): void
    {
        $file = new SplFileInfo($this->root . '/test.php');
        $ast = $this->parseLiteral('<?php class Service { public function run(): void {} }');
        $method = $this->singleNode($ast, Node\Stmt\ClassMethod::class);
        $this->parser->method('parseContent')->willReturn($ast);

        $symbol = SymbolPath::forMethod('App', 'Service', 'run');
        $declaration = DeclarationPath::of($symbol, RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $owner = new LogicalClassPath(SymbolPath::forClass('App', 'Service'));
        $first = new CallableWithMetrics(
            $declaration,
            $method->getStartFilePos(),
            CallableKind::Method,
            null,
            null,
            DeclarationPath::of($owner->symbolPath, $declaration->file, DeclarationOrdinal::fromRank(0)),
            MetricBag::fromArray(['complexity.ccn' => 3]),
            $method->getStartLine(),
        );
        $second = new CallableWithMetrics(
            $declaration,
            $method->getStartFilePos(),
            CallableKind::Method,
            null,
            null,
            DeclarationPath::of($owner->symbolPath, $declaration->file, DeclarationOrdinal::fromRank(0)),
            MetricBag::fromArray(['complexity.npath' => 5]),
            $method->getStartLine(),
        );

        $result = $this->makeProcessor(new CompositeCollector([
            $this->createMockCollectorWithMethodMetrics([$first]),
            $this->createMockCollectorWithMethodMetrics([$second]),
        ], new DeclarationRegistrarFactory()))->process($file);

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->callableMetrics());
        $callable = $result->callableMetrics()[0];
        self::assertSame($method->getStartLine(), $callable->sourceLine);
        self::assertNotSame($callable->startFilePos, $callable->sourceLine);
        self::assertSame(3, $callable->metrics->get('complexity.ccn'));
        self::assertSame(5, $callable->metrics->get('complexity.npath'));
    }

    #[Test]
    public function itRejectsCollectorDisagreementOnAnExactClassOwner(): void
    {
        $ast = $this->parseLiteral('<?php class Service { public function run(): void {} }');
        $method = $this->singleNode($ast, Node\Stmt\ClassMethod::class);
        $this->parser->method('parseContent')->willReturn($ast);
        $file = RelativePath::fromString('test.php');
        $declaration = DeclarationPath::of(SymbolPath::forMethod('App', 'Service', 'run'), $file, DeclarationOrdinal::fromRank(0));
        $firstOwner = DeclarationPath::of(SymbolPath::forClass('App', 'Service'), $file, DeclarationOrdinal::fromRank(0));
        $secondOwner = DeclarationPath::of($firstOwner->logical, $file, DeclarationOrdinal::fromRank(1));
        $first = new CallableWithMetrics($declaration, $method->getStartFilePos(), CallableKind::Method, null, $firstOwner, $firstOwner, new MetricBag());
        $second = new CallableWithMetrics($declaration, $method->getStartFilePos(), CallableKind::Method, null, $firstOwner, $secondOwner, new MetricBag());

        self::expectException(LogicException::class);
        self::expectExceptionMessage('Callable collectors disagree on class owner');
        $this->makeProcessor(new CompositeCollector([
            $this->createMockCollectorWithMethodMetrics([$first]),
            $this->createMockCollectorWithMethodMetrics([$second]),
        ], new DeclarationRegistrarFactory()))->process(new SplFileInfo($this->root . '/test.php'));
    }

    #[Test]
    public function itExtractsSuppressionsFromExpressionNodes(): void
    {
        $file = new SplFileInfo($this->root . '/test.php');

        $source = <<<'PHP'
            <?php
            namespace App;
            class MyClass
            {
                public function run(): void
                {
                    /** @qmx-ignore-next-line code-smell.exit */
                    exit(0);
                }
            }
            PHP;
        file_put_contents($file->getPathname(), $source);
        $this->parser->method('parseContent')->willReturn($this->parseLiteral($source));

        $compositeCollector = new CompositeCollector([], new DeclarationRegistrarFactory());

        $processor = $this->makeProcessor($compositeCollector);
        $result = $processor->process($file);

        self::assertTrue($result->isSuccessful());
        self::assertNotEmpty($result->suppressions());

        $nextLineSuppressions = array_filter(
            $result->suppressions(),
            static fn($s) => $s->type === SuppressionType::NextLine && $s->rule === 'code-smell.exit',
        );
        self::assertCount(1, $nextLineSuppressions);
    }

    #[Test]
    public function itCollectsClassAndNestedMethodThresholdOverrides(): void
    {
        $file = new SplFileInfo($this->root . '/test.php');

        $source = <<<'PHP'
            <?php


            /** @qmx-threshold complexity.ccn warning=20 error=30 */
            class MyClass
            {


                /** @qmx-threshold complexity.ccn warning=40 error=50 */
                public function run(): void
                {



                }




            }
            PHP;
        file_put_contents($file->getPathname(), $source);
        $ast = $this->parseLiteral($source);
        $method = $this->singleNode($ast, Node\Stmt\ClassMethod::class);
        $class = $this->singleNode($ast, Node\Stmt\Class_::class);
        $this->parser->method('parseContent')->willReturn($ast);

        $classPath = DeclarationPath::of(SymbolPath::forClass('', 'MyClass'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $class = new ClassWithMetrics(
            $classPath,
            $class->getStartFilePos(),
            5,
            new MetricBag(),
        );
        $methodMetric = new CallableWithMetrics(
            DeclarationPath::of(SymbolPath::forMethod('', 'MyClass', 'run'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0)),
            $method->getStartFilePos(),
            CallableKind::Method,
            null,
            $classPath,
            $classPath,
            new MetricBag(),
            10,
        );

        $processor = $this->makeProcessor(new CompositeCollector([
            $this->createMockCollectorWithClassMetrics([$class]),
            $this->createMockCollectorWithMethodMetrics([$methodMetric]),
        ], new DeclarationRegistrarFactory()));
        $result = $processor->process($file);

        self::assertTrue($result->isSuccessful());
        self::assertSame([], $result->thresholdDiagnostics());
        self::assertCount(3, $result->thresholdOverrides());

        $classOverride = $result->thresholdOverrides()[0];
        self::assertSame('complexity.ccn', $classOverride->rulePattern);
        self::assertSame(20, $classOverride->warning);
        self::assertSame(30, $classOverride->error);
        self::assertSame(4, $classOverride->line);
        self::assertSame(20, $classOverride->endLine);
        self::assertSame(ControlScope::Class_, $classOverride->controlScope);

        $inheritedClassOverride = $result->thresholdOverrides()[1];
        self::assertSame($methodMetric->declarationPath->toCanonical(), $inheritedClassOverride->subject->toCanonical());
        self::assertSame(ControlScope::Class_, $inheritedClassOverride->controlScope);

        $methodOverride = $result->thresholdOverrides()[2];
        self::assertSame('complexity.ccn', $methodOverride->rulePattern);
        self::assertSame(40, $methodOverride->warning);
        self::assertSame(50, $methodOverride->error);
        self::assertSame(9, $methodOverride->line);
        self::assertSame(15, $methodOverride->endLine);
        self::assertSame(ControlScope::Callable, $methodOverride->controlScope);
    }

    #[Test]
    public function itDropsValidPropertyThresholdsWithoutHooksAndBindsMalformedOnesToTheClass(): void
    {
        $ast = $this->parseLiteral(<<<'PHP'
            <?php
            namespace App;

            class Record
            {
                /** @qmx-threshold complexity.ccn 12 */
                public int $withoutHooks;

                /** @qmx-threshold complexity.ccn broken */
                public int $invalidWithoutHooks;
            }
            PHP);
        $class = $this->singleNode($ast, Node\Stmt\Class_::class);
        $classDeclaration = DeclarationPath::of(SymbolPath::forClass('App', 'Record'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));

        $result = $this->processLiteralAst($ast, [new ClassWithMetrics($classDeclaration, $class->getStartFilePos(), $class->getStartLine(), new MetricBag())]);

        self::assertTrue($result->isSuccessful());
        self::assertSame([], $result->thresholdOverrides());
        self::assertCount(1, $result->thresholdDiagnostics());
        self::assertSame($classDeclaration->toCanonical(), $result->thresholdDiagnostics()[0]->subject->toCanonical());
    }

    #[Test]
    public function itBindsMalformedTopLevelPropertyThresholdDiagnosticsToTheFileSubject(): void
    {
        $property = new Node\Stmt\Property(
            0,
            [new Node\PropertyItem('unreachable')],
            ['startLine' => 2, 'endLine' => 2, 'startFilePos' => 10, 'endFilePos' => 30],
        );
        $property->setDocComment(new Doc('/** @qmx-threshold complexity.ccn broken */', 1, 1));

        $result = $this->processLiteralAst([$property]);

        self::assertTrue($result->isSuccessful());
        self::assertSame([], $result->thresholdOverrides());
        self::assertCount(1, $result->thresholdDiagnostics());
        self::assertSame('file:test.php', $result->thresholdDiagnostics()[0]->subject->toCanonical());
    }

    #[Test]
    public function itBindsPromotedAndOrdinaryParameterSuppressionsToTheirInnermostConstructor(): void
    {
        $ast = $this->parseLiteral(<<<'PHP'
            <?php
            namespace App;

            /** @qmx-ignore complexity.ccn class fallback */
            class Record
            {
                public function __construct(
                    /** @qmx-ignore complexity.ccn promoted parameter */
                    public int $promoted,
                    /** @qmx-ignore complexity.ccn ordinary parameter */
                    int $ordinary,
                ) {}
            }
            PHP);
        $class = $this->singleNode($ast, Node\Stmt\Class_::class);
        $constructor = $this->singleNode($ast, Node\Stmt\ClassMethod::class);
        $classDeclaration = DeclarationPath::of(SymbolPath::forClass('App', 'Record'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $constructorDeclaration = DeclarationPath::of(SymbolPath::forMethod('App', 'Record', '__construct'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $constructorMetric = new CallableWithMetrics(
            $constructorDeclaration,
            $constructor->getStartFilePos(),
            CallableKind::Method,
            null,
            $classDeclaration,
            $classDeclaration,
            new MetricBag(),
            $constructor->getStartLine(),
        );

        $result = $this->processLiteralAst(
            $ast,
            [new ClassWithMetrics($classDeclaration, $class->getStartFilePos(), $class->getStartLine(), new MetricBag())],
            [$constructorMetric],
        );

        self::assertTrue($result->isSuccessful());
        $controls = array_values(array_filter(
            $result->suppressions(),
            static fn($suppression) => $suppression->type === SuppressionType::Symbol,
        ));
        self::assertCount(5, $controls);
        self::assertSame(
            [$classDeclaration->toCanonical(), $constructorDeclaration->toCanonical(), $constructorDeclaration->toCanonical(), $classDeclaration->toCanonical(), $constructorDeclaration->toCanonical()],
            array_map(static fn($control) => $control->binding?->subject->toCanonical(), $controls),
        );
        self::assertSame([ControlScope::Class_, ControlScope::Class_, ControlScope::Callable, ControlScope::Class_, ControlScope::Callable], array_map(
            static fn($control) => $control->binding?->controlScope,
            $controls,
        ));
        self::assertSame('lines:9:9', $controls[2]->binding?->reach->key());
        self::assertSame('lines:9:9', $controls[3]->binding?->reach->key());
        self::assertSame('lines:11:11', $controls[4]->binding?->reach->key());
    }

    #[Test]
    public function itBindsNestedClosureAndArrowControlsToTheirOwnDeclarations(): void
    {
        $ast = $this->parseLiteral(<<<'PHP'
            <?php
            namespace App;

            /** @qmx-ignore complexity.ccn class fallback */
            class Record
            {
                public function run(): void
                {
                    $closure = function (): int { return 1; };
                    $arrow = fn(): int => 1;
                }
            }
            PHP);
        $class = $this->singleNode($ast, Node\Stmt\Class_::class);
        $method = $this->singleNode($ast, Node\Stmt\ClassMethod::class);
        $closure = $this->singleNode($ast, Node\Expr\Closure::class);
        $arrow = $this->singleNode($ast, Node\Expr\ArrowFunction::class);
        // php-parser attaches comments before an assignment to Expression rather than
        // the nested callable. Attach the supported callable doc-comment position
        // explicitly so this fixture exercises FileProcessor's innermost binding.
        $closure->setDocComment(new Doc('/** @qmx-ignore complexity.ccn closure control */', 9, 9));
        $arrow->setDocComment(new Doc('/** @qmx-ignore complexity.ccn arrow control */', 11, 11));
        $classDeclaration = DeclarationPath::of(SymbolPath::forClass('App', 'Record'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $methodDeclaration = DeclarationPath::of(SymbolPath::forMethod('App', 'Record', 'run'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $closureDeclaration = DeclarationPath::of(SymbolPath::forGlobalFunction('App', '{closure#1}'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $arrowDeclaration = DeclarationPath::of(SymbolPath::forGlobalFunction('App', '{closure#2}'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $metrics = [
            new CallableWithMetrics($methodDeclaration, $method->getStartFilePos(), CallableKind::Method, null, $classDeclaration, $classDeclaration, new MetricBag(), $method->getStartLine()),
            new CallableWithMetrics($closureDeclaration, $closure->getStartFilePos(), CallableKind::AnonymousCallable, 'closure', $classDeclaration, null, new MetricBag(), $closure->getStartLine()),
            new CallableWithMetrics($arrowDeclaration, $arrow->getStartFilePos(), CallableKind::AnonymousCallable, 'arrow', $classDeclaration, null, new MetricBag(), $arrow->getStartLine()),
        ];

        $result = $this->processLiteralAst($ast, [new ClassWithMetrics($classDeclaration, $class->getStartFilePos(), $class->getStartLine(), new MetricBag())], $metrics);

        self::assertTrue($result->isSuccessful());
        $controls = array_values(array_filter(
            $result->suppressions(),
            static fn($suppression) => $suppression->type === SuppressionType::Symbol,
        ));
        self::assertCount(6, $controls);
        self::assertSame(
            [$classDeclaration->toCanonical(), $methodDeclaration->toCanonical(), $closureDeclaration->toCanonical(), $arrowDeclaration->toCanonical(), $closureDeclaration->toCanonical(), $arrowDeclaration->toCanonical()],
            array_map(static fn($control) => $control->binding?->subject->toCanonical(), $controls),
        );
        self::assertSame(
            [ControlScope::Class_, ControlScope::Class_, ControlScope::Class_, ControlScope::Class_, ControlScope::Callable, ControlScope::Callable],
            array_map(static fn($control) => $control->binding?->controlScope, $controls),
        );
    }

    #[Test]
    public function itExpandsOuterClassControlsOnlyToCallablesWithItsExactLexicalClass(): void
    {
        $ast = $this->parseLiteral(<<<'PHP'
            <?php
            namespace App;

            /** @qmx-threshold complexity.ccn 10 */
            class Outer
            {
                public function run(): void
                {
                    $outerClosure = function (): int { return 1; };
                    $anonymous = new class {
                        public function nested(): void {}
                    };
                }
            }
            PHP);
        $classes = (new NodeFinder())->findInstanceOf($ast, Node\Stmt\Class_::class);
        $outer = $classes[0] ?? throw new LogicException('Missing outer class');
        $anonymous = $classes[1] ?? throw new LogicException('Missing anonymous class');
        $method = $this->singleNode($ast, Node\Stmt\ClassMethod::class);
        $closure = $this->singleNode($ast, Node\Expr\Closure::class);
        $classMethods = (new NodeFinder())->findInstanceOf($ast, Node\Stmt\ClassMethod::class);
        $nestedMethod = $classMethods[1] ?? throw new LogicException('Missing nested method');
        $outerDeclaration = DeclarationPath::of(SymbolPath::forClass('App', 'Outer'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $anonymousDeclaration = DeclarationPath::of(SymbolPath::forClass('App', '{anonymous#0}'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $methodDeclaration = DeclarationPath::of(SymbolPath::forMethod('App', 'Outer', 'run'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $closureDeclaration = DeclarationPath::of(SymbolPath::forGlobalFunction('App', '{closure#1}'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $nestedDeclaration = DeclarationPath::of(SymbolPath::forMethod('App', '{anonymous#0}', 'nested'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $result = $this->processLiteralAst(
            $ast,
            [new ClassWithMetrics($outerDeclaration, $outer->getStartFilePos(), $outer->getStartLine(), new MetricBag())],
            [
                new CallableWithMetrics($methodDeclaration, $method->getStartFilePos(), CallableKind::Method, null, $outerDeclaration, $outerDeclaration, new MetricBag(), $method->getStartLine()),
                new CallableWithMetrics($closureDeclaration, $closure->getStartFilePos(), CallableKind::AnonymousCallable, 'closure', $outerDeclaration, null, new MetricBag(), $closure->getStartLine()),
                new CallableWithMetrics(
                    $nestedDeclaration,
                    $nestedMethod->getStartFilePos(),
                    CallableKind::Method,
                    null,
                    $anonymousDeclaration,
                    null,
                    new MetricBag(),
                    $nestedMethod->getStartLine(),
                    anonymousClassContext: true,
                ),
            ],
        );

        self::assertTrue($result->isSuccessful());
        self::assertSame(
            [$outerDeclaration->toCanonical(), $methodDeclaration->toCanonical(), $closureDeclaration->toCanonical()],
            array_map(static fn($override) => $override->subject->toCanonical(), $result->thresholdOverrides()),
        );
    }

    #[Test]
    public function itBindsNestedNamedClassPropertyAndConstantControlsToTheInnermostClass(): void
    {
        $ast = $this->parseLiteral(<<<'PHP'
            <?php
            namespace App;

            class Outer
            {
                public function define(): void
                {
                    class Inner
                    {
                        /** @qmx-threshold complexity.ccn broken */
                        public int $value;

                        /** @qmx-ignore complexity.ccn inner constant */
                        public const FLAG = 1;
                    }
                }
            }
            PHP);
        $classes = (new NodeFinder())->findInstanceOf($ast, Node\Stmt\Class_::class);
        $outer = $classes[0] ?? throw new LogicException('Missing outer class');
        $inner = $classes[1] ?? throw new LogicException('Missing inner class');
        $outerDeclaration = DeclarationPath::of(SymbolPath::forClass('App', 'Outer'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $innerDeclaration = DeclarationPath::of(SymbolPath::forClass('App', 'Inner'), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0));
        $result = $this->processLiteralAst(
            $ast,
            [
                new ClassWithMetrics($outerDeclaration, $outer->getStartFilePos(), $outer->getStartLine(), new MetricBag()),
                new ClassWithMetrics($innerDeclaration, $inner->getStartFilePos(), $inner->getStartLine(), new MetricBag()),
            ],
        );

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->thresholdDiagnostics());
        self::assertSame($innerDeclaration->toCanonical(), $result->thresholdDiagnostics()[0]->subject->toCanonical());
        self::assertCount(1, $result->suppressions());
        self::assertSame($innerDeclaration->toCanonical(), $result->suppressions()[0]->binding?->subject->toCanonical());
    }

    /** @return list<Node> */
    private function parseLiteral(string $source): array
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($source);
        self::assertIsArray($ast);

        return array_values($ast);
    }

    /**
     * @template T of Node
     *
     * @param list<Node> $ast
     * @param class-string<T> $class
     *
     * @return T
     */
    private function singleNode(array $ast, string $class): Node
    {
        $node = (new NodeFinder())->findFirstInstanceOf($ast, $class);
        self::assertInstanceOf($class, $node);

        return $node;
    }

    /**
     * @param list<Node> $ast
     * @param list<ClassWithMetrics> $classes
     * @param list<CallableWithMetrics> $callables
     */
    private function processLiteralAst(array $ast, array $classes = [], array $callables = []): \Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult
    {
        $this->parser->method('parseContent')->willReturn($ast);
        $collectors = [];
        if ($classes !== []) {
            $collectors[] = $this->createMockCollectorWithClassMetrics($classes);
        }
        if ($callables !== []) {
            $collectors[] = $this->createMockCollectorWithMethodMetrics($callables);
        }

        return $this->makeProcessor(new CompositeCollector($collectors, new DeclarationRegistrarFactory()))->process(new SplFileInfo($this->root . '/test.php'));
    }

    /**
     * @param list<CallableWithMetrics> $methods
     */
    private function createMockCollectorWithMethodMetrics(array $methods): MetricCollectorInterface&CallableMetricsProviderInterface
    {
        $collector = new class ($methods) implements MetricCollectorInterface, CallableMetricsProviderInterface {
            /** @param list<CallableWithMetrics> $methods */
            public function __construct(private readonly array $methods) {}

            public function getName(): string
            {
                return 'test-method-collector';
            }

            public function provides(): array
            {
                return ['complexity.ccn'];
            }

            /** @return list<\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition> */
            public function getMetricDefinitions(): array
            {
                return [];
            }

            public function getVisitor(): \PhpParser\NodeVisitorAbstract
            {
                return new class extends \PhpParser\NodeVisitorAbstract {};
            }

            public function collect(SplFileInfo $file, array $ast): MetricBag
            {
                return new MetricBag();
            }

            public function reset(): void {}

            /** @return list<CallableWithMetrics> */
            public function getCallablesWithMetrics(RelativePath $file): array
            {
                return $this->methods;
            }
        };

        return $collector;
    }

    /**
     * @param list<ClassWithMetrics> $classes
     */
    private function createMockCollectorWithClassMetrics(array $classes): MetricCollectorInterface&ClassMetricsProviderInterface
    {
        $collector = new class ($classes) implements MetricCollectorInterface, ClassMetricsProviderInterface {
            /** @param list<ClassWithMetrics> $classes */
            public function __construct(private readonly array $classes) {}

            public function getName(): string
            {
                return 'test-class-collector';
            }

            public function provides(): array
            {
                return ['complexity.wmc'];
            }

            /** @return list<\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition> */
            public function getMetricDefinitions(): array
            {
                return [];
            }

            public function getVisitor(): \PhpParser\NodeVisitorAbstract
            {
                return new class extends \PhpParser\NodeVisitorAbstract {};
            }

            public function collect(SplFileInfo $file, array $ast): MetricBag
            {
                return new MetricBag();
            }

            public function reset(): void {}

            /** @return list<ClassWithMetrics> */
            public function getClassesWithMetrics(RelativePath $file): array
            {
                return $this->classes;
            }
        };

        return $collector;
    }

    /**
     * @param list<NamespaceWithMetrics> $namespaces
     */
    private function createMockCollectorWithNamespaceMetrics(
        array $namespaces,
    ): MetricCollectorInterface&NamespaceMetricProviderInterface {
        return new class ($namespaces) implements MetricCollectorInterface, NamespaceMetricProviderInterface {
            /** @param list<NamespaceWithMetrics> $namespaces */
            public function __construct(private readonly array $namespaces) {}

            public function getName(): string
            {
                return 'test-namespace-collector';
            }

            public function provides(): array
            {
                return ['size.loc'];
            }

            public function getMetricDefinitions(): array
            {
                return [];
            }

            public function getVisitor(): NodeVisitorAbstract
            {
                return new class extends NodeVisitorAbstract {};
            }

            public function collect(SplFileInfo $file, array $ast): MetricBag
            {
                return new MetricBag();
            }

            public function reset(): void {}

            public function getNamespacesWithMetrics(): array
            {
                return $this->namespaces;
            }
        };
    }
}
