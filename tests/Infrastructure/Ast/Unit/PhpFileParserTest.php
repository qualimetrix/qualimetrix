<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Ast\Unit;

use PhpParser\Node;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Ast\FileParserInterface;
use Qualimetrix\Core\Ast\ParseException;
use Qualimetrix\Infrastructure\Ast\PhpFileParser;
use RuntimeException;
use SplFileInfo;

#[CoversClass(PhpFileParser::class)]
final class PhpFileParserTest extends TestCase
{
    private PhpFileParser $parser;
    private string $fixturesPath;

    protected function setUp(): void
    {
        $this->parser = new PhpFileParser();
        $this->fixturesPath = \dirname(__DIR__) . '/Fixtures';
    }

    #[Test]
    public function itParsesValidPhpFile(): void
    {
        $file = new SplFileInfo($this->fixturesPath . '/ValidClass.php');

        $ast = $this->parseFile($this->parser, $file);

        self::assertNotEmpty($ast);
        self::assertContainsOnlyInstancesOf(Node::class, $ast);
    }

    #[Test]
    public function itParsesAndReturnsCorrectAstStructure(): void
    {
        $file = new SplFileInfo($this->fixturesPath . '/ValidClass.php');

        $ast = $this->parseFile($this->parser, $file);

        // First node should be declare(strict_types=1)
        self::assertInstanceOf(Declare_::class, $ast[0]);

        // Second node should be namespace
        self::assertInstanceOf(Namespace_::class, $ast[1]);

        // Namespace should contain the class
        $namespaceNode = $ast[1];
        self::assertInstanceOf(Namespace_::class, $namespaceNode); // @phpstan-ignore staticMethod.alreadyNarrowedType
        self::assertNotEmpty($namespaceNode->stmts);

        $classNode = $namespaceNode->stmts[0];
        self::assertInstanceOf(Class_::class, $classNode);
        self::assertNotNull($classNode->name);
        self::assertSame('ValidClass', $classNode->name->toString());
    }

    #[Test]
    public function itParsesMinimalPhpFile(): void
    {
        $file = new SplFileInfo($this->fixturesPath . '/empty_file.php');

        $ast = $this->parseFile($this->parser, $file);

        // Minimal PHP file with only declare(strict_types=1) parses successfully
        // and produces exactly one Declare_ node
        self::assertCount(1, $ast);
        self::assertInstanceOf(Declare_::class, $ast[0]);
    }

    #[Test]
    public function itThrowsExceptionForInvalidSyntax(): void
    {
        $file = new SplFileInfo($this->fixturesPath . '/invalid_syntax.php');

        self::expectException(ParseException::class);
        self::expectExceptionMessageMatches('/Failed to parse.*invalid_syntax\.php/');

        $this->parseFile($this->parser, $file);
    }

    #[Test]
    public function itIncludesFilePathInParseException(): void
    {
        $filePath = $this->fixturesPath . '/invalid_syntax.php';
        $file = new SplFileInfo($filePath);

        try {
            $this->parseFile($this->parser, $file);
            self::fail('Expected ParseException was not thrown');
        } catch (ParseException $e) {
            self::assertSame($filePath, $e->filePath->value());
            self::assertStringContainsString($filePath, $e->getMessage());
        }
    }

    #[Test]
    public function itPreservesOriginalFileIdentityForProvidedInvalidContent(): void
    {
        $filePath = $this->fixturesPath . '/nonexistent.php';

        try {
            $this->parser->parseContent(new SplFileInfo($filePath), '<?php function broken( {');
            self::fail('Expected ParseException');
        } catch (ParseException $exception) {
            self::assertSame($filePath, $exception->filePath->value());
            self::assertStringContainsString($filePath, $exception->getMessage());
        }
    }

    #[Test]
    #[DataProvider('provideParserInputs')]
    public function itReleasesDefaultParserTokensAfterEachAttempt(string $content, bool $valid): void
    {
        try {
            $this->parser->parseContent(new SplFileInfo('/virtual/source.php'), $content);
            self::assertTrue($valid);
        } catch (ParseException) {
            self::assertFalse($valid);
        }

        // Inspect the long-lived adapter without relying on allocator or GC timing.
        $retainedTokens = 0;
        foreach ((array) $this->parser as $property) {
            if ($property instanceof Parser) {
                $retainedTokens += \count($property->getTokens());
            }
        }
        self::assertSame(0, $retainedTokens);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function provideParserInputs(): iterable
    {
        yield 'success' => ['<?php class A {}', true];
        yield 'syntax error' => ['<?php class B {', false];
    }

    #[Test]
    public function itAllowsCustomParserInjection(): void
    {
        $mockParser = $this->createMock(Parser::class);
        $mockParser->expects(self::once())
            ->method('parse')
            ->with('<?php class A {}')
            ->willReturn([]);

        $parser = new PhpFileParser($mockParser);
        self::assertSame([], $parser->parseContent(new SplFileInfo('/virtual/source.php'), '<?php class A {}'));
    }

    #[Test]
    public function itReusesTheInjectedParserAndLeavesItsTokensAvailable(): void
    {
        $injected = (new ParserFactory())->createForNewestSupportedVersion();
        $parser = new PhpFileParser($injected);
        $file = new SplFileInfo('/virtual/source.php');

        foreach (['First', 'Second'] as $name) {
            $parser->parseContent($file, "<?php class {$name} {}");
            self::assertContains($name, array_column($injected->getTokens(), 'text'));
        }
    }

    #[Test]
    public function itThrowsExceptionWhenParserReturnsNull(): void
    {
        $mockParser = self::createStub(Parser::class);
        $mockParser->method('parse')
            ->willReturn(null);

        $fileParser = new PhpFileParser($mockParser);
        $file = new SplFileInfo($this->fixturesPath . '/ValidClass.php');

        self::expectException(ParseException::class);
        self::expectExceptionMessage('Parser returned null');

        $this->parseFile($fileParser, $file);
    }

    #[Test]
    public function itPreservesPreviousExceptionOnParseError(): void
    {
        $originalException = new RuntimeException('Original error');

        $mockParser = self::createStub(Parser::class);
        $mockParser->method('parse')
            ->willThrowException($originalException);

        $fileParser = new PhpFileParser($mockParser);
        $file = new SplFileInfo($this->fixturesPath . '/ValidClass.php');

        try {
            $this->parseFile($fileParser, $file);
            self::fail('Expected ParseException was not thrown');
        } catch (ParseException $e) {
            self::assertSame($originalException, $e->getPrevious());
            self::assertStringContainsString('Original error', $e->getMessage());
        }
    }

    #[Test]
    #[DataProvider('providePartialFunctionApplications')]
    public function itParsesPartialFunctionApplication(string $call, bool $nullsafe): void
    {
        $ast = $this->parser->parseContent(new SplFileInfo('/virtual/partial.php'), '<?php ' . $call . ';');

        $statement = $ast[0];
        self::assertInstanceOf(Expression::class, $statement);
        $callLike = $statement->expr;
        self::assertInstanceOf(CallLike::class, $callLike);
        self::assertTrue($callLike->isPartialFunctionApplication());
        self::assertSame($nullsafe, $callLike instanceof NullsafeMethodCall);
        self::assertNotEmpty((new NodeFinder())->findInstanceOf($ast, ArgPlaceholder::class));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function providePartialFunctionApplications(): iterable
    {
        yield 'function with a bound argument' => ['f(?, 1)', false];
        yield 'method' => ['$o->m(?)', false];
        yield 'nullsafe method' => ['$o?->m(\'x\', ?)', true];
        yield 'static method with a named placeholder' => ['C::m(?, n: ?)', false];
        yield 'function with a variadic placeholder' => ['f(?, ...)', false];
    }

    /** @return array<Node> */
    private function parseFile(FileParserInterface $parser, SplFileInfo $file): array
    {
        $content = file_get_contents($file->getPathname());
        self::assertIsString($content);

        return $parser->parseContent($file, $content);
    }
}
