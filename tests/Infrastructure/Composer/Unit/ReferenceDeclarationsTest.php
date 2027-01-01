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
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentBinding;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Composer\Comparison\ComparedInstall;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservation;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\ReferenceDeclarations;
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
        $attempts = $reader->declarationAttempts(12);
        self::assertTrue($attempts->begin());
        $base = $reader->supertypesOf('Lib\Base');
        $broken = $reader->supertypesOf('Lib\Broken');
        $missing = $reader->supertypesOf("Lib\\Other\xff");
        $source = $attempts->referenceSource();
        self::assertTrue($source->isConfigured());
        self::assertSame($base, $source->supertypesOf('Lib\Base'));
        self::assertSame($broken, $source->supertypesOf('Lib\Broken'));
        self::assertSame($missing, $source->supertypesOf("Lib\\Other\xff"));
        self::assertFalse($source->supertypesOf('Lib\BASE')->placed);
        $alternate = $source->supertypesOf('\Lib\Base');
        self::assertNotSame($base, $alternate);
        self::assertEquals($base, $alternate);
        self::assertSame($alternate, $attempts->referenceSource()->supertypesOf('\Lib\Base'));
        $result = $attempts->finish();
        self::assertNotNull($result);
        self::assertSame([true, 'Lib\Base', 'Lib\Broken', "Lib\\Other\xff", 'Lib\BASE', '\Lib\Base', '\Lib\Base'], $result['referenceDemands']);
        self::assertSame(['Lib\Base', 'Lib\Broken', "Lib\\Other\xff", 'Lib\BASE', '\Lib\Base'], array_column($result['events'], 'request'));
        self::assertUnavailable($source);
    }

    #[Test]
    public function itLeavesOrdinaryRereadsIndependentAndRevokesOnConflict(): void
    {
        $reader = new DeclaredSupertypeReader($this->map());
        $attempts = $reader->declarationAttempts(3);
        self::assertTrue($attempts->begin());
        $base = $reader->supertypesOf('Lib\Base');
        $source = $attempts->referenceSource();
        file_put_contents($this->root . '/lib/Base.php', '<?php namespace Lib; class Base extends Changed {}');
        self::assertSame($base, $source->supertypesOf('Lib\Base'));
        self::assertSame('Lib\Changed', $reader->supertypesOf('Lib\Base')->parent);
        self::assertUnavailable($source);
        self::assertNull($attempts->finish());
    }

    #[Test]
    public function itSharesThePlacementSnapshotUntilReanchored(): void
    {
        $map = $this->map();
        $reader = new DeclaredSupertypeReader($map);
        $attempts = $reader->declarationAttempts(4);
        self::assertTrue($attempts->begin());
        $source = $attempts->referenceSource();
        self::assertFalse($source->supertypesOf('Lib\Later')->placed);
        file_put_contents($this->root . '/lib/Later.php', '<?php namespace Lib; class Later {}');
        clearstatcache(true);
        self::assertFalse($reader->supertypesOf('Lib\Later')->placed);
        $map->pointAt($this->root, []);
        self::assertUnavailable($source);
        self::assertNull($attempts->finish());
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
        $attempts = $reader->declarationAttempts(4);
        self::assertTrue($attempts->begin());
        $source = $attempts->referenceSource();
        $slot = (new ReflectionProperty($reader, 'observation'))->getValue($reader);
        self::assertInstanceOf(DeclarationObservation::class, $slot);
        $held = (new ReflectionProperty($slot, 'journal'))->getValue($slot);
        if ($end === 'movement') {
            $comparison->begin();
            $comparison->end();
            self::assertUnavailable($source);
            self::assertNull($attempts->finish());
        } elseif ($end === 'finish') {
            self::assertNotNull($attempts->finish());
        } else {
            $attempts->abort();
        }
        $attempts = $reader->declarationAttempts(1);
        self::assertTrue($attempts->begin());
        self::assertUnavailable($source);
        self::assertNotNull($held);
        self::assertTrue($attempts->referenceSource()->isConfigured());
        self::assertSame(['configured' => true, 'events' => [], 'referenceDemands' => [true]], $attempts->finish());
    }

    #[Test]
    public function itCannotIssueAReferenceWithoutAnInterval(): void
    {
        $reader = new DeclaredSupertypeReader($this->map());
        $this->expectException(DeclarationObservationUnavailable::class);
        $reader->declarationAttempts(1)->referenceSource();
    }

    #[Test]
    public function itRejectsAnExpiredOwnerEvenIfTheJournalSurvives(): void
    {
        $map = $this->map();
        $comparison = new ComparedInstall($map);
        $weakMap = WeakReference::create($map);
        $weakComparison = WeakReference::create($comparison);
        $reader = new DeclaredSupertypeReader($map, comparison: $comparison);
        $attempts = $reader->declarationAttempts(4);
        self::assertTrue($attempts->begin());
        $reader->supertypesOf('Lib\Base');
        $source = $attempts->referenceSource();
        $slot = (new ReflectionProperty($reader, 'observation'))->getValue($reader);
        self::assertInstanceOf(DeclarationObservation::class, $slot);
        $held = (new ReflectionProperty($slot, 'journal'))->getValue($slot);
        unset($reader, $map, $comparison);
        self::assertNull($weakMap->get());
        self::assertNull($weakComparison->get());
        self::assertUnavailable($source);
        self::assertNotNull($held);
    }

    #[Test]
    #[TestWith(['configuration'])]
    #[TestWith(['known'])]
    public function itCannotReuseAnAnswerWithNoBudgetLeft(string $question): void
    {
        $reader = new DeclaredSupertypeReader($this->map());
        $attempts = $reader->declarationAttempts(1);
        self::assertTrue($attempts->begin());
        $source = $attempts->referenceSource();
        $base = $reader->supertypesOf('Lib\Base');
        try {
            if ($question === 'configuration') {
                $source->isConfigured();
            } else {
                $source->supertypesOf('Lib\Base');
            }
            self::fail('Every reference demand consumes one slot.');
        } catch (DeclarationObservationUnavailable) {
            self::assertNull($attempts->finish());
            self::assertEquals($base, $reader->supertypesOf('Lib\Base'));
        }
    }

    #[Test]
    public function itCannotIssueANewSourceWhileTheParserIsReading(): void
    {
        $parser = self::createStub(Parser::class);
        $reader = new DeclaredSupertypeReader($this->map(), $parser);
        $attempts = $reader->declarationAttempts(3);
        $parser->method('parse')->willReturnCallback(static function () use ($attempts): array {
            try {
                $attempts->referenceSource();
                self::fail('Nested source creation must fail.');
            } catch (DeclarationObservationUnavailable) {
                return [];
            }
        });
        self::assertTrue($attempts->begin());
        self::assertNotNull($reader->supertypesOf('Lib\Base')->unreadable);
        self::assertNull($attempts->finish());
        $attempts = $reader->declarationAttempts(1);
        self::assertTrue($attempts->begin());
        self::assertTrue($attempts->referenceSource()->isConfigured());
        self::assertNotNull($attempts->finish());
    }

    #[Test]
    public function itRefusesAColdLookupBeforeParsingWhenOnlyOneSlotRemains(): void
    {
        $parser = $this->createMock(Parser::class);
        $parser->expects(self::never())->method('parse');
        $reader = new DeclaredSupertypeReader($this->map(), $parser);
        $attempts = $reader->declarationAttempts(1);
        self::assertTrue($attempts->begin());
        $source = $attempts->referenceSource();
        $this->expectException(DeclarationObservationUnavailable::class);
        try {
            $source->supertypesOf('Lib\Base');
        } finally {
            self::assertNull($attempts->finish());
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
        $attempts = $reader->declarationAttempts(5);
        self::assertTrue($attempts->begin());
        $source = $attempts->referenceSource();
        $parser->method('parse')->willReturnCallback(static function () use ($attempts, $source, $action): array {
            if ($action === 'finish') {
                self::assertNull($attempts->finish());
            } elseif ($action === 'discard') {
                $attempts->abort();
            } else {
                self::assertUnavailable($source);
            }

            return [];
        });
        $this->expectException(DeclarationObservationUnavailable::class);
        try {
            $source->supertypesOf('Lib\Base');
        } finally {
            self::assertNull($attempts->finish());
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
        $attempts = $reader->declarationAttempts(2);
        self::assertTrue($attempts->begin());
        $source = $attempts->referenceSource();
        $old = ini_set('zend.exception_ignore_args', $ignore);
        self::assertNotFalse($old);
        try {
            $source->supertypesOf('Lib\Base');
            self::fail('Expected a parser failure.');
        } catch (RuntimeException $held) {
            self::assertSame('Unexpected parser failure', $held->getMessage());
            self::assertNull($attempts->finish());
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
        $attempts = $reader->declarationAttempts($limit);
        self::assertTrue($attempts->begin());
        if ($scenario === 'warm' || $scenario === 'transitive') {
            $reader->supertypesOf('Lib\Base');
        }
        if ($scenario === 'short') {
            $this->expectException(DeclarationObservationUnavailable::class);
        }
        $binding = AssignmentBinding::forReference($policy->configuredViews())->reference($graph, [$a], $scenario === 'ordinary' ? $reader : $attempts->referenceSource(), null, []);
        $result = $attempts->finish();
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
