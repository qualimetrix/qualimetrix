<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Composer\Unit;

use LogicException;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Infrastructure\Composer\Comparison\ComparedInstall;
use Qualimetrix\Infrastructure\Composer\Comparison\PreviousSupertypes;
use Qualimetrix\Infrastructure\Composer\Comparison\SourceMask;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclarationJournal;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclarationRead;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredClassLikeFactExtractor;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\InstalledExternalClassSpelling;
use ReflectionClass;
use RuntimeException;
use WeakReference;

#[CoversClass(DeclaredSupertypeReader::class)]
#[CoversClass(DeclarationJournal::class)]
#[CoversClass(DeclarationRead::class)]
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

    #[Test]
    public function itCapturesTheExactParserInputAndOrderedQuestionsWithoutReopening(): void
    {
        $bytes = "<?php\r\nnamespace Fixture; class Child extends First {}\r\n";
        $this->write('src/Child.php', $bytes);
        $parser = $this->createMock(Parser::class);
        $parser->expects(self::once())->method('parse')->willReturnCallback(function (string $input) {
            $this->write('src/Child.php', '<?php namespace Fixture; class Child extends Second {}');

            return (new ParserFactory())->createForHostVersion()->parse($input);
        });
        $map = $this->map();
        $reader = new DeclaredSupertypeReader($map, $parser);
        $weak = WeakReference::create($map);
        $reader->beginObservation(3);
        self::assertTrue($reader->isConfigured());
        $answer = $reader->supertypesOf('\Fixture\Child');
        self::assertSame('Fixture\First', $answer->parent);
        $miss = $reader->supertypesOf('Fixture\CHILD');
        $journal = $reader->finishObservation();
        self::assertNotNull($journal);
        self::assertTrue($journal['configured']);
        self::assertCount(3, $journal['events']);
        [$configured, $hit, $absent] = $journal['events'];
        self::assertTrue($configured);
        self::assertInstanceOf(DeclarationRead::class, $hit);
        self::assertSame('\Fixture\Child', $hit->request);
        self::assertSame($answer, $hit->answer);
        self::assertSame(realpath($this->root . '/src/Child.php'), $hit->path);
        self::assertSame(hash('sha256', $bytes), $hit->digest);
        self::assertSame(\strlen($bytes), $hit->length);
        self::assertInstanceOf(DeclarationRead::class, $absent);
        self::assertSame('Fixture\CHILD', $absent->request);
        self::assertSame($miss, $absent->answer);
        self::assertFalse($miss->placed);
        self::assertNull($absent->path);
        self::assertNull($absent->digest);
        self::assertNull($reader->finishObservation());
        unset($reader, $map);
        self::assertNull($weak->get());
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['<?php namespace Fixture; class Child {'])]
    #[TestWith(['<?php namespace Fixture; class Other {}'])]
    #[TestWith(['<?php namespace Fixture; if (true) { class Child {} }'])]
    public function itBindsBytesEvenWhenDeclarationExtractionFails(string $bytes): void
    {
        $this->write('src/Child.php', $bytes);
        $reader = $this->reader();
        $reader->beginObservation(1);
        $answer = $reader->supertypesOf('Fixture\Child');
        self::assertNotNull($answer->unreadable);
        $event = $reader->finishObservation()['events'][0] ?? null;
        self::assertInstanceOf(DeclarationRead::class, $event);
        self::assertSame($answer, $event->answer);
        self::assertSame(hash('sha256', $bytes), $event->digest);
        self::assertSame(\strlen($bytes), $event->length);
    }

    #[Test]
    public function itKeepsThePlacementButNoDigestForAFailedOpen(): void
    {
        $this->write('src/Child.php', '<?php namespace Fixture; class Child {}');
        $file = $this->root . '/src/Child.php';
        self::assertTrue(chmod($file, 0o000));
        try {
            clearstatcache();
            if (is_readable($file)) {
                self::markTestSkipped('This account bypasses file permissions.');
            }
            $reader = $this->reader();
            $reader->beginObservation(1);
            $answer = $reader->supertypesOf('Fixture\Child');
            self::assertTrue($answer->placed);
            self::assertNotNull($answer->unreadable);
            $event = $reader->finishObservation()['events'][0] ?? null;
            self::assertInstanceOf(DeclarationRead::class, $event);
            self::assertSame(realpath($file), $event->path);
            self::assertNull($event->digest);
            self::assertNull($event->length);
        } finally {
            chmod($file, 0o600);
        }
    }

    #[Test]
    public function itRecordsTheAnchorEvenWithoutAConfigurationQuestion(): void
    {
        $map = new ComposerAutoloadMap(new ComposerManifestReader());
        $reader = new DeclaredSupertypeReader($map);
        $reader->beginObservation(1);
        $name = "Fixture\\None\xff";
        self::assertFalse($reader->supertypesOf($name)->placed);
        $journal = $reader->finishObservation();
        self::assertNotNull($journal);
        self::assertFalse($journal['configured']);
        self::assertCount(1, $journal['events']);
        self::assertInstanceOf(DeclarationRead::class, $journal['events'][0]);
        self::assertSame($name, $journal['events'][0]->request);
        $reader->beginObservation(1);
        self::assertFalse($reader->isConfigured());
        self::assertSame(['configured' => false, 'events' => [false], 'referenceDemands' => []], $reader->finishObservation());
        $map->pointAt($this->root, []);
        $reader->beginObservation(1);
        $map->pointAt($this->root, []);
        self::assertNull($reader->finishObservation());
        $reader->beginObservation(1);
        self::assertSame(['configured' => true, 'events' => [], 'referenceDemands' => []], $reader->finishObservation());
    }

    #[Test]
    public function itDoesNotShareMutablePlacementOrActiveIntervalsThroughCloning(): void
    {
        $map = $this->map();
        self::assertNotSame($map->anchor, $this->map()->anchor);
        self::assertFalse((new ReflectionClass($map))->isCloneable());
        self::assertFalse((new ReflectionClass(DeclaredSupertypeReader::class))->isCloneable());
    }

    #[Test]
    #[TestWith(['First', ' '])]
    #[TestWith(['Second', ''])]
    public function itRejectsConflictsWithoutFreezingOrdinaryAnswers(string $parent, string $suffix): void
    {
        $this->write('src/Child.php', '<?php namespace Fixture; class Child extends First {}');
        $reader = $this->reader();
        $reader->beginObservation(2);
        self::assertSame('Fixture\Child', (new InstalledExternalClassSpelling($reader))->declaredSpelling('Fixture\Child'));
        $this->write('src/Child.php', '<?php namespace Fixture; class Child extends ' . $parent . ' {}' . $suffix);
        self::assertSame('Fixture\\' . $parent, $reader->supertypesOf('Fixture\Child')->parent);
        self::assertNull($reader->finishObservation());
        $reader->beginObservation(2);
        $first = $reader->supertypesOf('Fixture\Child');
        $second = $reader->supertypesOf('Fixture\Child');
        self::assertNotSame($first, $second);
        self::assertCount(2, $reader->finishObservation()['events'] ?? []);
    }

    #[Test]
    public function itRefusesDifferentTypedAnswersEvenWithIdenticalParserInput(): void
    {
        $bytes = '<?php namespace Fixture; class Child extends First {}';
        $this->write('src/Child.php', $bytes);
        $real = (new ParserFactory())->createForHostVersion();
        $parser = $this->createMock(Parser::class);
        $parser->expects(self::exactly(2))->method('parse')->with($bytes)->willReturn(
            $real->parse($bytes),
            $real->parse(str_replace('First', 'Second', $bytes)),
        );
        $reader = new DeclaredSupertypeReader($this->map(), $parser);
        $reader->beginObservation(2);
        self::assertSame('Fixture\First', $reader->supertypesOf('Fixture\Child')->parent);
        self::assertSame('Fixture\Second', $reader->supertypesOf('Fixture\Child')->parent);
        self::assertNull($reader->finishObservation());
    }

    #[Test]
    public function itSeparatesExactRequestsWhileCheckingSharedSourceBytes(): void
    {
        $this->write('vendor/composer/autoload_classmap.php', <<<'PHP'
            <?php
            return array(
                'Fixture\\A' => $baseDir . '/src/Pair.php',
                'Fixture\\B' => $baseDir . '/src/Pair.php',
                'Fixture\\Dir' => $baseDir . '/src',
            );
            PHP);
        $bytes = '<?php namespace Fixture; class A {} class B {}';
        $this->write('src/Pair.php', $bytes);
        $reader = $this->reader();
        $reader->beginObservation(3);
        self::assertSame('Fixture\A', $reader->supertypesOf('Fixture\A')->declaredSpelling);
        self::assertSame('Fixture\B', $reader->supertypesOf('Fixture\B')->declaredSpelling);
        self::assertNotNull($reader->supertypesOf('Fixture\Dir')->unreadable);
        $events = $reader->finishObservation()['events'] ?? [];
        self::assertCount(3, $events);
        self::assertInstanceOf(DeclarationRead::class, $events[2]);
        self::assertSame(realpath($this->root . '/src'), $events[2]->path);
        self::assertContains($events[2]->digest, [null, hash('sha256', '')]);
        $reader->beginObservation(2);
        $reader->supertypesOf('Fixture\A');
        $this->write('src/Pair.php', $bytes . ' ');
        $reader->supertypesOf('Fixture\B');
        self::assertNull($reader->finishObservation());
    }

    #[Test]
    public function itRejectsOverflowAndReleasesDiscardedAttempts(): void
    {
        $reader = $this->reader();
        $reader->beginObservation(1);
        $weak = WeakReference::create($reader->supertypesOf('Fixture\None'));
        self::assertNotNull($weak->get());
        self::assertTrue($reader->isConfigured());
        self::assertNull($weak->get());
        self::assertNull($reader->finishObservation());
        $reader->beginObservation(1);
        $reader->isConfigured();
        $reader->discardObservation();
        $reader->discardObservation();
        self::assertNull($reader->finishObservation());
        $reader->beginObservation(1);
        $this->expectException(LogicException::class);
        try {
            $reader->beginObservation(2);
        } finally {
            self::assertSame(['configured' => true, 'events' => [], 'referenceDemands' => []], $reader->finishObservation());
        }
    }

    #[Test]
    public function itExcludesEvenComparisonsEntirelyBetweenReads(): void
    {
        [$comparison, $head, $previous] = $this->sources();
        $head->beginObservation(1);
        $comparison->begin();
        self::assertNull($head->finishObservation());
        $head->beginObservation(2);
        self::assertTrue($head->isConfigured());
        $comparison->mask(AbsolutePath::fromString($this->root), []);
        self::assertSame($head->supertypesOf('Fixture\None'), $previous->supertypesOf('Fixture\None'));
        $comparison->end();
        self::assertNull($head->finishObservation());
        $head->beginObservation(1);
        $head->isConfigured();
        $comparison->begin();
        $comparison->end();
        self::assertNull($head->finishObservation());
        $head->beginObservation(1);
        self::assertNotNull($head->finishObservation());
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itCannotStartAnIntervalInsideAnIdleOrOverflowedLookup(bool $overflow): void
    {
        $this->write('src/Child.php', '<?php namespace Fixture; class Child {}');
        $parser = self::createStub(Parser::class);
        $reader = new DeclaredSupertypeReader($this->map(), $parser);
        $parser->method('parse')->willReturnCallback(static function () use ($reader): array {
            $reader->discardObservation();
            $reader->beginObservation(1);

            return [];
        });
        if ($overflow) {
            $reader->beginObservation(1);
            $reader->isConfigured();
        }
        try {
            $reader->supertypesOf('Fixture\Child');
            self::fail('Opening an interval during a lookup must fail.');
        } catch (LogicException $error) {
            self::assertStringContainsString('idle reader', $error->getMessage());
        }
        self::assertNull($reader->finishObservation());
        $reader->beginObservation(1);
        self::assertNotNull($reader->finishObservation());
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['1'])]
    public function itReleasesTheInstallWhileTheParserExceptionIsHeld(string $ignore): void
    {
        $this->write('src/Child.php', '<?php namespace Fixture; class Child {}');
        $parser = self::createStub(Parser::class);
        $parser->method('parse')->willReturnCallback(static function (): never {
            throw new RuntimeException('Unexpected parser failure');
        });
        $map = $this->map();
        $comparison = new ComparedInstall($map);
        $reader = new DeclaredSupertypeReader($map, $parser, $comparison);
        $weakMap = WeakReference::create($map);
        $weakComparison = WeakReference::create($comparison);
        $old = ini_set('zend.exception_ignore_args', $ignore);
        self::assertNotFalse($old);
        try {
            $reader->beginObservation(1);
            $reader->supertypesOf('Fixture\Child');
            self::fail('The exception must propagate.');
        } catch (RuntimeException $held) {
            $reader->discardObservation();
            unset($reader, $comparison, $map);
            self::assertNull($weakMap->get());
            self::assertNull($weakComparison->get());
            self::assertSame('Unexpected parser failure', $held->getMessage());
        } finally {
            ini_set('zend.exception_ignore_args', $old);
        }
    }

    #[Test]
    #[TestWith(['anchor'])]
    #[TestWith(['comparison'])]
    public function itDropsPriorAnswersImmediatelyWhenTheInstallChangesDuringParse(string $change): void
    {
        $this->write('src/Child.php', '<?php namespace Fixture; class Child {}');
        $map = $this->map();
        $comparison = new ComparedInstall($map);
        $parser = self::createStub(Parser::class);
        $parser->method('parse')->willReturnCallback(function () use ($change, $map, $comparison): array {
            if ($change === 'anchor') {
                $map->pointAt($this->root, []);
            } else {
                $comparison->begin();
                $comparison->end();
            }

            return [];
        });
        $reader = new DeclaredSupertypeReader($map, $parser, $comparison);
        $reader->beginObservation(2);
        $first = WeakReference::create($reader->supertypesOf('Fixture\Missing'));
        self::assertNotNull($first->get());
        self::assertNotNull($reader->supertypesOf('Fixture\Child')->unreadable);
        self::assertNull($first->get());
        self::assertNull($reader->finishObservation());
    }

    #[Test]
    #[TestWith(['throw'])]
    #[TestWith(['reenter'])]
    #[TestWith(['nestedLookup'])]
    #[TestWith(['finish'])]
    public function itCannotSealAnInterruptedRead(string $action): void
    {
        $this->write('src/Child.php', '<?php namespace Fixture; class Child {}');
        $parser = self::createStub(Parser::class);
        $reader = new DeclaredSupertypeReader($this->map(), $parser);
        $failure = new RuntimeException('Unexpected parser failure');
        $parser->method('parse')->willReturnCallback(static function () use ($action, $reader, $failure): array {
            if ($action === 'throw') {
                throw $failure;
            }
            if ($action === 'reenter') {
                self::assertTrue($reader->isConfigured());
            } elseif ($action === 'nestedLookup') {
                self::assertFalse($reader->supertypesOf('Fixture\Missing')->placed);
            } else {
                self::assertNull($reader->finishObservation());
            }

            return [];
        });
        $reader->beginObservation(4);
        try {
            self::assertNotNull($reader->supertypesOf('Fixture\Child')->unreadable);
            self::assertNotSame('throw', $action);
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertNull($reader->finishObservation());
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
