<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration\Movement;

use Closure;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection;
use Qualimetrix\Analysis\Run\Collection\DeclarationTraversal;
use Qualimetrix\Analysis\Run\Collection\MatchedSourceVersion;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionPhaseOutput;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\AuthoredExclude;
use Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Movement\BaseSourceInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Analysis\Run\Contract\Movement\SourceChange;
use Qualimetrix\Analysis\Run\Contract\Movement\SourceSide;
use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\ProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\ProjectWalk;
use Qualimetrix\Analysis\Run\Movement\PreviousGraph;
use Qualimetrix\Analysis\Run\Movement\PreviousGraphResult;
use Qualimetrix\Analysis\Run\Source\GeneratedHeader;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Pattern\PathPattern;
use Qualimetrix\Core\Pattern\SelectorDefinition;
use Qualimetrix\Core\Pattern\SelectorKind;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;
use Qualimetrix\Infrastructure\Ast\PhpFileParser;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use WeakReference;

#[CoversClass(PreviousGraph::class)]
final class PreviousGraphTest extends TestCase
{
    private const string GENERATED = "<?php\n// @generated\nclass Generated {}";

    private string $root;
    private RunConfiguration $run;
    private DiscoveredProjectFiles $discovery;
    private PreviousGraph $previous;

    /** @var list<WeakReference<DeclarationTraversal>> */
    private array $traversals = [];

    /** @var list<list<string>> */
    private array $batches = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx-previous-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src', 0700, true);
        $this->previous = new PreviousGraph(
            new DependencyGraphBuilder(self::createStub(ExternalClassSpellingInterface::class)),
            function (): DeclarationTraversal {
                $traversal = self::traversal();
                $this->traversals[] = WeakReference::create($traversal);

                return $traversal;
            },
        );
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    #[Test]
    public function itResolvesEachHistoricalImportInItsOwnTraversal(): void
    {
        $files = ['src/A.php' => '<?php use Live\Item as I; /** @return I */ class A {}'];
        $this->discover($files);
        foreach (['First', 'Second'] as $namespace) {
            $old = self::side('src/A.php', "<?php use $namespace\\Item as I; /** @return I */ class A {}");
            $result = $this->rebuild([new SourceChange($old, self::side('src/A.php', $files['src/A.php']), false)], $files);
            self::assertNotNull($result->graph);
            self::assertSame([$namespace . '\Item'], array_map(
                static fn($edge) => $edge->targetLogical()->toString(),
                $result->graph->getAllDependencies(),
            ));
        }
    }

    #[Test]
    public function itReplacesRawSourcesTogetherAndRetainsIncomingAndDeclarationOnlyEdges(): void
    {
        $files = [
            'src/Keep.php' => '<?php class Child extends ParentType {}',
            'src/New.php' => '<?php class NewType extends Removed {}',
            'src/Added.php' => '<?php class Added {}',
        ];
        $this->discover($files);
        $old = self::side('src/Old.php', '<?php class ParentType implements \JsonSerializable {} trait Alone {}');
        $result = $this->rebuild([
            new SourceChange($old, self::side('src/New.php', $files['src/New.php']), true),
            new SourceChange(null, self::side('src/Added.php', $files['src/Added.php']), false),
            new SourceChange(self::side('src/Deleted.php', '<?php interface Gone {}'), null, false),
        ], $files);

        self::assertNull($result->failure);
        self::assertNotNull($result->graph);
        self::assertEquals(['src/New.php' => $old->path, 'src/Added.php' => null], $result->changed);
        self::assertSame([['src/Old.php', 'src/Deleted.php']], $this->batches);
        self::assertCount(1, $this->traversals);
        self::assertNull($this->traversals[0]->get());
        self::assertSame([
            'declaration:class:Child@src/Keep.php',
            'declaration:class:ParentType@src/Old.php',
            'declaration:class:Alone@src/Old.php',
            'declaration:class:Gone@src/Deleted.php',
        ], array_map(static fn($fact) => $fact->declaration->toCanonical(), $result->graph->getClassLikeDeclarations()));
        self::assertSame(['ParentType', 'JsonSerializable'], array_map(
            static fn($edge) => $edge->targetLogical()->toString(),
            $result->graph->getDeclarationDependencies(),
        ));
    }

    #[Test]
    public function itDistinguishesImportsCopiesAndSwappedPathsWithoutReadingExcludedOrLinkBytes(): void
    {
        $files = array_fill_keys(['src/A.php', 'src/B.php', 'src/C.php', 'src/D.php', 'src/E.php', 'src/F.php'], '');
        $this->discover($files);
        $a = self::side('src/A.php');
        $b = self::side('src/B.php');
        $result = $this->rebuild([
            new SourceChange($a, $b, true),
            new SourceChange($b, $a, true),
            new SourceChange(null, self::side('src/C.php'), false),
            new SourceChange(null, self::side('src/D.php'), true),
            new SourceChange(self::linkSide('src/E.php'), self::side('src/E.php'), false),
            new SourceChange(self::side('src/hidden/X.php', null), self::side('src/F.php'), true),
            new SourceChange(self::side('src/Was.php'), self::linkSide('src/Was.php'), false),
            new SourceChange(self::side('src/Out.php'), self::side('outside/Out.php', null), true),
        ], $files);

        self::assertNotNull($result->graph);
        self::assertSame([['src/A.php', 'src/B.php', 'src/Was.php', 'src/Out.php']], $this->batches);
        self::assertEquals([
            'src/A.php' => $b->path,
            'src/B.php' => $a->path,
            'src/C.php' => null,
            'src/D.php' => false,
            'src/E.php' => false,
            'src/F.php' => false,
        ], $result->changed);
        self::assertNull($result->changed['src/C.php']);
        self::assertFalse($result->changed['src/D.php']);
        self::assertFalse($result->changed['src/E.php']);
        self::assertFalse($result->changed['src/F.php']);
    }

    #[Test]
    public function itAppliesGeneratedPolicyIndependentlyToEachSide(): void
    {
        $files = ['src/A.php' => self::GENERATED, 'src/B.php' => ''];
        $changes = [
            new SourceChange(self::side('src/A.php', '<?php class OldType {}'), self::side('src/A.php', self::GENERATED), false),
            new SourceChange(self::side('src/B.php', self::GENERATED), self::side('src/B.php'), false),
        ];
        $this->discover($files);
        $result = $this->rebuild($changes, ['src/B.php' => '']);
        self::assertNotNull($result->graph);
        self::assertCount(1, $result->graph->getClassLikeDeclarations());
        self::assertSame(['src/B.php' => false], $result->changed);

        $this->discover($files, GeneratedFilePolicy::Include);
        $result = $this->rebuild($changes, $files);
        self::assertNotNull($result->graph);
        self::assertCount(2, $result->graph->getClassLikeDeclarations());
        self::assertSame(['src/A.php' => null, 'src/B.php' => null], $result->changed);
    }

    #[Test]
    public function itRefusesBothGeneratedDiscrepanciesAndAChangedBodyUnderTheSameHeader(): void
    {
        $this->discover(['src/A.php' => self::GENERATED, 'src/B.php' => '', 'src/C.php' => self::GENERATED]);
        file_put_contents($this->root . '/src/A.php', '');
        file_put_contents($this->root . '/src/C.php', self::GENERATED . "\n");
        $result = $this->rebuild([
            new SourceChange(null, self::side('src/A.php'), false),
            new SourceChange(null, self::side('src/B.php', self::GENERATED), false),
            new SourceChange(null, self::side('src/C.php', self::GENERATED), false),
        ], ['src/B.php' => self::GENERATED]);
        self::assertSame(['unconfirmed-generated-source' => 2, 'generated-policy-mismatch' => 1], $result->failure?->reasons);
        self::assertSame([], $this->batches);
    }

    #[Test]
    public function itCountsAllKnownFailuresBeforeReadingAnyBaseEvenWhenTheSampleIsFull(): void
    {
        $this->discover(['src/A.php' => '', 'src/B.php' => self::GENERATED, 'src/C.php' => '']);
        $changes = [
            new SourceChange(self::side('src/A.php'), null, false),
            new SourceChange(self::side('src/B.php'), null, false),
            new SourceChange(self::side('src/C.php', null), self::side('src/C.php', 'other'), false),
        ];
        foreach (range(1, 6) as $number) {
            $changes[] = new SourceChange(null, self::side("src/Absent$number.php"), false);
        }
        $result = $this->rebuild($changes, ['src/A.php' => '', 'src/C.php' => '']);
        self::assertNull($result->graph);
        self::assertSame([], $result->changed);
        self::assertNotNull($result->failure);
        self::assertSame('unavailable', $result->failure->status);
        self::assertSame([
            'unexpected-current-source' => 2,
            'missing-previous-version' => 1,
            'current-version-mismatch' => 1,
            'missing-current-source' => 6,
        ], $result->failure->reasons);
        self::assertSame(['src/A.php', 'src/B.php', 'src/C.php', 'src/Absent1.php', 'src/Absent2.php'], $result->failure->samples);
        self::assertSame([], $this->batches);
        self::assertSame([], $this->traversals);
    }

    #[Test]
    public function itRejectsShadowedTargetsAndRetargetedDirectoryRoots(): void
    {
        file_put_contents($this->root . '/src/A.php', '');
        symlink($this->root . '/src/A.php', $this->root . '/Alias.php');
        $this->discover([], roots: ['Alias.php', 'src/A.php']);
        $change = new SourceChange(null, self::side('src/A.php'), false);
        $result = $this->rebuild([$change], ['src/A.php' => '']);
        self::assertSame(['ambiguous-alias' => 1], $result->failure?->reasons);

        symlink($this->root . '/src', $this->root . '/Alias');
        $this->discover([], roots: ['Alias']);
        unlink($this->root . '/Alias');
        symlink($this->root, $this->root . '/Alias');
        $result = $this->rebuild([$change], ['src/A.php' => '']);
        self::assertSame(['unconfirmed-selection' => 1], $result->failure?->reasons);
        self::assertSame([], $result->failure->samples);
    }

    #[Test]
    public function itSeparatesEmptySelectionFromMissingOrConflictingEvidence(): void
    {
        $this->discover(['src/A.php' => self::GENERATED]);
        $result = $this->rebuild([
            new SourceChange(self::side('src/hidden/Old.php', null), self::side('src/vendor/New.php', null), true),
            new SourceChange(null, self::side('src/A.php', self::GENERATED), false),
        ]);
        self::assertNull($result->graph);
        self::assertNull($result->failure);
        self::assertNull($this->rebuild([])->failure);
        self::assertNotNull($this->rebuild(null)->failure);
        $deleted = new SourceChange(self::side('src/Old.php'), null, false);
        self::assertSame(['duplicate-source' => 1], $this->rebuild([$deleted, $deleted])->failure?->reasons);
        self::assertSame([], $this->batches);
        self::assertSame([], $this->traversals);
    }

    #[Test]
    public function itRequiresFinalMatchesForEmptyFilesAndIgnoresLineCompatibility(): void
    {
        $this->discover(['src/Empty.php' => '']);
        $add = new SourceChange(null, self::side('src/Empty.php'), false);
        $missing = $this->rebuild([$add]);
        self::assertSame(['current-version-mismatch' => 1], $missing->failure?->reasons);
        $unknown = $this->rebuild([new SourceChange(null, self::side('src/Empty.php', null), false)], ['src/Empty.php' => '']);
        self::assertSame(['missing-current-version' => 1], $unknown->failure?->reasons);
        $result = $this->rebuild([$add], ['src/Empty.php' => '']);
        self::assertNotNull($result->graph);
        self::assertSame(['src/Empty.php' => null], $result->changed);
        self::assertSame([], $this->batches);
        self::assertSame([], $this->traversals);
    }

    #[Test]
    public function itProvesAnEmptyDeltaAfterReadingOnlyGeneratedPreviousBytes(): void
    {
        $this->discover([]);
        $result = $this->rebuild([new SourceChange(self::side('src/Gone.php', "<?php\n// @generated\nbroken"), null, false)]);
        self::assertSame([['src/Gone.php']], $this->batches);
        self::assertNull($result->graph);
        self::assertNull($result->failure);
        self::assertSame([], $result->changed);
    }

    #[Test]
    public function itDiscardsPartialBatchesAndReleasesTraversalEvenOnFailure(): void
    {
        $this->discover([]);
        $valid = new SourceChange(self::side('src/A.php', '<?php class Before {}'), null, false);
        $invalid = new SourceChange(self::side('src/B.php', '<?php broken'), null, false);
        $broken = $this->rebuild([$valid, $invalid]);
        self::assertNull($broken->graph);
        self::assertSame(['src/B.php'], $broken->failure?->samples);
        self::assertNull($this->traversals[0]->get());
        $source = self::source(static function (array $versions, Closure $accept): void {
            $accept('src/A.php', $versions['src/A.php']->key());
            throw new RuntimeException('Batch failed');
        });
        $failed = $this->rebuild([$valid], source: $source);
        self::assertNull($failed->graph);
        self::assertSame(['previous-read-failed' => 1], $failed->failure?->reasons);
        self::assertSame([], $failed->failure->samples);
        self::assertNull($this->traversals[1]->get());
        $retry = $this->rebuild([$valid]);
        self::assertNotNull($retry->graph);
        self::assertCount(1, $retry->graph->getClassLikeDeclarations());
        self::assertCount(3, $this->traversals);
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $roots
     */
    private function discover(array $files, GeneratedFilePolicy $policy = GeneratedFilePolicy::Exclude, array $roots = ['src']): void
    {
        foreach ($files as $name => $bytes) {
            file_put_contents($this->root . '/' . $name, $bytes);
        }
        $root = AbsolutePath::fromString($this->root);
        $paths = array_map(fn(string $path) => AbsolutePath::fromString($this->root . '/' . $path), $roots);
        $universe = new ProjectScopeUniverse($root, true, [], [], [], true, [], (new ComposerManifestReader())->read($root));
        $hidden = new PathPattern(new SelectorDefinition(SelectorKind::Exact, 'src/hidden'));
        $this->run = new RunConfiguration(
            [$hidden],
            $root,
            $policy,
            new ProjectScopeMeasurement($universe, $paths, ProjectScopeState::Covered, []),
            [new AuthoredExclude($hidden, [ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'qmx.yaml')])],
            AutoloadDevPolicy::Exclude,
        );
        $this->discovery = (new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter()))->discover($this->run);
    }

    /**
     * @param list<SourceChange>|null $changes
     * @param array<string, string> $collected
     */
    private function rebuild(?array $changes, array $collected = [], ?BaseSourceInterface $source = null): PreviousGraphResult
    {
        if ($source === null) {
            $source = self::source(function (array $versions, Closure $accept): void {
                $this->batches[] = array_keys($versions);
                foreach ($versions as $path => $version) {
                    $accept($path, $version->key());
                }
            });
        }
        $matches = $paths = $declarations = $dependencies = [];
        foreach ($collected as $name => $bytes) {
            $path = RelativePath::fromString($name);
            $paths[] = $path;
            $matches[$name] = new MatchedSourceVersion($bytes, false, GeneratedHeader::matches($bytes));
            $facts = self::traversal()->traverse(new SplFileInfo($this->root . '/' . $name), $bytes, $path);
            $declarations = [...$declarations, ...$facts['declarations']];
            $dependencies = [...$dependencies, ...$facts['dependencies']];
        }
        $head = new CollectionPhaseOutput($paths, [], $declarations, dependencies: $dependencies);

        return $this->previous->rebuild(
            new MovementRequest(MovementSelection::Both, $source, $changes),
            $this->run,
            $this->discovery,
            $head->withVersionMatches($matches),
        );
    }

    private static function side(string $path, ?string $bytes = ''): SourceSide
    {
        $version = null;
        if ($bytes !== null) {
            $version = self::createStub(SourceVersionInterface::class);
            $version->method('matches')->willReturnCallback(static fn(string $actual): bool => $actual === $bytes);
            $version->method('key')->willReturn($bytes);
        }

        return new SourceSide(RelativePath::fromString($path), $version, true);
    }

    private static function linkSide(string $path): SourceSide
    {
        return new SourceSide(RelativePath::fromString($path), null, false);
    }

    // PHPUnit records invocation arguments, which would keep the traversal callback alive.
    private static function source(Closure $read): BaseSourceInterface
    {
        return new class ($read) implements BaseSourceInterface {
            public function __construct(private readonly Closure $read) {}

            public function read(array $versions, Closure $accept): void
            {
                ($this->read)($versions, $accept);
            }
        };
    }

    private static function traversal(): DeclarationTraversal
    {
        return new DeclarationTraversal(new PhpFileParser(), new DependencyVisitor(DocumentedTypeSyntaxFactory::create()), new DeclarationRegistrarFactory());
    }
}
