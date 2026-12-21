<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Composer\Unit;

use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Composer\Comparison\ComparedInstall;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclarationObservationUnavailable;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\ReferenceDeclarations;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use WeakReference;

#[CoversClass(ReferenceDeclarations::class)]
#[CoversClass(DeclaredSupertypeReader::class)]
final class ReferenceDeclarationsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx_reference_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/lib', 0o700, true);
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"Lib\\\\":"lib/"}}}');
        file_put_contents($this->root . '/lib/Base.php', '<?php namespace Lib; class Base {}');
        file_put_contents($this->root . '/lib/Broken.php', '<?php namespace Lib; class Broken {');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itReusesOnlyExactAnswersIncludingMissesAndUnreadableDeclarations(): void
    {
        $parser = $this->createMock(Parser::class);
        $parser->expects(self::exactly(3))->method('parse')->willReturnCallback((new ParserFactory())->createForHostVersion()->parse(...));
        $reader = new DeclaredSupertypeReader($this->map(), $parser);
        $reader->beginObservation(12);
        $base = $reader->supertypesOf('Lib\Base');
        $broken = $reader->supertypesOf('Lib\Broken');
        $missing = $reader->supertypesOf("Lib\\Other\xff");
        $source = $reader->referenceSource();
        self::assertTrue($source->isConfigured());
        self::assertSame($base, $source->supertypesOf('Lib\Base'));
        self::assertSame($broken, $source->supertypesOf('Lib\Broken'));
        self::assertSame($missing, $source->supertypesOf("Lib\\Other\xff"));
        self::assertFalse($source->supertypesOf('Lib\BASE')->placed);
        $alternate = $source->supertypesOf('\Lib\Base');
        self::assertNotSame($base, $alternate);
        self::assertEquals($base, $alternate);
        self::assertSame($alternate, $reader->referenceSource()->supertypesOf('\Lib\Base'));
        $result = $reader->finishObservation();
        self::assertNotNull($result);
        self::assertSame([true, 'Lib\Base', 'Lib\Broken', "Lib\\Other\xff", 'Lib\BASE', '\Lib\Base', '\Lib\Base'], $result['referenceDemands']);
        self::assertSame(['Lib\Base', 'Lib\Broken', "Lib\\Other\xff", 'Lib\BASE', '\Lib\Base'], array_column($result['events'], 'request'));
        self::assertUnavailable($source);
    }

    #[Test]
    public function itLeavesOrdinaryRereadsIndependentAndRevokesOnConflict(): void
    {
        $reader = new DeclaredSupertypeReader($this->map());
        $reader->beginObservation(3);
        $base = $reader->supertypesOf('Lib\Base');
        $source = $reader->referenceSource();
        file_put_contents($this->root . '/lib/Base.php', '<?php namespace Lib; class Base extends Changed {}');
        self::assertSame($base, $source->supertypesOf('Lib\Base'));
        self::assertSame('Lib\Changed', $reader->supertypesOf('Lib\Base')->parent);
        self::assertUnavailable($source);
        self::assertNull($reader->finishObservation());
    }

    #[Test]
    public function itSharesThePlacementSnapshotUntilReanchored(): void
    {
        $map = $this->map();
        $reader = new DeclaredSupertypeReader($map);
        $reader->beginObservation(4);
        $source = $reader->referenceSource();
        self::assertFalse($source->supertypesOf('Lib\Later')->placed);
        file_put_contents($this->root . '/lib/Later.php', '<?php namespace Lib; class Later {}');
        clearstatcache(true);
        self::assertFalse($reader->supertypesOf('Lib\Later')->placed);
        $map->pointAt($this->root, []);
        self::assertUnavailable($source);
        self::assertNull($reader->finishObservation());
        self::assertTrue($reader->supertypesOf('Lib\Later')->placed);
    }

    #[Test]
    #[TestWith(['finish'])]
    #[TestWith(['discard'])]
    #[TestWith(['movement'])]
    public function itNeverReachesTheNextAttemptEvenWithTheOldJournalRetained(string $end): void
    {
        $map = $this->map();
        $comparison = new ComparedInstall($map);
        $reader = new DeclaredSupertypeReader($map, comparison: $comparison);
        $reader->beginObservation(4);
        $source = $reader->referenceSource();
        $held = (new ReflectionProperty($reader, 'journal'))->getValue($reader);
        if ($end === 'movement') {
            $comparison->begin();
            $comparison->end();
            self::assertUnavailable($source);
            self::assertNull($reader->finishObservation());
        } elseif ($end === 'finish') {
            self::assertNotNull($reader->finishObservation());
        } else {
            $reader->discardObservation();
        }
        $reader->beginObservation(1);
        self::assertUnavailable($source);
        self::assertNotNull($held);
        self::assertTrue($reader->referenceSource()->isConfigured());
        self::assertSame(['configured' => true, 'events' => [], 'referenceDemands' => [true]], $reader->finishObservation());
    }

    #[Test]
    public function itCannotIssueAReferenceWithoutAnInterval(): void
    {
        $reader = new DeclaredSupertypeReader($this->map());
        $this->expectException(DeclarationObservationUnavailable::class);
        $reader->referenceSource();
    }

    #[Test]
    public function itRejectsAnExpiredOwnerEvenIfTheJournalSurvives(): void
    {
        $reader = new DeclaredSupertypeReader($this->map());
        $reader->beginObservation(4);
        $reader->supertypesOf('Lib\Base');
        $source = $reader->referenceSource();
        $held = (new ReflectionProperty($reader, 'journal'))->getValue($reader);
        unset($reader);
        self::assertUnavailable($source);
        self::assertNotNull($held);
    }

    #[Test]
    #[TestWith(['configuration'])]
    #[TestWith(['known'])]
    public function itCannotReuseAnAnswerWithNoBudgetLeft(string $question): void
    {
        $reader = new DeclaredSupertypeReader($this->map());
        $reader->beginObservation(1);
        $source = $reader->referenceSource();
        $base = $reader->supertypesOf('Lib\Base');
        try {
            if ($question === 'configuration') {
                $source->isConfigured();
            } else {
                $source->supertypesOf('Lib\Base');
            }
            self::fail('Every reference demand consumes one slot.');
        } catch (DeclarationObservationUnavailable) {
            self::assertNull($reader->finishObservation());
            self::assertEquals($base, $reader->supertypesOf('Lib\Base'));
        }
    }

    #[Test]
    public function itCannotIssueANewSourceWhileTheParserIsReading(): void
    {
        $parser = self::createStub(Parser::class);
        $reader = new DeclaredSupertypeReader($this->map(), $parser);
        $parser->method('parse')->willReturnCallback(static function () use ($reader): array {
            try {
                $reader->referenceSource();
                self::fail('Nested source creation must fail.');
            } catch (DeclarationObservationUnavailable) {
                return [];
            }
        });
        $reader->beginObservation(3);
        self::assertNotNull($reader->supertypesOf('Lib\Base')->unreadable);
        self::assertNull($reader->finishObservation());
        $reader->beginObservation(1);
        self::assertTrue($reader->referenceSource()->isConfigured());
        self::assertNotNull($reader->finishObservation());
    }

    #[Test]
    public function itRefusesAColdLookupBeforeParsingWhenOnlyOneSlotRemains(): void
    {
        $parser = $this->createMock(Parser::class);
        $parser->expects(self::never())->method('parse');
        $reader = new DeclaredSupertypeReader($this->map(), $parser);
        $reader->beginObservation(1);
        $source = $reader->referenceSource();
        $this->expectException(DeclarationObservationUnavailable::class);
        try {
            $source->supertypesOf('Lib\Base');
        } finally {
            self::assertNull($reader->finishObservation());
        }
    }

    #[Test]
    #[TestWith(['discard'])]
    #[TestWith(['finish'])]
    #[TestWith(['nested'])]
    public function itRevalidatesAfterAColdRead(string $action): void
    {
        $parser = self::createStub(Parser::class);
        $reader = new DeclaredSupertypeReader($this->map(), $parser);
        $reader->beginObservation(5);
        $source = $reader->referenceSource();
        $parser->method('parse')->willReturnCallback(static function () use ($reader, $source, $action): array {
            if ($action === 'finish') {
                self::assertNull($reader->finishObservation());
            } elseif ($action === 'discard') {
                $reader->discardObservation();
            } else {
                self::assertUnavailable($source);
            }

            return [];
        });
        $this->expectException(DeclarationObservationUnavailable::class);
        try {
            $source->supertypesOf('Lib\Base');
        } finally {
            self::assertNull($reader->finishObservation());
        }
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['1'])]
    public function itDoesNotRetainTheInstallThroughAColdFailure(string $ignore): void
    {
        $parser = self::createStub(Parser::class);
        $parser->method('parse')->willReturnCallback(static function (): never {
            throw new RuntimeException('Unexpected parser failure');
        });
        $map = $this->map();
        $weak = WeakReference::create($map);
        $reader = new DeclaredSupertypeReader($map, $parser);
        $reader->beginObservation(2);
        $source = $reader->referenceSource();
        $old = ini_set('zend.exception_ignore_args', $ignore);
        self::assertNotFalse($old);
        try {
            $source->supertypesOf('Lib\Base');
            self::fail('Expected a parser failure.');
        } catch (RuntimeException $held) {
            self::assertSame('Unexpected parser failure', $held->getMessage());
            self::assertNull($reader->finishObservation());
            unset($reader, $map);
            self::assertNull($weak->get());
            self::assertUnavailable($source);
        } finally {
            ini_set('zend.exception_ignore_args', $old);
        }
    }

    #[Test]
    #[TestWith(['cold', 3])]
    #[TestWith(['warm', 3])]
    #[TestWith(['short', 2])]
    #[TestWith(['unconfigured', 1])]
    #[TestWith(['ordinary', 2])]
    #[TestWith(['transitive', 6])]
    public function itChargesTheActualAssignmentQuestions(string $scenario, int $limit): void
    {
        if ($scenario === 'transitive') {
            file_put_contents($this->root . '/lib/Base.php', '<?php namespace Lib; class Base extends Root {}');
            file_put_contents($this->root . '/lib/Root.php', '<?php namespace Lib; class Root {}');
        }
        $a = SymbolPath::fromClassFqn('App\A');
        $declaration = DeclarationPath::of($a, RelativePath::fromString('a.php'), DeclarationOrdinal::fromRank(0));
        $edges = AdjacencyGraphBuilder::typed(['App\A' => [['Lib\Base', DependencyType::Extends]]]);
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build(
            array_values($edges->getAllDependencies()),
            [ClassLikeDeclaration::of($declaration, ClassType::Class_, false, false)],
        )->graph;
        $live = $this->createMock(ExternalSupertypeSourceInterface::class);
        $live->expects(self::never())->method('isConfigured');
        $live->expects(self::never())->method('supertypesOf');
        $policy = new ArchitecturePolicy(install: $live);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'app', 'patterns' => ['App\**']]],
        ])));
        $map = $scenario === 'unconfigured' ? new ComposerAutoloadMap(new ComposerManifestReader()) : $this->map();
        $weak = WeakReference::create($map);
        $reader = new DeclaredSupertypeReader($map);
        $reader->beginObservation($limit);
        if ($scenario === 'warm' || $scenario === 'transitive') {
            $reader->supertypesOf('Lib\Base');
        }
        if ($scenario === 'short') {
            $this->expectException(DeclarationObservationUnavailable::class);
        }
        $binding = $policy->assignmentReference($graph, [$a], $scenario === 'ordinary' ? $reader : $reader->referenceSource());
        $result = $reader->finishObservation();
        self::assertNotNull($result);
        if ($scenario === 'ordinary') {
            self::assertSame([], $result['referenceDemands']);
            self::assertCount(2, $result['events']);

            return;
        }
        unset($reader, $map);
        self::assertNull($weak->get());
        $expected = match ($scenario) {
            'unconfigured' => [false],
            'transitive' => [true, 'Lib\Base', true, 'Lib\Root'],
            default => [true, 'Lib\Base'],
        };
        self::assertSame($expected, $result['referenceDemands']);
        self::assertCount($limit - \count($expected), $result['events']);
        if ($scenario === 'transitive') {
            self::assertSame(['Lib\Base', 'Lib\Root'], $binding->context('App\A')->parentClasses);
        }
        self::assertCount(2, iterator_to_array($binding->assignments()));
    }

    private static function assertUnavailable(ReferenceDeclarations $source): void
    {
        foreach ([$source->isConfigured(...), static fn() => $source->supertypesOf('Lib\Base')] as $call) {
            try {
                $call();
                self::fail('An unavailable source must not return an answer.');
            } catch (DeclarationObservationUnavailable $error) {
                self::assertSame('', $error->getMessage());
            }
        }
    }

    private function map(): ComposerAutoloadMap
    {
        $map = new ComposerAutoloadMap(new ComposerManifestReader());
        $map->pointAt($this->root, []);

        return $map;
    }
}
