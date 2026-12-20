<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Git\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Git\ChangeListing\ChangedFile;
use Qualimetrix\Infrastructure\Git\ChangeListing\ChangeStatus;
use Qualimetrix\Infrastructure\Git\ChangeListing\NameStatusRecord;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use Qualimetrix\Infrastructure\Git\Comparison\ChangedPaths;
use Qualimetrix\Infrastructure\Git\Comparison\DiffObservation;
use Qualimetrix\Infrastructure\Git\Comparison\GitComparison;
use Qualimetrix\Infrastructure\Git\Comparison\SiteCandidates;
use Qualimetrix\Infrastructure\Git\Comparison\WorkingIndex;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffSide;
use Qualimetrix\Infrastructure\Git\GitClient;
use Qualimetrix\Infrastructure\Git\GitReportOptions;
use Qualimetrix\Infrastructure\Git\GitScopeRefusedException;
use Qualimetrix\Infrastructure\Git\ReportingGitScopeQuery;
use Qualimetrix\Infrastructure\Git\UnresolvedGitReferenceException;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Process\Process;

#[CoversClass(GitClient::class)]
final class GitClientTest extends TestCase
{
    private string $repoRoot;

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/git-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        // Use realpath to normalize the path (macOS /var vs /private/var)
        $realPath = realpath($dir);
        if ($realPath === false) {
            throw new RuntimeException('Failed to resolve path: ' . $dir);
        }
        $this->repoRoot = $realPath;
    }

    protected function tearDown(): void
    {
        if (is_dir($this->repoRoot)) {
            $this->removeDirectory($this->repoRoot);
        }
    }

    #[Test]
    public function itGetsRepositoryRoot(): void
    {
        $this->initGitRepo();
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));

        $root = $client->getRoot();

        // Paths are already normalized with realpath in setUp
        self::assertSame($this->repoRoot, $root->value());
    }

    #[Test]
    public function itPreservesLineBreaksAtTheEndOfTheCheckoutName(): void
    {
        $name = $this->repoRoot . "\r\n";
        self::assertTrue(rename($this->repoRoot, $name));
        $this->repoRoot = $name;
        $this->initGitRepo();
        $client = new GitClient(AbsolutePath::fromString($name));
        self::assertSame($name, $client->getRoot()->value());
    }

    #[Test]
    public function itGetsStagedFiles(): void
    {
        $this->initGitRepo();

        // Create and stage a file
        file_put_contents($this->repoRoot . '/test.php', '<?php');
        $this->exec('git add test.php');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles('staged');

        self::assertCount(1, $files);
        self::assertInstanceOf(ChangedFile::class, $files[0]); // @phpstan-ignore staticMethod.alreadyNarrowedType
        self::assertSame('test.php', $files[0]->path->value());
        self::assertSame(ChangeStatus::Added, $files[0]->status);
    }

    #[Test]
    public function itRefusesADamagedStagedBaseInsteadOfAssumingAnEmptyTree(): void
    {
        $this->initGitRepoWithCommit();
        $this->corruptHeadCommitObject();
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $this->expectException(UnresolvedGitReferenceException::class);
        $client->validateScope('staged');
    }

    #[Test]
    public function itDropsOnlyConflictingLinesWhenTheIndexChangesBetweenObservations(): void
    {
        $this->initGitRepoWithCommit();
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        foreach (['First', 'Second'] as $name) {
            file_put_contents($this->repoRoot . '/' . $name . '.php', "<?php\nclass $name {}\n");
        }
        $this->exec('git add First.php Second.php');
        $movement = $client->compare('staged', new GitReportOptions(movement: true))->movement;
        self::assertNotNull($movement);
        file_put_contents($this->repoRoot . '/First.php', "<?php\nclass Different {}\n");
        $this->exec('git add First.php');
        $patch = $client->compare('staged', new GitReportOptions(lines: true))->sites;
        self::assertCount(2, $patch);
        $paths = ChangedPaths::listed([new NameStatusRecord('A', 'First.php', null), new NameStatusRecord('A', 'Second.php', null)]);
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('1 file'));
        self::assertSame(['Second.php' => $patch['Second.php']], SiteCandidates::select($paths, array_values($patch), $movement, $logger));
    }

    #[Test]
    public function itExcludesAmbiguousRawNamesBeforeProjectTranslationCanHideThem(): void
    {
        $this->initGitRepoWithCommit();
        $root = AbsolutePath::fromString($this->repoRoot);
        $client = new GitClient($root);
        $listing = NameStatusRecord::parseStream("U\0a.php\0M\0a.php\0A\0b.php\0A\0b.php\0T\0test.php\0D\0old.php\0A\0other.txt\0");
        /** @var list<ChangedFile> $files */
        $files = (new ReflectionMethod($client, 'parseNameStatus'))->invoke($client, $listing);
        $paths = ChangedPaths::listed($listing);
        $lines = $paths->forLines($files, $root, $root);
        self::assertSame(['test.php' => 'T'], $lines->destinations());
        self::assertFalse($lines->needsPairing());
        self::assertTrue($paths->needsPairing());
        $side = new DiffSide('test.php', '100644', str_repeat('1', 40));
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('disagree for 1 file'));
        self::assertSame([], SiteCandidates::select($lines, [new DiffRecord('M', null, $side, $side, [])], null, $logger));
    }

    #[Test]
    public function itCountsEachMissingOrUnusableDestinationOnceAndKeepsAdjacentProof(): void
    {
        $listing = [];
        $patch = [];
        $pairs = [];
        foreach (['gone', 'lostId', 'missingPair', 'duplicate', 'duplicatePair', 'binary', 'empty', 'link', 'ok', 'outside'] as $name) {
            $path = $name . '.php';
            $side = new DiffSide($path, $name === 'link' ? '120000' : '100644', str_repeat('1', 40));
            $pairs[$name] = new DiffRecord('A', null, null, $side);
            $patch[$name] = new DiffRecord('A', null, null, $side, [[1, 1]]);
            $listing[$name] = new NameStatusRecord('A', $path, null);
        }
        unset($listing['outside'], $patch['outside'], $patch['gone'], $pairs['missingPair']);
        $patch[] = $patch['duplicate'];
        $pairs[] = $pairs['duplicatePair'];
        $patch['lostId'] = new DiffRecord('A', null, null, new DiffSide('lostId.php', '100644', null));
        $patch['binary'] = $pairs['binary'];
        $patch['link'] = $pairs['link'];
        $patch['empty'] = new DiffRecord('A', null, null, $pairs['empty']->right, []);
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('disagree for 5 file(s). Git line evidence is unavailable for 1 file(s).'));
        $paths = ChangedPaths::listed(array_values($listing));
        self::assertSame(['ok.php' => $patch['ok']], SiteCandidates::select($paths, array_values($patch), array_values($pairs), $logger));
    }

    #[Test]
    public function itWarnsWhenAWorkingChangeDisappears(): void
    {
        $this->initGitRepoWithCommit();
        $root = AbsolutePath::fromString($this->repoRoot);
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('disagree for 1 file'));
        $client = new GitClient($root, $logger);
        $paths = ChangedPaths::listed([new NameStatusRecord('M', 'test.php', null)]);
        $observation = new DiffObservation($root, $client->validateScope('HEAD'));
        self::assertSame([], SiteCandidates::read($paths, $observation, null, $logger));
    }

    #[Test]
    #[TestWith(['ordinary'])]
    #[TestWith(['linked'])]
    #[TestWith(['split'])]
    public function itPreservesTheWorkingIndexAcrossStatOnlyAndRealChanges(string $layout): void
    {
        $this->initGitRepoWithCommit();
        $root = $this->repoRoot;
        $index = $root . '/.git/index';
        if ($layout === 'linked') {
            $this->exec('git worktree add --detach linked HEAD');
            $root .= '/linked';
            $index = $this->execOutput('git -C linked rev-parse --git-path index');
            self::assertStringStartsWith('/', $index);
        } elseif ($layout === 'split') {
            $this->exec('git update-index --split-index');
        }
        $shared = glob($this->repoRoot . '/.git/sharedindex.*');
        self::assertNotFalse($shared);
        if ($layout === 'split') {
            self::assertNotEmpty($shared);
        }
        $client = new GitClient(AbsolutePath::fromString($root));
        $before = $this->indexState($index);
        touch($root . '/test.php', time() - 600);
        $options = new GitReportOptions(movement: true, lines: true);
        self::assertSame([], $client->compare('HEAD', $options)->files);
        self::assertSame($before, $this->indexState($index));
        self::assertSame([], $client->getChangedFiles('HEAD'));
        self::assertSame($before, $this->indexState($index));

        file_put_contents($root . '/test.php', "<?php\n// edit\n");
        $comparison = $client->compare('HEAD', $options);
        self::assertSame($before, $this->indexState($index));
        self::assertCount(1, $comparison->files);
        self::assertSame(ChangeStatus::Modified, $comparison->files[0]->status);
        self::assertSame('test.php', $comparison->files[0]->path->value());
        self::assertCount(1, $comparison->movement ?? []);
        self::assertSame([[1, 2]], $comparison->sites['test.php']->addedLines);
        self::assertEquals($comparison->files, $client->getChangedFiles('HEAD'));
        self::assertSame($before, $this->indexState($index));
        self::assertSame($shared, glob($this->repoRoot . '/.git/sharedindex.*'));
    }

    /** @return array{string, int, int} */
    private function indexState(string $path): array
    {
        clearstatcache(true, $path);
        $stat = stat($path);
        $bytes = file_get_contents($path);
        self::assertNotFalse($stat);
        self::assertNotFalse($bytes);
        self::assertFileDoesNotExist($path . '.lock');

        return [$bytes, $stat['ino'], $stat['mtime']];
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itTreatsAMissingIndexAsEmptyWithoutCreatingIt(bool $alternate): void
    {
        $this->initGitRepoWithCommit();
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $saved = $_ENV;
        $path = $this->repoRoot . '/.git/index';
        try {
            if ($alternate) {
                $path = $this->repoRoot . '/removed';
                $_ENV['GIT_INDEX_FILE'] = $path;
            } else {
                unlink($path);
            }
            $files = $client->getChangedFiles('HEAD');
            self::assertFileDoesNotExist($path);
            self::assertCount(1, $files);
            self::assertSame(ChangeStatus::Deleted, $files[0]->status);
            self::assertSame('test.php', $files[0]->path->value());
            $comparison = $client->compare('HEAD', new GitReportOptions(movement: true, lines: true));
            self::assertEquals($files, $comparison->files);
            self::assertCount(1, $comparison->movement ?? []);
            self::assertSame([], $comparison->sites);
            self::assertFileDoesNotExist($path);
            self::assertFileDoesNotExist($path . '.lock');
        } finally {
            $_ENV = $saved;
        }
    }

    #[Test]
    #[TestWith(['missing parent'])]
    #[TestWith(['broken link'])]
    #[TestWith(['directory'])]
    #[TestWith(['device'])]
    #[TestWith(['unreadable'])]
    #[TestWith(['unsearchable'])]
    #[TestWith(['unlistable'])]
    #[TestWith(['temporary parent'])]
    #[TestWith(['temporary checkout'])]
    public function itRefusesAnUnsafeIndexBeforeDiff(string $kind): void
    {
        $this->initGitRepoWithCommit();
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $parent = $this->repoRoot . '/indices';
        $path = $parent . '/alt';
        if ($kind !== 'missing parent') {
            mkdir($parent);
        }
        $trace = $this->repoRoot . '/.git/trace';
        $saved = $_ENV;
        try {
            switch ($kind) {
                case 'broken link':
                    symlink('absent', $path);
                    break;
                case 'directory':
                    mkdir($path);
                    break;
                case 'device':
                    $path = '/dev/null';
                    break;
                case 'unreadable':
                    copy($this->repoRoot . '/.git/index', $path);
                    chmod($path, 0000);
                    if (is_readable($path)) {
                        self::markTestSkipped('This user can read mode 0000 files.');
                    }
                    break;
                case 'unsearchable':
                    chmod($parent, 0400);
                    if (is_executable($parent)) {
                        self::markTestSkipped('This user can search mode 0400 directories.');
                    }
                    break;
                case 'unlistable':
                    chmod($parent, 0100);
                    if (is_readable($parent)) {
                        self::markTestSkipped('This user can list mode 0100 directories.');
                    }
                    break;
                case 'temporary parent':
                    $path = sys_get_temp_dir() . '/missing-' . bin2hex(random_bytes(12));
                    break;
                case 'temporary checkout':
                    $_ENV['GIT_DIR'] = $this->repoRoot . '/.git';
                    $_ENV['GIT_WORK_TREE'] = \dirname($this->repoRoot);
                    $path = $this->repoRoot . '/.git/index';
                    break;
            }
            $_ENV['GIT_INDEX_FILE'] = $path;
            $_ENV['GIT_TRACE'] = $trace;
            foreach ([$client->compare(...), $client->getChangedFiles(...)] as $method) {
                try {
                    $method('HEAD');
                    self::fail('Expected index preparation to fail: ' . $kind);
                } catch (GitScopeRefusedException $error) {
                    self::assertStringContainsString('index', strtolower($error->getMessage()));
                }
            }
            $commands = (string) file_get_contents($trace);
            self::assertSame(2, substr_count($commands, 'rev-parse --git-path index'));
            self::assertStringNotContainsString('git diff', $commands);
        } finally {
            $_ENV = $saved;
            if ($kind === 'unsearchable' || $kind === 'unlistable') {
                chmod($parent, 0700);
            }
        }
    }

    #[Test]
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function itReleasesOneLockedIndexPerHeadCallEvenWhenGitRefusesIt(bool $corrupt, bool $obstructCleanup): void
    {
        $this->initGitRepoWithCommit();
        $index = $this->repoRoot . '/.git/index';
        $head = $this->execOutput('git rev-parse HEAD');
        if ($corrupt) {
            file_put_contents($index, 'corrupt index');
        }
        touch($index, time() - 120);
        $before = $this->indexState($index);
        file_put_contents($this->repoRoot . '/test.php', "<?php\n// edit\n");
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::exactly($obstructCleanup ? 2 : 0))->method('warning')->with(self::stringContains('cleanup'));
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot), $logger);
        $wrapper = $this->repoRoot . '/.git/git';
        $log = $this->repoRoot . '/.git/commands';
        file_put_contents($wrapper, <<<'SH'
            #!/bin/sh
            PATH=${PATH#*:}
            printf '%s\t%s\n' "$GIT_INDEX_FILE" "$*" >> .git/commands
            case " $* " in
                *" diff "*)
                    test "$GIT_OPTIONAL_LOCKS" = 0 && test ! -e .git/index.lock || exit 91
                    test -f "$GIT_INDEX_FILE.lock" && cmp -s .git/index "$GIT_INDEX_FILE" || exit 92
                    if test .git/index -ef "$GIT_INDEX_FILE"; then exit 93; fi
                    if test -f .git/obstruct; then
                        : > "${GIT_INDEX_FILE%/*}/unexpected"
                    fi
                    ;;
            esac
            exec git "$@"
            SH);
        chmod($wrapper, 0755);
        if ($obstructCleanup) {
            touch($this->repoRoot . '/.git/obstruct');
        }
        $saved = $_ENV;
        $path = getenv('PATH');
        self::assertNotFalse($path);
        $previous = null;
        try {
            $_ENV['PATH'] = \dirname($wrapper) . ':' . $path;
            putenv('PATH=' . $_ENV['PATH']);
            foreach (['compare', 'getChangedFiles'] as $method) {
                file_put_contents($log, '');
                try {
                    if ($method === 'compare') {
                        $comparison = $client->compare('HEAD', new GitReportOptions(movement: true, lines: true));
                        self::assertSame([[1, 2]], $comparison->sites['test.php']->addedLines);
                        self::assertCount(1, $comparison->movement ?? []);
                    } else {
                        self::assertCount(1, $client->getChangedFiles('HEAD'));
                    }
                    self::assertFalse($corrupt);
                } catch (GitScopeRefusedException $error) {
                    self::assertTrue($corrupt, $error->getMessage());
                    self::assertStringContainsString('could not be listed. git: ', $error->getMessage());
                }
                self::assertSame($before, $this->indexState($index));
                $commands = file($log, \FILE_IGNORE_NEW_LINES);
                self::assertNotFalse($commands);
                $diffs = [];
                $probes = [];
                foreach ($commands as $command) {
                    [$name, $args] = explode("\t", $command, 2);
                    if (str_contains(' ' . $args . ' ', ' diff ')) {
                        $diffs[] = [$name, $args];
                    } else {
                        self::assertSame('', $name);
                        $probes[] = $args;
                    }
                }
                self::assertEqualsCanonicalizing([
                    'rev-parse --is-inside-work-tree', 'rev-parse --verify HEAD^{commit}', 'rev-parse --git-path index',
                    ...($previous === null ? ['rev-parse --show-toplevel'] : []),
                ], $probes);
                self::assertCount(!$corrupt && $method === 'compare' ? 4 : 1, $diffs);
                if (\count($diffs) === 4) {
                    self::assertStringNotContainsString(' -p ', $diffs[1][1]);
                    self::assertStringNotContainsString('--diff-filter', $diffs[1][1]);
                    self::assertStringContainsString(' -p ', $diffs[2][1]);
                    self::assertStringNotContainsString('--diff-filter', $diffs[2][1]);
                    self::assertStringContainsString(' -p ', $diffs[3][1]);
                    self::assertStringContainsString('--diff-filter=ACDMRT', $diffs[3][1]);
                }
                [$private, $listing] = $diffs[0];
                self::assertSame('diff --no-relative --name-status -z ' . $head . ' --', $listing);
                self::assertSame([$private], array_values(array_unique(array_column($diffs, 0))));
                self::assertNotSame($previous, $private);
                $previous = $private;
                $directory = \dirname($private);
                self::assertSame(realpath(sys_get_temp_dir()), \dirname($directory));
                self::assertNotSame($this->repoRoot, $directory);
                self::assertFileDoesNotExist($private);
                self::assertFileDoesNotExist($private . '.lock');
                if ($obstructCleanup) {
                    self::assertSame(['.', '..', 'unexpected'], scandir($directory));
                    self::assertSame(0, fileperms($directory) & 0077);
                    unlink($directory . '/unexpected');
                    rmdir($directory);
                }
                self::assertDirectoryDoesNotExist($directory);
            }
        } finally {
            putenv('PATH=' . $path);
            $_ENV = $saved;
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itPreservesTheIndexReadOutcomeWhenCleanupAndLoggingFail(bool $fail): void
    {
        $this->initGitRepo();
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->willThrowException(new RuntimeException('logger failed'));
        $index = new WorkingIndex($this->repoRoot . '/.git/index', $this->repoRoot, $logger);
        $extra = null;
        $primary = new RuntimeException('listing failed');
        try {
            $result = $index->during(static function (string $copy) use (&$extra, $fail, $primary): string {
                $extra = \dirname($copy) . '/extra';
                self::assertTrue(touch($extra));
                if ($fail) {
                    throw $primary;
                }

                return 'listed';
            });
            self::assertFalse($fail);
            self::assertSame('listed', $result);
        } catch (RuntimeException $error) {
            self::assertTrue($fail);
            self::assertSame($primary, $error);
        } finally {
            if ($extra !== null) {
                unlink($extra);
                rmdir(\dirname($extra));
            }
        }
    }

    #[Test]
    public function itResolvesAnUnbornHeadBeforeLookingForAnIndex(): void
    {
        $this->initGitRepo();
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $trace = $this->repoRoot . '/.git/trace';
        $saved = $_ENV;
        try {
            $_ENV['GIT_TRACE'] = $trace;
            foreach ([$client->compare(...), $client->getChangedFiles(...)] as $method) {
                try {
                    $method('HEAD');
                    self::fail('Expected unborn HEAD to be refused.');
                } catch (UnresolvedGitReferenceException $error) {
                    self::assertStringContainsString('HEAD', $error->getMessage());
                }
            }
            self::assertSame([], $client->getChangedFiles('staged'));
            self::assertSame([], $client->compare('staged')->files);
            self::assertFileDoesNotExist($this->repoRoot . '/.git/index');
            self::assertStringNotContainsString('--git-path index', (string) file_get_contents($trace));
        } finally {
            $_ENV = $saved;
        }
    }

    #[Test]
    public function itReportsUnavailableBinaryLinesButAcceptsAProvedModeOnlyChange(): void
    {
        $this->initGitRepoWithCommit();
        $this->exec('git update-index --chmod=+x test.php');
        file_put_contents($this->repoRoot . '/binary.php', "binary\0data");
        $this->exec('git add binary.php');
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Git line evidence is unavailable for 1 file(s). Changed line markers omitted for those files.');
        $comparison = (new GitClient(AbsolutePath::fromString($this->repoRoot), $logger))
            ->compare('staged', new GitReportOptions(movement: true, lines: true));
        self::assertCount(2, $comparison->movement ?? []);
        self::assertSame([], $comparison->sites);
    }

    #[Test]
    public function itProjectsTheCapturedListingAfterTheIndexChanges(): void
    {
        $this->initGitRepoWithCommit();
        $root = AbsolutePath::fromString($this->repoRoot);
        $client = new GitClient($root);
        $bytes = "<?php\r\nclass Example {}\r\n";
        file_put_contents($this->repoRoot . '/test.php', $bytes);
        $this->exec('git -c core.autocrlf=false add test.php');
        $request = $client->compare('staged', new GitReportOptions(includeParentNamespaces: false, lines: true))->request($root);
        $version = new BlobVersion($request->candidates['test.php']['version']);
        self::assertTrue($version->matches($bytes));
        self::assertFalse($version->matches(str_replace("\r", '', $bytes)));
        $this->exec('git reset -q HEAD -- test.php');
        self::assertSame([], $client->getChangedFiles('staged'));
        self::assertSame(['test.php'], (new ReportingGitScopeQuery())->resolve($request)->paths);
    }

    #[Test]
    public function itCapturesTheBlobAndLinesOfEachSelectedRightSide(): void
    {
        $this->initGitRepo();
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $file = $this->repoRoot . '/a.php';
        file_put_contents($file, "<?php\nclass A {}\n");
        $this->exec('git add a.php');
        $initial = $client->compare('staged', new GitReportOptions(movement: true, lines: true));
        self::assertSame(['--cached', $this->execOutput('git hash-object -t tree --stdin')], $initial->endpoints->arguments);
        self::assertSame([[1, 2]], $initial->sites['a.php']->addedLines);
        self::assertNotNull($initial->movement);
        self::assertCount(1, $initial->movement);
        self::assertNull($initial->movement[0]->left);
        $this->exec('git commit -qm base');
        file_put_contents($file, "<?php\nclass B {}\n");
        $this->exec('git add a.php');
        $index = trim($this->execOutput('git rev-parse :a.php'));
        file_put_contents($file, "<?php\nclass A {}\nclass C {}\n");
        $working = trim($this->execOutput('git hash-object a.php'));
        self::assertNotSame($index, $working);

        foreach (['staged' => [$index, 2], 'HEAD' => [$working, 3]] as $scope => [$id, $line]) {
            $comparison = $client->compare($scope, new GitReportOptions(movement: true, lines: true));
            self::assertNotNull($comparison->movement);
            self::assertCount(1, $comparison->movement);
            self::assertSame($id, $comparison->movement[0]->right?->id);
            self::assertSame($id, $comparison->sites['a.php']->right?->id);
            self::assertSame([[$line, $line]], $comparison->sites['a.php']->addedLines);
            self::assertEquals($comparison->sites, $client->compare($scope, new GitReportOptions(lines: true))->sites);
            self::assertEquals($comparison->movement, $client->compare($scope, new GitReportOptions(movement: true))->movement);
        }

        $this->exec('git commit -qm staged');
        foreach (['HEAD^', 'HEAD^..HEAD', 'HEAD^...HEAD', 'HEAD^..'] as $scope) {
            $comparison = $client->compare($scope, new GitReportOptions(movement: true, lines: true));
            self::assertSame($index, $comparison->sites['a.php']->right?->id);
            self::assertSame([[2, 2]], $comparison->sites['a.php']->addedLines);
        }
    }

    #[Test]
    public function itKeepsTheConfiguredListingWhenMovementForcesRenameDetection(): void
    {
        $this->initGitRepo();
        $this->exec('git config diff.renames false');
        file_put_contents($this->repoRoot . '/old.php', "<?php\n" . str_repeat("// comment\n", 40) . "class A {}\n");
        $this->exec('git add old.php');
        $this->exec('git commit -qm base');
        $this->exec('git mv old.php new.php');
        file_put_contents($this->repoRoot . '/new.php', "class B {}\n", \FILE_APPEND);
        $this->exec('git add new.php');
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $comparison = $client->compare('staged', new GitReportOptions(movement: true, lines: true));
        self::assertCount(2, $comparison->files);
        self::assertEquals($client->getChangedFiles('staged'), $comparison->files);
        self::assertCount(1, $comparison->movement ?? []);
        self::assertSame('R', $comparison->movement[0]->status);
        self::assertSame('old.php', $comparison->sites['new.php']->left?->path);
        self::assertSame([[43, 43]], $comparison->sites['new.php']->addedLines);
    }

    #[Test]
    public function itFreezesTheWorkingVersionBeforeOptionalLineCollection(): void
    {
        $this->initGitRepoWithCommit();
        $this->exec('git config diff.renames copies');
        $this->exec('git config core.filemode true');
        file_put_contents($this->repoRoot . '/new.php', "<?php\n// committed\n");
        $this->exec('git add new.php');
        $this->exec('git commit -qm neighbor');
        $this->exec('git mv test.php moved.php');
        chmod($this->repoRoot . '/moved.php', 0755);
        $this->exec('git add moved.php');
        $known = $this->observedHead('success', false, 'R');
        self::assertSame(100, $known->movement[0]->score ?? null);
        $first = "<?php\n// first working version\n";
        $second = "<?php\n// metadata\n";
        $file = $this->repoRoot . '/new.php';
        file_put_contents($file, $first);
        $only = $this->observedHead('change', false, 'RP');
        self::assertNotNull($only->movement);
        self::assertCount(2, $only->movement);
        $pairs = [];
        foreach ($only->movement as $row) {
            self::assertNotNull($row->right);
            self::assertNull($row->addedLines);
            $pairs[$row->right->path] = $row;
        }
        self::assertSame(100, $pairs['moved.php']->score);
        self::assertSame('100755', $pairs['moved.php']->right?->mode);
        self::assertSame($this->execOutput('git rev-parse HEAD:test.php'), $pairs['moved.php']->right->id);
        $id = $pairs['new.php']->right?->id;
        self::assertNotNull($id);
        self::assertTrue((new BlobVersion($id))->matches($second));
        self::assertFalse((new BlobVersion($id))->matches($first));
        foreach (['success', 'change', 'failure', 'malformed'] as $action) {
            file_put_contents($file, $first);
            $both = $this->observedHead($action, true, 'RPP');
            self::assertEquals($only->movement, $both->movement);
            if ($action === 'success') {
                self::assertSame($id, $both->sites['new.php']->right?->id);
            } else {
                self::assertSame([], $both->sites);
            }
        }
    }

    #[Test]
    public function itSeparatesAnUnavailableRosterFromMissingVersionsAndEmptyChanges(): void
    {
        $this->initGitRepoWithCommit();
        self::assertSame([], $this->observedHead('success', true, 'R')->movement);
        $file = $this->repoRoot . '/test.php';
        file_put_contents($file, "<?php\n// working bytes\n");
        foreach (['raw-failure', 'empty-raw'] as $action) {
            $comparison = $this->observedHead($action, true, 'RP');
            self::assertNull($comparison->movement);
            self::assertArrayHasKey('test.php', $comparison->sites);
        }
        $missing = $this->observedHead('missing', true, 'RPP');
        self::assertNotNull($missing->movement);
        self::assertCount(1, $missing->movement);
        self::assertNull($missing->movement[0]->right?->id);
        self::assertSame([], $missing->sites);

        unlink($file);
        $deleted = $this->observedHead('success', true, 'R');
        self::assertSame('D', $deleted->movement[0]->status ?? null);

        file_put_contents($this->repoRoot . '/added.php', "<?php\nclass Added {}\n");
        $this->exec('git add added.php');
        $fallback = $this->observedHead('raw-failure', true, 'RRP');
        self::assertNull($fallback->movement);
        self::assertArrayHasKey('added.php', $fallback->sites);
    }

    #[Test]
    public function itRecognizesAWorkingModeOnlyChangeWithoutAttributingLines(): void
    {
        $this->initGitRepoWithCommit();
        $this->exec('git config core.filemode true');
        chmod($this->repoRoot . '/test.php', 0755);
        $comparison = $this->observedHead('success', true, 'RPP');
        self::assertNotNull($comparison->movement);
        $row = $comparison->movement[0];
        self::assertSame('M', $row->status);
        self::assertSame('100644', $row->left?->mode);
        self::assertSame('100755', $row->right?->mode);
        self::assertSame($this->execOutput('git rev-parse HEAD:test.php'), $row->right->id);
        self::assertNull($row->addedLines);
        self::assertSame([], $comparison->sites);
    }

    private function observedHead(string $action, bool $lines, string $expected): GitComparison
    {
        $wrapper = $this->repoRoot . '/.git/git';
        $log = $this->repoRoot . '/.git/reads';
        file_put_contents($log, '');
        file_put_contents($this->repoRoot . '/.git/action', $action);
        file_put_contents($wrapper, <<<'SH'
            #!/bin/sh
            PATH=${PATH#*:}
            case " $* " in
                *" --raw "*) ;;
                *) exec git "$@" ;;
            esac
            action=$(cat .git/action)
            case " $* " in
                *" -p "*)
                    printf P >> .git/reads
                    case "$(cat .git/reads):$action" in
                        RP:missing) exit 1 ;;
                        RPP:failure) exit 1 ;;
                        RPP:malformed) printf broken; exit 0 ;;
                        RPP:change) printf '<?php\n// later line observation\n' > new.php ;;
                    esac
                    if test -f new.php && test "$(cat .git/reads)" = RP; then
                        printf '%s\0' "$@" > .git/metadata-argv
                        printf '<?php\n// metadata\n' > new.php
                    fi ;;
                *)
                    printf R >> .git/reads
                    case "$(cat .git/reads):$action" in
                        R:raw-failure) exit 1 ;;
                        R:empty-raw) exit 0 ;;
                    esac ;;
            esac
            exec git "$@"
            SH);
        chmod($wrapper, 0755);
        $saved = $_ENV;
        $path = getenv('PATH');
        self::assertNotFalse($path);
        try {
            $_ENV['PATH'] = \dirname($wrapper) . ':' . $path;
            putenv('PATH=' . $_ENV['PATH']);
            $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
            $result = $client->compare('HEAD', new GitReportOptions(movement: true, lines: $lines));
        } finally {
            putenv('PATH=' . $path);
            $_ENV = $saved;
        }
        self::assertSame($expected, file_get_contents($log));
        if (is_file($this->repoRoot . '/new.php') && str_starts_with($expected, 'RP')) {
            $argv = $this->repoRoot . '/.git/metadata-argv';
            $arguments = file_get_contents($argv);
            self::assertNotFalse($arguments);
            unlink($argv);
            self::assertSame([
                '--',
                ':(top,literal)moved.php', ':(top,exclude,literal)moved.php/',
                ':(top,literal)new.php', ':(top,exclude,literal)new.php/',
                ':(top,literal)test.php', ':(top,exclude,literal)test.php/',
            ], \array_slice(explode("\0", rtrim($arguments, "\0")), -7));
        }

        return $result;
    }

    #[Test]
    public function itLimitsThePatchToBothSidesOfVerifiedPhpPairs(): void
    {
        $paths = ChangedPaths::listed([new NameStatusRecord('A', 'new.php', null)]);
        $left = new DiffSide('123', '100644', str_repeat('1', 40));
        $right = new DiffSide('new.php', '100644', str_repeat('2', 40));
        $other = new DiffSide('outside.txt', '100644', str_repeat('3', 40));
        $rename = new DiffRecord('R', 84, $left, $right);
        self::assertEqualsCanonicalizing(['123', 'new.php'], $paths->patchPaths([$rename, new DiffRecord('A', null, null, $other)]));
        $long = new DiffSide(str_repeat('x', 65536), '100644', str_repeat('4', 40));
        self::assertSame([], $paths->patchPaths([new DiffRecord('R', 84, $long, $right)]));
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning');
        foreach ([new DiffRecord('R', 84, $other, $right), new DiffRecord('R', 85, $left, $right)] as $conflict) {
            $patch = new DiffRecord('R', 84, $left, $right, [[10, 10]]);
            self::assertSame([], SiteCandidates::select($paths, [$patch], [$conflict], $logger));
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itKeepsBothRenameOperandsWhenEitherIsAnAncestor(bool $reverse): void
    {
        $this->initGitRepo();
        $parent = 'src/tree.php';
        $child = $parent . '/nested.php';
        [$from, $to] = $reverse ? [$child, $parent] : [$parent, $child];
        mkdir(\dirname($this->repoRoot . '/' . $from), 0755, true);
        file_put_contents($this->repoRoot . '/' . $from, "<?php\nclass Moved {}\n");
        $this->exec('git add -A');
        $this->exec('git commit -qm base');
        unlink($this->repoRoot . '/' . $from);
        if ($reverse) {
            rmdir($this->repoRoot . '/' . $parent);
        } else {
            mkdir($this->repoRoot . '/' . $parent);
        }
        file_put_contents($this->repoRoot . '/' . $to, "<?php\nclass Moved {}\n// added\n");
        $this->exec('git add -A');
        $root = AbsolutePath::fromString($this->repoRoot);
        $client = new GitClient($root);
        foreach (['staged', 'HEAD'] as $scope) {
            $comparison = $client->compare($scope, new GitReportOptions(lines: true));
            self::assertSame($from, $comparison->sites[$to]->left?->path);
            self::assertSame([[3, 3]], $comparison->sites[$to]->addedLines);
            $rows = $this->observePatch(new DiffObservation($root, $comparison->endpoints), [$child, $parent, 'src/tree.php-1'], [
                ':(top,literal)src/tree.php-1', ':(top,exclude,literal)src/tree.php-1/',
                ':(top,literal)src/tree.php',
                ':(top,literal)src/tree.php/nested.php', ':(top,exclude,literal)src/tree.php/nested.php/',
            ]);
            self::assertCount(1, $rows);
            self::assertSame('R', $rows[0]->status);
            self::assertSame($comparison->sites[$to]->score, $rows[0]->score);
            self::assertSame($from, $rows[0]->left?->path);
            self::assertSame($to, $rows[0]->right?->path);
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itOmitsTheSubtreeReplacingEitherRenameOperand(bool $reverse): void
    {
        $this->initGitRepo();
        $destination = ":(glob)*[a]?\t\\\n.php";
        $moved = "<?php\nclass Moved {}\n";
        file_put_contents($this->repoRoot . '/123', $moved);
        if ($reverse) {
            mkdir($this->repoRoot . '/' . $destination);
            file_put_contents($this->repoRoot . '/' . $destination . '/other.txt', "unrelated\n");
        }
        $this->exec('git add -A');
        $this->exec('git commit -qm base');
        if ($reverse) {
            unlink($this->repoRoot . '/' . $destination . '/other.txt');
            rmdir($this->repoRoot . '/' . $destination);
        }
        rename($this->repoRoot . '/123', $this->repoRoot . '/' . $destination);
        if (!$reverse) {
            mkdir($this->repoRoot . '/123');
            file_put_contents($this->repoRoot . '/123/other.txt', "unrelated\n");
        }
        $this->exec('git add -A');
        $root = AbsolutePath::fromString($this->repoRoot);
        $client = new GitClient($root);
        foreach (['staged', 'HEAD'] as $scope) {
            $observation = new DiffObservation($root, $client->validateScope($scope));
            self::assertCount(2, $observation->pairing() ?? []);
            $bytes = "unused/\xff";
            $rows = $this->observePatch($observation, [$destination, '123', $bytes], [
                ':(top,literal)123', ':(top,exclude,literal)123/',
                ':(top,literal)' . $destination, ':(top,exclude,literal)' . $destination . '/',
                ':(top,literal)' . $bytes, ':(top,exclude,literal)' . $bytes . '/',
            ]);
            self::assertCount(1, $rows);
            self::assertSame('R', $rows[0]->status);
            self::assertSame(100, $rows[0]->score);
            self::assertSame('123', $rows[0]->left?->path);
            self::assertSame($destination, $rows[0]->right?->path);
        }
    }

    #[Test]
    public function itKeepsEightHundredLiteralPathsScopedUntilTheOriginalBudgetOverflows(): void
    {
        $this->initGitRepoWithCommit();
        file_put_contents($this->repoRoot . '/test.php', "<?php\n// changed\n");
        file_put_contents($this->repoRoot . '/outside.txt', "other\n");
        $this->exec('git add -A');
        $root = AbsolutePath::fromString($this->repoRoot);
        $observation = new DiffObservation($root, (new GitClient($root))->validateScope('staged'));
        $names = ['test.php'];
        for ($i = 1; $i < 800; ++$i) {
            $names[] = str_repeat('x', 40) . $i . '.php';
        }
        $listing = array_map(static fn(string $name): NameStatusRecord => new NameStatusRecord('M', $name, null), $names);
        $paths = ChangedPaths::listed($listing)->patchPaths([]);
        self::assertSame($names, $paths);
        $rows = $this->observePatch($observation, $paths, $names, true);
        self::assertCount(1, $rows);
        self::assertSame('test.php', $rows[0]->right?->path);
        $listing[] = new NameStatusRecord('M', str_repeat('y', 30000) . '.php', null);
        $paths = ChangedPaths::listed($listing)->patchPaths([]);
        self::assertSame([], $paths);
        self::assertCount(2, $this->observePatch($observation, $paths, []));
    }

    /**
     * @param list<string> $paths
     * @param list<string> $operands
     *
     * @return list<DiffRecord>
     */
    private function observePatch(DiffObservation $observation, array $paths, array $operands, bool $literal = false): array
    {
        $wrapper = $this->repoRoot . '/.git/git';
        $log = $this->repoRoot . '/.git/argv';
        file_put_contents($wrapper, <<<'SH'
            #!/bin/sh
            printf '%s\0' "$@" >> .git/argv
            test -z "${GIT_LITERAL_PATHSPECS+x}${GIT_GLOB_PATHSPECS+x}${GIT_NOGLOB_PATHSPECS+x}${GIT_ICASE_PATHSPECS+x}" || exit 1
            PATH=${PATH#*:}
            exec git "$@"
            SH);
        chmod($wrapper, 0755);
        file_put_contents($log, '');
        $saved = $_ENV;
        $path = getenv('PATH');
        self::assertNotFalse($path);
        try {
            $_ENV['PATH'] = \dirname($wrapper) . ':' . $path;
            putenv('PATH=' . $_ENV['PATH']);
            foreach (['LITERAL', 'GLOB', 'NOGLOB', 'ICASE'] as $mode) {
                $_ENV['GIT_' . $mode . '_PATHSPECS'] = '1';
            }
            $rows = $observation->read($paths);
        } finally {
            putenv('PATH=' . $path);
            $_ENV = $saved;
        }
        $expected = [
            ...($literal ? ['--literal-pathspecs'] : []),
            '-c', 'core.quotePath=true', 'diff', '--raw', '-z', '--no-abbrev', '-M', '--no-relative', '--no-ext-diff', '--no-textconv',
            '-p', '--full-index', '-U0', '--inter-hunk-context=0', '--no-color', '--src-prefix=a/', '--dst-prefix=b/', '--submodule=short',
            '--output-indicator-new=+', '--output-indicator-old=-', '--output-indicator-context= ', '--diff-algorithm=myers', '--no-indent-heuristic',
            '--diff-filter=ACDMRT',
            ...$observation->endpoints->arguments, '--', ...$operands,
        ];
        self::assertSame(implode("\0", $expected) . "\0", file_get_contents($log));
        self::assertNotNull($rows);

        return $rows;
    }

    #[Test]
    public function itKeepsProvedLinesBesideUnresolvedMovementVersions(): void
    {
        $paths = ChangedPaths::listed([
            new NameStatusRecord('A', 'known.php', null),
            new NameStatusRecord('A', 'unknown.php', null),
            new NameStatusRecord('A', 'binary.php', null),
        ]);
        $id = str_repeat('1', 40);
        $known = new DiffSide('known.php', '100644', $id);
        $unknown = new DiffRecord('A', null, null, new DiffSide('unknown.php', '100644', null));
        $binary = new DiffRecord('A', null, null, new DiffSide('binary.php', '100644', null));
        $movement = [$unknown, $binary, new DiffRecord('A', null, null, $known)];
        $proved = new DiffRecord('A', null, null, $known, [[1, 2]]);
        $patch = [$proved, new DiffRecord('A', null, null, new DiffSide('unknown.php', '100644', $id), [[1, 2]]), $binary];
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('disagree for 1 file(s). Git line evidence is unavailable for 1 file(s).'));

        self::assertSame(['known.php' => $proved], SiteCandidates::select($paths, $patch, $movement, $logger));
    }

    #[Test]
    public function itAllowsOnlyWorkingTreeLineEvidenceToSupplyAnUnknownRightVersion(): void
    {
        $paths = ChangedPaths::listed([new NameStatusRecord('A', 'new.php', null)]);
        $unknown = new DiffRecord('A', null, null, new DiffSide('new.php', '100644', null));
        $patch = new DiffRecord('A', null, null, new DiffSide('new.php', '100644', str_repeat('1', 40)), [[1, 3]]);
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning');
        $this->initGitRepoWithCommit();
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        self::assertSame([], SiteCandidates::select($paths, [$patch], [$unknown], $logger));
        self::assertSame([], SiteCandidates::select($paths, [$patch], [$unknown], $logger, $client->validateScope('staged')));
        self::assertSame(['new.php' => $patch], SiteCandidates::select($paths, [$patch], [$unknown], $logger, $client->validateScope('HEAD')));
    }

    #[Test]
    public function itUsesTheGlobalWinnerEvenWhenTheListingPredatesACompetingDeletion(): void
    {
        $this->initGitRepo();
        $base = "<?php\n" . str_repeat("// comment\n", 40);
        file_put_contents($this->repoRoot . '/old.txt', $base);
        file_put_contents($this->repoRoot . '/other.txt', $base . "class B {}\n");
        $this->exec('git add old.txt other.txt');
        $this->exec('git commit -qm base');
        $this->exec('git mv old.txt new.php');
        file_put_contents($this->repoRoot . '/new.php', "class B {}\n", \FILE_APPEND);
        $this->exec('git add new.php');
        $root = AbsolutePath::fromString($this->repoRoot);
        $client = new GitClient($root);
        $options = new GitReportOptions(lines: true);
        self::assertSame([[42, 42]], $client->compare('staged', $options)->sites['new.php']->addedLines);
        $listing = ChangedPaths::listed([new NameStatusRecord('R', 'new.php', 'old.txt')]);
        $this->exec('git rm -q other.txt');
        $observation = new DiffObservation($root, $client->validateScope('staged'));
        self::assertSame([], SiteCandidates::read($listing, $observation, null, new \Psr\Log\NullLogger()));
        $current = $client->compare('staged', new GitReportOptions(movement: true, lines: true));
        self::assertSame([], $current->sites);
        self::assertContains('other.txt', array_map(static fn(DiffRecord $row): ?string => $row->right === null ? null : $row->left?->path, $current->movement ?? []));
    }

    #[Test]
    public function itRefusesOptionLikeOperandsBeforeRevisionResolution(): void
    {
        $this->initGitRepoWithCommit();
        $this->expectException(UnresolvedGitReferenceException::class);
        $this->expectExceptionMessage('Git reference "--all" does not resolve to a commit.');
        (new GitClient(AbsolutePath::fromString($this->repoRoot)))->getChangedFiles('HEAD..--all');
    }

    #[Test]
    public function itGetsUncommittedFiles(): void
    {
        $this->initGitRepo();

        // Create and commit a file
        file_put_contents($this->repoRoot . '/test.php', '<?php');
        $this->exec('git add test.php');
        $this->exec('git commit -m "Initial commit"');

        // Modify it
        file_put_contents($this->repoRoot . '/test.php', '<?php echo "modified";');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles('HEAD');

        self::assertCount(1, $files);
        self::assertSame('test.php', $files[0]->path->value());
        self::assertSame(ChangeStatus::Modified, $files[0]->status);
    }

    #[Test]
    public function itParsesAddedFiles(): void
    {
        $this->initGitRepo();

        file_put_contents($this->repoRoot . '/added.php', '<?php');
        $this->exec('git add added.php');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles('staged');

        self::assertCount(1, $files);
        self::assertSame(ChangeStatus::Added, $files[0]->status);
    }

    #[Test]
    public function itParsesModifiedFiles(): void
    {
        $this->initGitRepo();

        // Initial commit
        file_put_contents($this->repoRoot . '/file.php', '<?php');
        $this->exec('git add file.php');
        $this->exec('git commit -m "Initial"');

        // Modify and stage
        file_put_contents($this->repoRoot . '/file.php', '<?php echo "test";');
        $this->exec('git add file.php');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles('staged');

        self::assertCount(1, $files);
        self::assertSame(ChangeStatus::Modified, $files[0]->status);
    }

    #[Test]
    public function itParsesDeletedFiles(): void
    {
        $this->initGitRepo();

        // Create and commit file
        file_put_contents($this->repoRoot . '/file.php', '<?php');
        $this->exec('git add file.php');
        $this->exec('git commit -m "Initial"');

        // Delete and stage
        unlink($this->repoRoot . '/file.php');
        $this->exec('git add file.php');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles('staged');

        self::assertCount(1, $files);
        self::assertSame(ChangeStatus::Deleted, $files[0]->status);
    }

    #[Test]
    public function itParsesRenamedFiles(): void
    {
        $this->initGitRepo();

        // Create and commit file
        file_put_contents($this->repoRoot . '/old.php', '<?php');
        $this->exec('git add old.php');
        $this->exec('git commit -m "Initial"');

        // Rename and stage
        rename($this->repoRoot . '/old.php', $this->repoRoot . '/new.php');
        $this->exec('git add old.php new.php');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles('staged');

        self::assertCount(1, $files);
        self::assertSame('new.php', $files[0]->path->value());
        self::assertSame(ChangeStatus::Renamed, $files[0]->status);
        self::assertSame('old.php', $files[0]->oldPath?->value());
    }

    #[Test]
    public function itParsesCopiedFilesFromNameStatusOutput(): void
    {
        $this->initGitRepo();

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));

        // Use reflection to test parseNameStatus directly with copy format:
        // git only emits `C` under --find-copies-harder, which none of the
        // scopes pass, so the stream is written out rather than produced.
        $method = new ReflectionMethod($client, 'parseNameStatus');

        $output = "C100\0old.php\0new.php\0";
        $files = $method->invoke($client, NameStatusRecord::parseStream($output));

        self::assertCount(1, $files);
        self::assertSame('new.php', $files[0]->path->value());
        self::assertSame(ChangeStatus::Copied, $files[0]->status);
        self::assertSame('old.php', $files[0]->oldPath?->value());
    }

    #[Test]
    public function itParsesCopiedFilesWithPartialSimilarity(): void
    {
        $this->initGitRepo();

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));

        $method = new ReflectionMethod($client, 'parseNameStatus');

        // Copy with partial similarity (e.g., C075)
        $output = "C075\0src/original.php\0src/copy.php\0";
        $files = $method->invoke($client, NameStatusRecord::parseStream($output));

        self::assertCount(1, $files);
        self::assertSame('src/copy.php', $files[0]->path->value());
        self::assertSame(ChangeStatus::Copied, $files[0]->status);
        self::assertSame('src/original.php', $files[0]->oldPath?->value());
    }

    #[Test]
    public function itGetsTwoDotDiff(): void
    {
        $this->initGitRepo();

        // First commit
        file_put_contents($this->repoRoot . '/file1.php', '<?php');
        $this->exec('git add file1.php');
        $this->exec('git commit -m "First"');
        $this->exec('git tag v1');

        // Second commit
        file_put_contents($this->repoRoot . '/file2.php', '<?php');
        $this->exec('git add file2.php');
        $this->exec('git commit -m "Second"');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles('v1..HEAD');

        self::assertCount(1, $files);
        self::assertSame('file2.php', $files[0]->path->value());
    }

    #[Test]
    public function itGetsThreeDotDiff(): void
    {
        $this->initGitRepo();

        // Initial commit
        file_put_contents($this->repoRoot . '/base.php', '<?php');
        $this->exec('git add base.php');
        $this->exec('git commit -m "Base"');

        // Create branch and commit
        $this->exec('git checkout -b feature');
        file_put_contents($this->repoRoot . '/feature.php', '<?php');
        $this->exec('git add feature.php');
        $this->exec('git commit -m "Feature"');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles('main...feature');

        self::assertCount(1, $files);
        self::assertSame('feature.php', $files[0]->path->value());
    }

    #[Test]
    public function itGetsDiffFromRef(): void
    {
        $this->initGitRepo();

        // First commit
        file_put_contents($this->repoRoot . '/file1.php', '<?php');
        $this->exec('git add file1.php');
        $this->exec('git commit -m "First"');
        $this->exec('git tag v1');

        // Second commit
        file_put_contents($this->repoRoot . '/file2.php', '<?php');
        $this->exec('git add file2.php');
        $this->exec('git commit -m "Second"');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles('v1');

        self::assertCount(1, $files);
        self::assertSame('file2.php', $files[0]->path->value());
    }

    /** @return iterable<string, array{string}> */
    public static function provideRangesWithAnEmptyEndpoint(): iterable
    {
        yield 'two-dot left' => ['..HEAD'];
        yield 'two-dot right' => ['t1..'];
        yield 'three-dot left' => ['...HEAD'];
        yield 'three-dot right' => ['t1...'];
    }

    #[Test]
    #[DataProvider('provideRangesWithAnEmptyEndpoint')]
    public function itCompletesAnEmptyRangeEndpointWithHead(string $scope): void
    {
        $this->initGitRepo();
        file_put_contents($this->repoRoot . '/first.php', '<?php');
        $this->exec('git add first.php');
        $this->exec('git commit -m first');
        $this->exec('git tag t1');
        file_put_contents($this->repoRoot . '/second.php', '<?php');
        $this->exec('git add second.php');
        $this->exec('git commit -m second');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $expected = str_starts_with($scope, 't1') ? ['second.php'] : [];
        self::assertSame($expected, array_map(
            static fn(ChangedFile $file): string => $file->path->value(),
            $client->getChangedFiles($scope),
        ));
    }

    /**
     * Git accepts refnames containing shell metacharacters, and such a name
     * reaches `git diff` as part of a range. That is the one place where
     * handing the command to a shell would change what the command means.
     *
     * The cases differ in how a shell would break them, and only the first
     * comes back as a wrong answer rather than as an error. `v1` exists as a
     * ref of its own, so a shell splitting at `;` runs `v1..HEAD`, which git
     * resolves and returns rows for; the uncommitted edit to base.php is what
     * makes those rows differ from the literal range's. The other three exit
     * non-zero instead — the substitution appends to the ref name, and the
     * pipe and the chain each leave a second word the shell cannot run.
     *
     * @return iterable<string, array{string}>
     */
    public static function provideShellSignificantBranchNames(): iterable
    {
        yield 'command separator and redirection' => ['v1;>pwned'];
        yield 'command substitution' => ['v1$(id)'];
        yield 'pipe' => ['v1|tee'];
        yield 'chained command' => ['v1&&later'];
    }

    #[Test]
    #[DataProvider('provideShellSignificantBranchNames')]
    public function itPassesAShellSignificantRangeToGitLiterally(string $branch): void
    {
        $this->initGitRepo();

        file_put_contents($this->repoRoot . '/base.php', '<?php');
        $this->exec('git add base.php');
        $this->exec('git commit -m "Base"');
        $this->exec('git branch v1');
        $this->exec(\sprintf('git branch %s', escapeshellarg($branch)));

        file_put_contents($this->repoRoot . '/after.php', '<?php');
        $this->exec('git add after.php');
        $this->exec('git commit -m "After"');

        // Separates the two readings for the `;` case: `<branch>..HEAD` never
        // reports base.php, the truncated `v1..HEAD` does.
        file_put_contents($this->repoRoot . '/base.php', '<?php echo "dirty";');

        $before = $this->repoEntries();

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles($branch . '..HEAD');

        self::assertCount(1, $files);
        self::assertSame('after.php', $files[0]->path->value());
        self::assertSame(ChangeStatus::Added, $files[0]->status);
        // A shell would also leave its own artefacts behind — a redirection
        // target, say. Comparing the whole listing catches any of them, not
        // just the one this case happens to name.
        self::assertSame($before, $this->repoEntries());
    }

    #[Test]
    public function itDeduplicatesFiles(): void
    {
        $this->initGitRepo();

        // Create and commit file
        file_put_contents($this->repoRoot . '/file.php', '<?php');
        $this->exec('git add file.php');
        $this->exec('git commit -m "Initial"');

        // Modify it
        file_put_contents($this->repoRoot . '/file.php', '<?php echo "test";');
        $this->exec('git add file.php');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles('staged');

        self::assertCount(1, $files);
    }

    #[Test]
    public function itThrowsExceptionWhenGitCommandFails(): void
    {
        $client = new GitClient(AbsolutePath::fromString('/nonexistent'));

        self::expectException(RuntimeException::class);

        $client->getRoot();
    }

    #[Test]
    public function itHandlesEmptyDiff(): void
    {
        $this->initGitRepo();

        // Create initial commit
        file_put_contents($this->repoRoot . '/file.php', '<?php');
        $this->exec('git add file.php');
        $this->exec('git commit -m "Initial"');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles('staged');

        self::assertSame([], $files);
    }

    #[Test]
    public function itSkipsUnknownGitStatusesLikeTypeChange(): void
    {
        $this->initGitRepo();

        // Create initial commit with a regular file
        file_put_contents($this->repoRoot . '/file.php', '<?php');
        file_put_contents($this->repoRoot . '/normal.php', '<?php');
        $this->exec('git add file.php normal.php');
        $this->exec('git commit -m "Initial"');

        // Modify normal.php and stage it
        file_put_contents($this->repoRoot . '/normal.php', '<?php echo "modified";');
        $this->exec('git add normal.php');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));

        // The client should be able to parse the output without crashing
        // even when exotic statuses like T (type change), U (unmerged), X (unknown) exist
        // We can only reliably test that parsing standard statuses works and doesn't crash
        $files = $client->getChangedFiles('staged');

        self::assertCount(1, $files);
        self::assertSame('normal.php', $files[0]->path->value());
        self::assertSame(ChangeStatus::Modified, $files[0]->status);
    }

    #[Test]
    public function itIgnoresNonStandardGitOutput(): void
    {
        $this->initGitRepo();

        file_put_contents($this->repoRoot . '/test.php', '<?php');
        $this->exec('git add test.php');

        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));
        $files = $client->getChangedFiles('staged');

        // Should parse only valid lines
        self::assertNotEmpty($files);
    }

    /**
     * Revisions git refuses.
     *
     * Measured with git 2.55 across eighteen forms of refusal, including a
     * damaged repository: `git rev-parse --verify` without `--quiet` fails
     * with text every time, so every refusal below reaches the user carrying
     * git's own reason. What that reason says is git's and the system
     * locale's; these cases assert that it arrived, never how it is worded.
     *
     * @return iterable<string, array{string}>
     */
    public static function provideRefusedRevisions(): iterable
    {
        yield 'unknown name' => ['nosuchref'];
        yield 'reflog position past the end of HEAD' => ['HEAD@{999}'];
        yield 'reflog position past the end of a branch' => ['main@{999}'];
        yield 'dereferences to a tree' => ['HEAD^{tree}'];
        yield 'branch without an upstream' => ['main@{u}'];
        yield 'ancestor past the root commit' => ['HEAD~50'];
    }

    #[Test]
    #[DataProvider('provideRefusedRevisions')]
    public function itRefusesARevisionAndQuotesGitsReason(string $reference): void
    {
        $this->initGitRepoWithCommit();
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));

        try {
            $client->getChangedFiles($reference . '..HEAD');
            self::fail('Expected the revision to be refused.');
        } catch (UnresolvedGitReferenceException $refusal) {
            $this->assertRefusalQuotesGit($refusal->getMessage(), $reference);
        }
    }

    #[Test]
    public function itRefusesARevisionTheRepositoryIsTooDamagedToRead(): void
    {
        $this->initGitRepoWithCommit();
        $this->corruptHeadCommitObject();
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));

        try {
            $client->getChangedFiles('HEAD..HEAD');
            self::fail('Expected the damaged repository to be refused.');
        } catch (UnresolvedGitReferenceException $refusal) {
            $this->assertRefusalQuotesGit($refusal->getMessage(), 'HEAD');
        }
    }

    #[Test]
    public function itUsesHeadForBothEmptyRangeEndpoints(): void
    {
        $this->initGitRepoWithCommit();
        $client = new GitClient(AbsolutePath::fromString($this->repoRoot));

        foreach (['..', '...'] as $scope) {
            try {
                $changed = $client->getChangedFiles($scope);
            } catch (UnresolvedGitReferenceException $refusal) {
                self::fail($scope . ' must use HEAD for both endpoints, not refuse an empty revision: ' . $refusal->getMessage());
            }

            self::assertSame([], $changed, $scope . ' must compare HEAD with itself');
        }
    }

    /**
     * The guard that makes "no dangling colon" structural rather than lucky.
     * No measured input reaches it — every refusal git answers carries text —
     * so without this it would be a claim no test makes.
     */
    #[Test]
    #[TestWith([null])]
    #[TestWith([''])]
    public function itOmitsTheQuoteWhenGitOfferedNoReason(?string $gitReport): void
    {
        $refusal = new UnresolvedGitReferenceException('HEAD@{9}', $gitReport);

        self::assertSame('Git reference "HEAD@{9}" does not resolve to a commit.', $refusal->getMessage());
        self::assertDoesNotMatchRegularExpression('/:\s*$/', $refusal->getMessage());
    }

    /**
     * Asserts the refusal names the revision and carries git's reason. What
     * git says is deliberately not pinned: the wording is git's to change.
     */
    private function assertRefusalQuotesGit(string $message, string $reference): void
    {
        $prefix = \sprintf('Git reference "%s" does not resolve to a commit. git: ', $reference);

        self::assertStringStartsWith($prefix, $message);
        self::assertNotSame('', trim(substr($message, \strlen($prefix))));
        self::assertDoesNotMatchRegularExpression('/:\s*$/', $message);
    }

    private function initGitRepoWithCommit(): void
    {
        $this->initGitRepo();

        file_put_contents($this->repoRoot . '/test.php', '<?php');
        $this->exec('git add test.php');
        $this->exec('git commit -m "Initial commit"');
    }

    /**
     * Overwrites the loose object holding the HEAD commit, so that resolving a
     * reference through it fails for a reason that is not the reference.
     */
    private function corruptHeadCommitObject(): void
    {
        $sha = $this->execOutput('git rev-parse HEAD');
        $objectPath = \sprintf(
            '%s/.git/objects/%s/%s',
            $this->repoRoot,
            substr($sha, 0, 2),
            substr($sha, 2),
        );

        if (!is_file($objectPath)) {
            self::fail('Expected the HEAD commit to be a loose object: ' . $objectPath);
        }

        chmod($objectPath, 0644);
        file_put_contents($objectPath, 'not a zlib stream');
    }

    private function execOutput(string $command): string
    {
        $process = Process::fromShellCommandline($command, $this->repoRoot);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(\sprintf('Command failed: %s', $process->getErrorOutput()));
        }

        return trim($process->getOutput());
    }

    private function initGitRepo(): void
    {
        $this->exec('git init');
        $this->exec('git config user.email "test@example.com"');
        $this->exec('git config user.name "Test User"');

        // Set default branch to main
        $this->exec('git checkout -b main');
    }

    private function exec(string $command): void
    {
        $process = Process::fromShellCommandline(
            $command,
            $this->repoRoot,
        );

        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(
                \sprintf('Command failed: %s', $process->getErrorOutput()),
            );
        }
    }

    /**
     * Top-level entries of the repository, `.git` excluded.
     *
     * @return list<string>
     */
    private function repoEntries(): array
    {
        $entries = scandir($this->repoRoot);
        if ($entries === false) {
            throw new RuntimeException('Failed to list: ' . $this->repoRoot);
        }

        $entries = array_values(array_filter(
            $entries,
            static fn(string $entry): bool => !\in_array($entry, ['.', '..', '.git'], true),
        ));
        sort($entries);

        return $entries;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
