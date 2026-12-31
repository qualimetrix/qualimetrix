<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Composer\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;

#[CoversClass(ComposerManifestReader::class)]
final class ComposerManifestReaderTest extends TestCase
{
    private ComposerManifestReader $reader;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->reader = new ComposerManifestReader();
        $this->tempDir = sys_get_temp_dir() . '/composer_reader_test_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    #[Test]
    public function itCachesInvalidBytesAndSymlinkAliasesWithoutConstructorReads(): void
    {
        self::assertSame([], $this->reader->observedIssues());
        file_put_contents($this->tempDir . '/composer.json', '[]');
        $root = AbsolutePath::fromString($this->tempDir);
        $invalid = $this->reader->read($root);
        $alias = $this->tempDir . '-alias';
        symlink($this->tempDir, $alias);
        try {
            file_put_contents($this->tempDir . '/composer.json', '{"name":"fixed/project"}');
            self::assertSame($invalid, $this->reader->read(AbsolutePath::fromString($alias)));
            self::assertSame(\Qualimetrix\Analysis\ProjectManifest\Contract\ManifestReadState::Invalid, $invalid->state);
            self::assertCount(1, $this->reader->observedIssues());
            $this->reader->beginInvocation();
            self::assertSame('fixed/project', $this->reader->read($root)->name);
        } finally {
            unlink($alias);
        }
    }

    #[Test]
    public function itExtractsPathsFromPsr4Autoload(): void
    {
        $composerJson = [
            'autoload' => [
                'psr-4' => [
                    'App\\' => 'src/',
                    'Tests\\' => 'tests/',
                ],
            ],
        ];
        $this->writeComposerJson($composerJson);

        $paths = $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets();

        self::assertSame(['src', 'tests'], $paths);
    }

    #[Test]
    public function itAnswersNullWhenTheComposerFileDoesNotExist(): void
    {
        self::assertSame([], $this->reader->read(AbsolutePath::fromString('/nonexistent'))->productionTargets());
    }

    #[Test]
    public function itAnswersNullWhenThereIsNoAutoloadSection(): void
    {
        $this->writeComposerJson(['name' => 'test/package']);

        self::assertSame([], $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets());
    }

    #[Test]
    public function itExtractsAllPathsFromAMultiPathPsr4Mapping(): void
    {
        $composerJson = [
            'autoload' => [
                'psr-4' => [
                    'App\\' => ['src/', 'lib/'],
                ],
            ],
        ];
        $this->writeComposerJson($composerJson);

        $paths = $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets();

        self::assertSame(['src', 'lib'], $paths);
    }

    #[Test]
    public function itReadsAutoloadDevPathsOnlyThroughTheirOwnQuestion(): void
    {
        $composerJson = [
            'autoload-dev' => [
                'psr-4' => [
                    'Tests\\' => 'tests/',
                ],
            ],
        ];
        $this->writeComposerJson($composerJson);

        self::assertSame([], $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets());
        self::assertSame(['tests'], $this->reader->read(AbsolutePath::fromString($this->tempDir))->developmentTargets());
    }

    #[Test]
    public function itLeavesAutoloadDevOutUnlessAsked(): void
    {
        $this->writeComposerJson([
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['Tests\\' => 'tests/']],
        ]);

        self::assertSame(['src'], $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets());
    }

    #[Test]
    public function itReadsAutoloadAndAutoloadDevApart(): void
    {
        $composerJson = [
            'autoload' => [
                'psr-4' => [
                    'App\\' => 'src/',
                ],
            ],
            'autoload-dev' => [
                'psr-4' => [
                    'Tests\\' => 'tests/',
                    'Fixtures\\' => ['fixtures/', 'test-data/'],
                ],
            ],
        ];
        $this->writeComposerJson($composerJson);

        self::assertSame(['src'], $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets());
        self::assertSame(
            ['tests', 'fixtures', 'test-data'],
            $this->reader->read(AbsolutePath::fromString($this->tempDir))->developmentTargets(),
        );
    }

    #[Test]
    public function itAnswersForAPathSharedByBothSectionsInEach(): void
    {
        $composerJson = [
            'autoload' => [
                'psr-4' => [
                    'App\\' => 'src/',
                ],
            ],
            'autoload-dev' => [
                'psr-4' => [
                    'Tests\\' => 'src/',
                ],
            ],
        ];
        $this->writeComposerJson($composerJson);

        self::assertSame(['src'], $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets());
        self::assertSame(['src'], $this->reader->read(AbsolutePath::fromString($this->tempDir))->developmentTargets());
    }

    #[Test]
    public function itDeduplicatesRepeatedPathsWithinAutoload(): void
    {
        $composerJson = [
            'autoload' => [
                'psr-4' => [
                    'App\\' => 'src/',
                    'App\\Sub\\' => 'src/',
                ],
            ],
        ];
        $this->writeComposerJson($composerJson);

        $paths = $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets();

        self::assertSame(['src'], $paths);
    }

    #[Test]
    public function itMapsAnEmptyPsr4PathToTheProjectRoot(): void
    {
        $composerJson = [
            'autoload' => [
                'psr-4' => [
                    'App\\' => '',
                ],
            ],
        ];
        $this->writeComposerJson($composerJson);

        $paths = $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets();

        self::assertSame(['.'], $paths);
    }

    #[Test]
    public function itMapsAnEmptyPathInAMultiPathMappingToTheProjectRoot(): void
    {
        $composerJson = [
            'autoload' => [
                'psr-4' => [
                    'App\\' => ['', 'src/'],
                ],
            ],
        ];
        $this->writeComposerJson($composerJson);

        $paths = $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets();

        self::assertSame(['.', 'src'], $paths);
    }

    #[Test]
    public function itStripsTrailingSlashesFromExtractedPaths(): void
    {
        $composerJson = [
            'autoload' => [
                'psr-4' => [
                    'App\\' => 'src///',
                ],
            ],
        ];
        $this->writeComposerJson($composerJson);

        $paths = $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets();

        self::assertSame(['src'], $paths);
    }

    /**
     * Composer expands `*` in a `classmap` entry to the directories it
     * matches; left unexpanded the entry names no path, and a run over the
     * default paths would be refused over a manifest Composer accepts.
     */
    #[Test]
    public function itExpandsAClassmapWildcardToTheDirectoriesItMatches(): void
    {
        mkdir($this->tempDir . '/modules/beta/lib', 0777, true);
        mkdir($this->tempDir . '/modules/alpha/lib', 0777, true);
        touch($this->tempDir . '/modules/stray.php');
        $this->writeComposerJson([
            'autoload' => ['classmap' => ['modules/*/lib', 'modules/*']],
            'autoload-dev' => ['classmap' => ['modules/*/lib/']],
        ]);

        self::assertSame(
            ['modules/alpha/lib', 'modules/beta/lib', 'modules/alpha', 'modules/beta'],
            $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets(),
        );
        self::assertSame(
            ['modules/alpha/lib', 'modules/beta/lib'],
            $this->reader->read(AbsolutePath::fromString($this->tempDir))->developmentTargets(),
        );
        self::assertTrue($this->reader->read(AbsolutePath::fromString($this->tempDir))->production->complete);
    }

    #[Test]
    #[TestWith(['packages/*/lib'])]
    #[TestWith(['packages/*/lib/deeper'])]
    #[TestWith(['packages/*/l*'])]
    #[TestWith(['packages/*/*/deeper'])]
    public function itKeepsReadableClassmapMatchesButWithholdsCompletenessOnInaccessibleBranches(string $pattern): void
    {
        $root = AbsolutePath::fromString($this->tempDir);
        $hidden = $this->tempDir . '/packages/hidden';
        foreach (['hidden', 'ok'] as $branch) {
            mkdir($this->tempDir . "/packages/$branch/lib/deeper", 0o700, true);
        }
        mkdir($this->tempDir . '/packages/empty');
        touch($this->tempDir . '/packages/stray.php');
        $this->writeComposerJson([
            'autoload' => ['classmap' => [$pattern, 'packages/stray.php']],
            'autoload-dev' => ['classmap' => ['packages/o*/lib']],
        ]);
        $suffix = str_ends_with($pattern, 'deeper') ? '/lib/deeper' : '/lib';
        $full = ["packages/hidden$suffix", "packages/ok$suffix", 'packages/stray.php'];
        $first = $this->reader->read($root);
        self::assertSame($full, $first->productionTargets());
        // A literal suffix under packages/empty requires proof of absence.
        $confirmed = !str_contains($pattern, '*/lib') || (\function_exists('posix_access') && \function_exists('posix_get_last_error'));
        self::assertSame($confirmed, $first->production->complete);

        chmod($hidden, 0o000);
        try {
            clearstatcache(true);
            if (is_dir($hidden . '/lib')) {
                self::markTestSkipped('This process can traverse a non-searchable directory.');
            }
            $this->reader->beginInvocation();
            $partial = $this->reader->read($root);
            self::assertSame(["packages/ok$suffix", 'packages/stray.php'], $partial->productionTargets());
            self::assertFalse($partial->production->complete);
            self::assertTrue($partial->development->complete);
        } finally {
            chmod($hidden, 0o700);
            clearstatcache(true);
        }
        $this->reader->beginInvocation();
        $restored = $this->reader->read($root);
        self::assertSame($full, $restored->productionTargets());
        self::assertSame($confirmed, $restored->production->complete);
    }

    #[Test]
    public function itCannotProveALiteralSuffixAbsentFromAReadableButUnsearchableDirectory(): void
    {
        $hidden = $this->tempDir . '/packages/hidden';
        mkdir($hidden . '/Lib', 0o700, true);
        mkdir($this->tempDir . '/packages/ok/lib', 0o700, true);
        if (!is_dir($hidden . '/lib')) {
            self::markTestSkipped('This filesystem distinguishes Lib from lib.');
        }
        $this->writeComposerJson(['autoload' => ['classmap' => ['packages/*/lib']]]);
        $root = AbsolutePath::fromString($this->tempDir);
        self::assertCount(2, $this->reader->read($root)->productionTargets());
        chmod($hidden, 0o444);
        try {
            clearstatcache(true);
            if (is_dir($hidden . '/lib')) {
                self::markTestSkipped('This process can traverse a non-searchable directory.');
            }
            $entries = scandir($hidden);
            self::assertNotFalse($entries);
            self::assertContains('Lib', $entries);
            $this->reader->beginInvocation();
            $partial = $this->reader->read($root);
            self::assertSame(['packages/ok/lib'], $partial->productionTargets());
            self::assertFalse($partial->production->complete);
        } finally {
            chmod($hidden, 0o700);
            clearstatcache(true);
        }
    }

    #[Test]
    public function itDistinguishesMissingClassmapBranchesFromLinkLoops(): void
    {
        $root = AbsolutePath::fromString($this->tempDir);
        mkdir($this->tempDir . '/modules/one', 0o700, true);
        $link = $this->tempDir . '/modules/link';
        symlink('missing', $link);
        $this->writeComposerJson(['autoload' => ['classmap' => ['modules/*']], 'autoload-dev' => ['classmap' => ['legacy/*']]]);
        $facts = $this->reader->read($root);
        $confirmed = \function_exists('posix_access') && \function_exists('posix_get_last_error');
        self::assertSame(['modules/one'], $facts->productionTargets());
        self::assertSame($confirmed, $facts->production->complete);
        self::assertSame($confirmed, $facts->development->complete);
        unlink($link);
        symlink('link', $link);
        $this->reader->beginInvocation();
        self::assertFalse($this->reader->read($root)->production->complete);
    }

    #[Test]
    public function itPreservesLiteralClassmapFilesAndPriorDamageWhenExpandingDirectories(): void
    {
        mkdir($this->tempDir . '/modules/one', 0o700, true);
        touch($this->tempDir . '/modules/A.php');
        $this->writeComposerJson([
            'autoload' => ['classmap' => ['modules/*', 'modules/A.php', false]],
            'autoload-dev' => ['classmap' => ['modules/*']],
        ]);
        $facts = $this->reader->read(AbsolutePath::fromString($this->tempDir));
        self::assertSame(['modules/one', 'modules/A.php'], $facts->productionTargets());
        self::assertFalse($facts->production->complete);
        self::assertSame(['modules/one'], $facts->developmentTargets());
        self::assertTrue($facts->development->complete);
    }

    #[Test]
    public function itPrefersAnExistingLiteralStarFileOverDirectoryMatches(): void
    {
        mkdir($this->tempDir . '/modules/other.php', 0o700, true);
        touch($this->tempDir . '/modules/*.php');
        $this->writeComposerJson(['autoload' => ['classmap' => ['modules/*.php']]]);
        $facts = $this->reader->read(AbsolutePath::fromString($this->tempDir));
        self::assertSame(['modules/*.php'], $facts->productionTargets());
        self::assertTrue($facts->production->complete);
    }

    #[Test]
    public function itKeepsNativeMatchesWithoutCertifyingUnverifiedPatternSyntax(): void
    {
        mkdir($this->tempDir . '/modules/alpha/lib', 0o700, true);
        $this->writeComposerJson(['autoload' => ['classmap' => ['modules/[ab]*/lib']]]);
        $facts = $this->reader->read(AbsolutePath::fromString($this->tempDir));
        self::assertSame(['modules/alpha/lib'], $facts->productionTargets());
        self::assertFalse($facts->production->complete);
    }

    /**
     * A wildcard matching nothing is kept as written: it then meets the same
     * refusal as any other missing target, as it does in Composer. Only
     * `classmap` expands — Composer gives `*` no meaning in the other forms.
     */
    #[Test]
    public function itKeepsAWildcardMatchingNothingAndLeavesOtherFormsUnexpanded(): void
    {
        mkdir($this->tempDir . '/lib/a', 0777, true);
        $this->writeComposerJson([
            'autoload' => ['classmap' => ['nowhere/*'], 'files' => ['lib/*'], 'psr-4' => ['App\\' => 'lib/*']],
        ]);

        self::assertSame(
            ['lib/*', 'nowhere/*'],
            $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets(),
        );
    }

    /**
     * Both directions of the question the coverage gate asks, in one table:
     * every production section contributes its paths, and everything that is
     * not a production declaration contributes none.
     *
     * `classmap`, `psr-0` and `files` are production path targets like PSR-4.
     * `null` is reserved for a manifest that declares no production autoload.
     *
     * @param array<string, mixed> $manifest
     * @param ?list<string> $expected
     */
    #[Test]
    #[DataProvider('provideManifests')]
    public function itReadsEveryProductionAutoloadSectionAsPaths(array $manifest, ?array $expected): void
    {
        $this->writeComposerJson($manifest);

        self::assertSame(
            $expected ?? [],
            $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets(),
        );
    }

    /** @return iterable<string, array{array<string, mixed>, ?list<string>}> */
    public static function provideManifests(): iterable
    {
        $psr4 = ['psr-4' => ['App\\' => 'src/']];

        yield 'classmap alone' => [['autoload' => ['classmap' => ['legacy/']]], ['legacy']];
        yield 'classmap beside psr-4' => [['autoload' => $psr4 + ['classmap' => ['legacy/']]], ['src', 'legacy']];
        yield 'psr-0 beside psr-4' => [['autoload' => $psr4 + ['psr-0' => ['Legacy_' => 'legacy/']]], ['src', 'legacy']];
        yield 'files beside psr-4' => [['autoload' => $psr4 + ['files' => ['src/helpers.php']]], ['src', 'src/helpers.php']];
        yield 'a multi-path prefix contributes each of its paths' => [
            ['autoload' => ['psr-0' => ['Legacy_' => ['legacy/', 'compat/']]]],
            ['legacy', 'compat'],
        ];
        yield 'the same path declared twice is one target' => [
            ['autoload' => $psr4 + ['classmap' => ['src/']]],
            ['src'],
        ];
        yield 'an empty path means the project root' => [['autoload' => ['psr-4' => ['App\\' => '']]], ['.']];

        yield 'psr-4 alone' => [['autoload' => $psr4], ['src']];

        // The honest "cannot judge": nothing production was declared.
        yield 'an empty classmap declares nothing' => [['autoload' => ['classmap' => []]], null];
        yield 'a scalar in that position is not a declaration' => [['autoload' => ['classmap' => 'legacy/']], null];
        yield 'a dev section is not production' => [[
            'autoload-dev' => ['psr-4' => ['App\\Tests\\' => 'tests/'], 'classmap' => ['tests/Fixtures/']],
        ], null];
        yield 'exclude-from-classmap removes rather than declares' => [[
            'autoload' => ['exclude-from-classmap' => ['src/Generated/']],
        ], null];
        yield 'no autoload section at all' => [['name' => 'acme/demo'], null];
    }

    #[Test]
    public function itDeclaresNoProductionTargetsWhenTheManifestIsAbsent(): void
    {
        self::assertSame([], $this->reader->read(AbsolutePath::fromString($this->tempDir . '/nowhere'))->productionTargets());
    }

    #[Test]
    public function itDeclaresNoProductionTargetsWhenTheManifestDoesNotParse(): void
    {
        file_put_contents($this->tempDir . '/composer.json', '{ this is not json');

        self::assertSame([], $this->reader->read(AbsolutePath::fromString($this->tempDir))->productionTargets());
    }

    #[Test]
    public function itSnapshotsCanonicalRootsIncludingFailuresUntilTheNextInvocation(): void
    {
        $root = AbsolutePath::fromString($this->tempDir);
        $absent = $this->reader->read($root);
        $this->writeComposerJson(['name' => 'first/project']);
        self::assertSame($absent, $this->reader->read($root));
        self::assertSame($absent, $this->reader->read(AbsolutePath::fromString($this->tempDir . '/.')));
        self::assertCount(1, $this->reader->observedIssues());
        $this->reader->beginInvocation();
        self::assertSame([], $this->reader->observedIssues());
        $first = $this->reader->read($root);
        self::assertSame('first/project', $first->name);
        $this->writeComposerJson(['name' => 'second/project']);
        self::assertSame($first, $this->reader->read($root));
        $this->reader->beginInvocation();
        self::assertSame('second/project', $this->reader->read($root)->name);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeComposerJson(array $data): void
    {
        file_put_contents(
            $this->tempDir . '/composer.json',
            json_encode($data, \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR),
        );
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff((scandir($dir) !== false ? scandir($dir) : []), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }

        rmdir($dir);
    }

    #[Test]
    public function itReadsEveryAutoloadDevSectionAsTargets(): void
    {
        $this->writeComposerJson([
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'autoload-dev' => [
                'psr-4' => ['Tests\\' => 'tests/'],
                'classmap' => ['legacy-tests/'],
                'files' => ['tests/bootstrap.php'],
            ],
        ]);

        self::assertSame(
            ['tests', 'legacy-tests', 'tests/bootstrap.php'],
            $this->reader->read(AbsolutePath::fromString($this->tempDir))->developmentTargets(),
        );
    }

    #[Test]
    public function itAnswersNullWhenAutoloadDevDeclaresNothing(): void
    {
        $this->writeComposerJson(['autoload' => ['psr-4' => ['App\\' => 'src/']]]);

        self::assertSame([], $this->reader->read(AbsolutePath::fromString($this->tempDir))->developmentTargets());
    }
}
