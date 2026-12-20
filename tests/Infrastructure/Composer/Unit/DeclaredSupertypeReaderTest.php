<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Composer\Unit;

use LogicException;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Infrastructure\Composer\Comparison\ComparedInstall;
use Qualimetrix\Infrastructure\Composer\Comparison\PreviousSupertypes;
use Qualimetrix\Infrastructure\Composer\Comparison\SourceMask;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredClassLikeFactExtractor;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\InstalledExternalClassSpelling;
use RuntimeException;
use WeakReference;

#[CoversClass(DeclaredSupertypeReader::class)]
#[CoversClass(DeclaredClassLikeFactExtractor::class)]
#[CoversClass(ComparedInstall::class)]
#[CoversClass(PreviousSupertypes::class)]
#[CoversClass(SourceMask::class)]
#[CoversClass(InstalledExternalClassSpelling::class)]
final class DeclaredSupertypeReaderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx_supertype_reader_' . bin2hex(random_bytes(6));
        if (!mkdir($this->root . '/src', 0o777, true) && !is_dir($this->root . '/src')) {
            throw new RuntimeException('Cannot create the fixture project');
        }
        $this->writeManifest();
    }

    protected function tearDown(): void
    {
        self::removeTree($this->root);
    }

    #[Test]
    public function itReadsResolvedClassFactsWithoutLoadingTheDeclaration(): void
    {
        $this->write('src/Child.php', <<<'PHP'
            <?php

            namespace Fixture;

            use Vendor\Base as ParentClass;
            use Vendor\Contract as ContractAlias;
            use Vendor\Reusable as TraitAlias;

            class Child extends ParentClass implements ContractAlias
            {
                use TraitAlias {
                    render as __toString;
                }

                public function __toString(): string
                {
                    return '';
                }
            }
            PHP);

        $facts = $this->reader()->supertypesOf('Fixture\Child');

        self::assertTrue($facts->placed);
        self::assertSame('Fixture\Child', $facts->declaredSpelling);
        self::assertSame(ClassType::Class_, $facts->classType);
        self::assertSame('Vendor\Base', $facts->parent);
        self::assertSame(['Vendor\Contract'], $facts->interfaces);
        self::assertSame(['Vendor\Reusable'], $facts->traits);
        self::assertTrue($facts->declaresToString);
        self::assertTrue($facts->aliasesTraitMethodAsToString);
        self::assertNull($facts->unreadable);
        self::assertFalse(class_exists('Fixture\Child', false));
    }

    #[Test]
    public function itKeepsInterfaceKindForImplicitStringableSemantics(): void
    {
        $this->write('src/StringContract.php', <<<'PHP'
            <?php

            namespace Fixture;

            interface StringContract
            {
                public function __toString(): string;
            }
            PHP);

        $facts = $this->reader()->supertypesOf('Fixture\StringContract');

        self::assertSame(ClassType::Interface_, $facts->classType);
        self::assertTrue($facts->declaresToString);
    }

    /** @param list<string> $interfaces */
    #[Test]
    #[DataProvider('provideEnumDeclarations')]
    public function itReadsImplicitEnumInterfacesAlongsideAuthoredInterfaces(string $declaration, array $interfaces): void
    {
        $this->write('src/State.php', "<?php\n\nnamespace Fixture;\n\nuse Vendor\\FirstContract as ContractAlias;\n\n" . $declaration);

        $facts = $this->reader()->supertypesOf('Fixture\State');

        self::assertTrue($facts->placed);
        self::assertSame('Fixture\State', $facts->declaredSpelling);
        self::assertSame(ClassType::Enum_, $facts->classType);
        self::assertNull($facts->parent);
        self::assertSame($interfaces, $facts->interfaces);
        self::assertNull($facts->unreadable);
        self::assertFalse(enum_exists('Fixture\State', false));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function provideEnumDeclarations(): iterable
    {
        yield 'unit' => ['enum State { case Ready; }', ['UnitEnum']];
        yield 'int backed' => ['enum State: int { case Ready = 1; }', ['UnitEnum', 'BackedEnum']];
        yield 'string backed' => ["enum State: string { case Ready = 'ready'; }", ['UnitEnum', 'BackedEnum']];
        yield 'unit with authored interfaces' => [
            'enum State implements ContractAlias, \Vendor\SecondContract { case Ready; }',
            ['Vendor\FirstContract', 'Vendor\SecondContract', 'UnitEnum'],
        ];
        yield 'int backed with authored interfaces' => [
            'enum State: int implements ContractAlias, \Vendor\SecondContract { case Ready = 1; }',
            ['Vendor\FirstContract', 'Vendor\SecondContract', 'UnitEnum', 'BackedEnum'],
        ];
        yield 'string backed with authored interfaces' => [
            "enum State: string implements ContractAlias, \\Vendor\\SecondContract { case Ready = 'ready'; }",
            ['Vendor\FirstContract', 'Vendor\SecondContract', 'UnitEnum', 'BackedEnum'],
        ];
    }

    #[Test]
    public function itDistinguishesNotPlacedUnreadableAndConditionalDeclarations(): void
    {
        $this->write('src/Broken.php', "<?php\n\nnamespace Fixture;\n\nclass Broken extends {\n");
        $this->write('src/Conditional.php', "<?php\n\nnamespace Fixture;\n\nif (true) { class Conditional {} }\n");
        $reader = $this->reader();
        self::assertFalse($reader->supertypesOf('Fixture\Missing')->placed);

        $broken = $reader->supertypesOf('Fixture\Broken');
        self::assertTrue($broken->placed);
        self::assertNull($broken->classType);
        self::assertNotNull($broken->unreadable);

        $conditional = $reader->supertypesOf('Fixture\Conditional');
        self::assertTrue($conditional->placed);
        self::assertNull($conditional->classType);
        self::assertNotNull($conditional->unreadable);
    }

    #[Test]
    public function itReadsTheCurrentTreeAfterTheMapIsReanchored(): void
    {
        $this->write('src/Child.php', "<?php\n\nnamespace Fixture;\n\nclass Child extends First {}\n");
        $map = new ComposerAutoloadMap(new ComposerManifestReader());
        $map->pointAt($this->root, [$this->root . '/src']);
        $reader = new DeclaredSupertypeReader($map);
        self::assertSame('Fixture\First', $reader->supertypesOf('Fixture\Child')->parent);

        $second = sys_get_temp_dir() . '/qmx_supertype_reader_second_' . bin2hex(random_bytes(6));
        mkdir($second . '/src', 0o777, true);
        file_put_contents($second . '/composer.json', (string) json_encode([
            'autoload' => ['psr-4' => ['Fixture\\' => 'src/']],
        ]));
        file_put_contents($second . '/src/Child.php', "<?php\n\nnamespace Fixture;\n\nclass Child extends Second {}\n");

        try {
            $map->pointAt($second, [$second . '/src']);
            self::assertSame('Fixture\Second', $reader->supertypesOf('Fixture\Child')->parent);
        } finally {
            self::removeTree($second);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function provideLookupOrders(): iterable
    {
        yield 'head first' => [true];
        yield 'previous first' => [false];
    }

    #[Test]
    #[DataProvider('provideLookupOrders')]
    public function itMasksTheFirstPlacementWithoutTryingAnotherRoot(bool $headFirst): void
    {
        $this->write('composer.json', (string) json_encode([
            'autoload' => ['psr-4' => ['Fixture\\' => ['src/', 'fallback/']]],
        ]));
        $this->write('src/NewType.php', '<?php namespace Fixture; class NewType extends Present {}');
        $this->write('fallback/NewType.php', '<?php namespace Fixture; class NewType extends Other {}');
        $parser = $this->createMock(Parser::class);
        $parser->expects(self::never())->method('parse');
        [$comparison, $head, $previous] = $this->sources(previousParser: $parser);
        $comparison->begin();
        $comparison->mask(AbsolutePath::fromString($this->root), [
            RelativePath::fromString('src/NewType.php'),
            RelativePath::fromString('deleted/OldType.php'),
        ]);
        if ($headFirst) {
            self::assertSame('Fixture\Present', $head->supertypesOf('Fixture\NewType')->parent);
        }
        self::assertNull((new InstalledExternalClassSpelling($previous))->declaredSpelling('Fixture\NewType'));
        self::assertFalse($previous->supertypesOf('Fixture\NewType')->placed);
        self::assertSame(!$headFirst, $comparison->comparable());
        self::assertSame('Fixture\NewType', (new InstalledExternalClassSpelling($head))->declaredSpelling('Fixture\NewType'));
        self::assertFalse($comparison->comparable());
        $comparison->end();
    }

    #[Test]
    #[DataProvider('provideLookupOrders')]
    public function itSharesExactAnswersIncludingMissesAndParserFailures(bool $headFirst): void
    {
        $this->write('src/Child.php', '<?php namespace Fixture; class Child extends First {}');
        $this->write('src/Broken.php', '<?php namespace Fixture; class Broken extends {');
        $unused = $this->createMock(Parser::class);
        $unused->expects(self::never())->method('parse');
        [$comparison, $head, $previous] = $this->sources($headFirst ? null : $unused, $headFirst ? $unused : null);
        [$first, $second] = $headFirst ? [$head, $previous] : [$previous, $head];
        $comparison->begin();
        $comparison->mask(AbsolutePath::fromString($this->root), []);
        $child = $first->supertypesOf('Fixture\Child');
        $broken = $first->supertypesOf('Fixture\Broken');
        $missing = $first->supertypesOf('Fixture\Missing');
        self::assertSame('Fixture\First', $child->parent);
        self::assertNotNull($broken->unreadable);
        self::assertFalse($missing->placed);
        $this->write('src/Child.php', '<?php namespace Fixture; class Child extends Second {}');
        $this->write('src/Broken.php', '<?php namespace Fixture; class Broken {}');
        self::assertSame($child, $second->supertypesOf('Fixture\Child'));
        self::assertSame($broken, $second->supertypesOf('Fixture\Broken'));
        self::assertSame($missing, $second->supertypesOf('Fixture\Missing'));
        self::assertSame('Fixture\Second', $first->supertypesOf('\Fixture\Child')->parent);
        self::assertFalse($first->supertypesOf('Fixture\CHILD')->placed);
        self::assertTrue($comparison->comparable());
        $comparison->end();
    }

    #[Test]
    public function itProtectsPhysicalAliasesInTheClassmapButKeepsTheInstalledParent(): void
    {
        $this->write('composer.json', '{"config":{"vendor-dir":"deps"}}');
        $this->write('deps/composer/autoload_classmap.php', <<<'PHP'
            <?php
            return array(
                'Project\\Hard' => $vendorDir . '/pkg/Hard.php',
                'Project\\Soft' => $vendorDir . '/pkg/Soft.php',
                'Vendor\\ParentType' => $vendorDir . '/pkg/ParentType.php',
            );
            PHP);
        $this->write('deps/pkg/ParentType.php', '<?php namespace Vendor; class ParentType {}');
        $this->write('src/A.php', '<?php namespace Project; class Hard {}');
        $this->write('src/B.php', '<?php namespace Project; class Soft {}');
        self::assertTrue(link($this->root . '/src/A.php', $this->root . '/deps/pkg/Hard.php'));
        self::assertTrue(symlink($this->root . '/src/B.php', $this->root . '/deps/pkg/Soft.php'));
        [$comparison, $head, $previous] = $this->sources();
        $comparison->begin();
        $comparison->mask(AbsolutePath::fromString($this->root), [
            RelativePath::fromString('src/A.php'),
            RelativePath::fromString('src/B.php'),
        ]);
        self::assertFalse($previous->supertypesOf('Project\Hard')->placed);
        self::assertFalse($previous->supertypesOf('Project\Soft')->placed);
        self::assertSame('Vendor\ParentType', $previous->supertypesOf('Vendor\ParentType')->declaredSpelling);
        self::assertTrue($comparison->comparable());
        self::assertSame('Project\Hard', $head->supertypesOf('Project\Hard')->declaredSpelling);
        self::assertSame('Project\Soft', $head->supertypesOf('Project\Soft')->declaredSpelling);
        self::assertFalse($comparison->comparable());
        $comparison->end();
    }

    #[Test]
    public function itMasksOnlyTheReplacementDirectoryAndProvesAbsenceBelowARegularFile(): void
    {
        $this->write('src/Old.php/Installed.php', '<?php');
        $this->write('src/WasDirectory', 'replacement');
        $mask = new SourceMask(AbsolutePath::fromString($this->root), [
            RelativePath::fromString('src/Old.php'),
            RelativePath::fromString('src/WasDirectory/nested/Gone.php'),
        ]);
        self::assertTrue($mask->complete());
        self::assertTrue($mask->protects($this->root . '/src/Old.php'));
        self::assertFalse($mask->protects($this->root . '/src/Old.php/Installed.php'));
        self::assertFalse($mask->protects($this->root . '/src/WasDirectory'));
    }

    /** @return iterable<string, array{int}> */
    public static function provideDeletionCounts(): iterable
    {
        foreach ([1, 1000, 10000] as $count) {
            yield "$count deletions" => [$count];
        }
    }

    #[Test]
    #[DataProvider('provideDeletionCounts')]
    public function itEnumeratesEachSurvivingParentOnce(int $count): void
    {
        $this->write('other/Keep.php', '<?php');
        if ($count === 10000) {
            for ($i = 0; $i < 1000; ++$i) {
                $this->write("unrelated/$i.php", '');
            }
        }
        self::assertTrue(symlink('src', $this->root . '/alias'));
        $paths = [];
        for ($i = 0; $i < $count; ++$i) {
            $paths[] = RelativePath::fromString($i % 2 === 0 ? "src/$i.php" : "alias/$i.php");
            $paths[] = RelativePath::fromString("other/gone$i/File.php");
        }
        $scans = [];
        $mask = new SourceMask(AbsolutePath::fromString($this->root), $paths, static function (string $directory) use (&$scans): array|false {
            $scans[] = $directory;

            return scandir($directory, \SCANDIR_SORT_NONE);
        });
        self::assertTrue($mask->complete());
        self::assertSame([realpath($this->root . '/src'), realpath($this->root . '/other')], $scans);
        self::assertFalse($mask->protects($this->root . '/other/Keep.php'));
    }

    #[Test]
    public function itRefusesAnUnreadableListingOrAnUnresolvedNameStillInTheListing(): void
    {
        foreach ([false, ['.', '..', 'Gone.php']] as $entries) {
            $mask = new SourceMask(
                AbsolutePath::fromString($this->root),
                [RelativePath::fromString('src/Gone.php')],
                static fn(): array|false => $entries,
            );
            self::assertFalse($mask->complete());
            self::assertTrue($mask->protects($this->root . '/composer.json'));
        }
    }

    #[Test]
    public function itRefusesMissingDescendantsOfBrokenLinks(): void
    {
        self::assertTrue(symlink('missing', $this->root . '/src/broken'));
        $mask = new SourceMask(AbsolutePath::fromString($this->root), [RelativePath::fromString('src/broken/Gone.php')]);
        self::assertFalse($mask->complete());
    }

    #[Test]
    public function itRefusesAnInaccessibleParent(): void
    {
        $parent = $this->root . '/src';
        self::assertTrue(chmod($parent, 0o000));
        try {
            clearstatcache();
            if (is_readable($parent) && is_executable($parent)) {
                self::markTestSkipped('This account bypasses directory permissions.');
            }
            $mask = new SourceMask(AbsolutePath::fromString($this->root), [RelativePath::fromString('src/Gone.php')]);
            self::assertFalse($mask->complete());
        } finally {
            chmod($parent, 0o700);
        }
    }

    #[Test]
    public function itRefusesAnUnresolvedAliasAndResetsConflictsBetweenComparisons(): void
    {
        $this->write('src/Child.php', '<?php namespace Fixture; class Child extends First {}');
        self::assertTrue(symlink('Loop.php', $this->root . '/src/Loop.php'));
        [$comparison, $head, $previous] = $this->sources();
        $root = AbsolutePath::fromString($this->root);
        $comparison->begin();
        $comparison->mask($root, [RelativePath::fromString('src/Loop.php')]);
        self::assertFalse($comparison->comparable());
        $comparison->end();
        $comparison->begin();
        self::assertSame('Fixture\First', $head->supertypesOf('Fixture\Child')->parent);
        $comparison->mask($root, [RelativePath::fromString('src/Child.php')]);
        self::assertFalse($comparison->comparable());
        $comparison->end();
        $this->write('src/Child.php', '<?php namespace Fixture; class Child extends Second {}');
        self::assertSame('Fixture\Second', $head->supertypesOf('Fixture\Child')->parent);
        $comparison->begin();
        $comparison->mask($root, []);
        self::assertSame('Fixture\Second', $previous->supertypesOf('Fixture\Child')->parent);
        self::assertTrue($comparison->comparable());
        $comparison->end();
    }

    #[Test]
    public function itReleasesThePreviousReaderAndParserEvenAfterAnException(): void
    {
        $this->write('src/Child.php', '<?php namespace Fixture; class Child {}');
        $map = $this->map();
        $comparison = new ComparedInstall($map);
        $created = [];
        $previous = new PreviousSupertypes($comparison, static function () use ($map, $comparison, &$created): DeclaredSupertypeReader {
            $parser = (new ParserFactory())->createForHostVersion();
            $reader = new DeclaredSupertypeReader($map, $parser, $comparison);
            $created[] = [WeakReference::create($reader), WeakReference::create($parser)];

            return $reader;
        });
        foreach ([1, 2] as $round) {
            $comparison->begin();
            try {
                $comparison->mask(AbsolutePath::fromString($this->root), []);
                self::assertCount($round - 1, $created);
                self::assertTrue($previous->isConfigured());
                self::assertTrue($previous->supertypesOf('Fixture\Child')->placed);
                self::assertCount($round, $created);
                $comparison->begin();
                self::fail('A nested comparison must refuse.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('already active', $exception->getMessage());
            } finally {
                $comparison->end();
            }
            gc_collect_cycles();
            foreach ($created[$round - 1] as $reference) {
                self::assertNull($reference->get());
            }
        }
        $this->expectException(LogicException::class);
        $previous->supertypesOf('Fixture\Child');
    }

    #[Test]
    public function itRefusesPreviousReadsUntilTheMaskIsKnown(): void
    {
        [$comparison, , $previous] = $this->sources();
        $comparison->begin();
        $this->expectException(LogicException::class);
        try {
            $previous->isConfigured();
        } finally {
            $comparison->end();
        }
    }

    /** @return array{ComparedInstall, DeclaredSupertypeReader, PreviousSupertypes} */
    private function sources(?Parser $headParser = null, ?Parser $previousParser = null): array
    {
        $map = $this->map();
        $comparison = new ComparedInstall($map);

        return [
            $comparison,
            new DeclaredSupertypeReader($map, $headParser, $comparison),
            new PreviousSupertypes($comparison, static fn(): DeclaredSupertypeReader => new DeclaredSupertypeReader($map, $previousParser, $comparison)),
        ];
    }

    private function reader(): DeclaredSupertypeReader
    {
        return new DeclaredSupertypeReader($this->map());
    }

    private function map(): ComposerAutoloadMap
    {
        $map = new ComposerAutoloadMap(new ComposerManifestReader());
        $map->pointAt($this->root, [$this->root . '/src']);

        return $map;
    }

    private function writeManifest(): void
    {
        file_put_contents($this->root . '/composer.json', (string) json_encode([
            'name' => 'fixture/project',
            'autoload' => ['psr-4' => ['Fixture\\' => 'src/']],
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->root . '/' . $relative;
        $directory = \dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create ' . $directory);
        }
        file_put_contents($path, $contents);
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $entries = scandir($path);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $entryPath = $path . '/' . $entry;
                is_dir($entryPath) && !is_link($entryPath) ? self::removeTree($entryPath) : unlink($entryPath);
            }
        }
        rmdir($path);
    }
}
