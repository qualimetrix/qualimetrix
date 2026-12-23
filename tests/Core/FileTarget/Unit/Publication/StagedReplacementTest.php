<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\FileTarget\Unit\Publication;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\Publication\CheckedWrite;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\FileTarget\SiblingIdentity;
use Qualimetrix\Core\FileTarget\TemporarySibling;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Subprocess\ChildProcess;
use RuntimeException;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(StagedReplacement::class)]
#[CoversClass(CheckedWrite::class)]
#[CoversClass(TemporarySibling::class)]
#[CoversClass(SiblingIdentity::class)]
final class StagedReplacementTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/qmx-stage-' . bin2hex(random_bytes(6));
        mkdir($this->base, 0700);
    }

    protected function tearDown(): void
    {
        foreach ([$this->base, $this->base . '.moved'] as $directory) {
            if (!is_dir($directory)) {
                continue;
            }
            $entries = scandir($directory);
            self::assertIsArray($entries);
            foreach (array_diff($entries, ['.', '..']) as $entry) {
                unlink($directory . '/' . $entry);
            }
            rmdir($directory);
        }
    }

    #[Test]
    public function itRequiresPositiveCleanupEvidenceAndTracksTheLiveDescriptorUntilDiscard(): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function fstat($handle) {
        $GLOBALS['held'] = $handle;
        if ($GLOBALS['fault'] === 'handle') {
            trigger_error('handle refused', E_USER_WARNING);
            return false;
        }
        $stat = \fstat($handle);
        if (in_array($GLOBALS['fault'], ['zero-handle', 'zero-both'], true)) {
            $stat['ino'] = 0;
        }
        return $stat;
    }
    function lstat($path) {
        global $fault, $source, $base;
        if (($path === $base && $fault === 'parent') || ($path === $source && in_array($fault, ['name', 'scan', 'destructor'], true))) {
            trigger_error($fault . ' refused', E_USER_WARNING);
            return false;
        }
        $stat = \lstat($path);
        if (($path === $source && in_array($fault, ['zero-name', 'zero-both'], true)) || ($path === $base && $fault === 'zero-parent')) {
            $stat['ino'] = 0;
        }
        return $stat;
    }
    function opendir($path) {
        ++$GLOBALS['scans'];
        $GLOBALS['firstEntry'] = true;
        return \opendir($path);
    }
    function readdir($directory) {
        if ($GLOBALS['firstEntry']) {
            $GLOBALS['firstEntry'] = false;
            return '0';
        }
        if ($GLOBALS['fault'] === 'scan') {
            trigger_error('listing refused', E_USER_WARNING);
            return false;
        }
        return \readdir($directory);
    }
    function unlink($path) {
        ++$GLOBALS['removals'];
        return \unlink($path);
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileTargetFailure;
    use Qualimetrix\Core\FileTarget\Publication\NewName;
    use Qualimetrix\Core\FileTarget\Publication\PreparedTarget;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    require $argv[1];
    $base = $argv[2];
    foreach (['success', 'parent', 'handle', 'name', 'scan', 'zero-parent', 'zero-name', 'zero-handle', 'zero-both',
        'removed', 'substitute', 'rename', 'destructor', 'unpublished'] as $case) {
        $fault = null;
        $path = $base . '/' . $case;
        $prepared = PreparedTarget::prepare(TargetPath::resolve($path));
        $source = $prepared->siblingPath();
        $identity = $prepared->siblingIdentity();
        if ($case !== 'unpublished') {
            $prepared->publish('document', null, $case === 'rename' ? NewName::LastWriterWins : NewName::Exclusive);
            if ($identity->inode !== fileinode($path) || $prepared->publicationState() !== 'committed') {
                throw new \LogicException('Missing commit');
            }
        }
        if ($case === 'rename') {
            link($path, $source);
        } elseif ($case === 'removed' || $case === 'substitute') {
            unlink($source);
            if ($case === 'substitute') {
                file_put_contents($source, 'competitor');
            }
        }
        if (!$identity->sameAs($prepared->siblingIdentity())) {
            throw new \LogicException('Lost the held inode');
        }
        $fault = $case === 'unpublished' ? 'parent' : $case;
        $scans = $removals = 0;
        $detail = null;
        if (in_array($case, ['handle', 'zero-handle', 'zero-both'], true)) {
            try {
                $prepared->siblingIdentity();
                throw new \LogicException('Accepted an unusable descriptor');
            } catch (FileTargetFailure) {}
        }
        if ($case === 'destructor') {
            unset($prepared);
        } else {
            try {
                $prepared->discard();
            } catch (FileTargetFailure $e) {
                $detail = $e->detail;
            }
            $prepared->discard();
            try {
                $prepared->siblingIdentity();
                throw new \LogicException('Returned an identity after release');
            } catch (FileTargetFailure) {}
            if ($prepared->publicationState() !== ($case === 'unpublished' ? 'pending' : 'committed')) {
                throw new \LogicException('Release changed the outcome');
            }
        }
        if (is_resource($held) || ($case !== 'unpublished' && file_get_contents($path) !== 'document')) {
            throw new \LogicException('Leaked handle or lost document');
        }
        $result[$case] = [$detail, $scans, $removals, file_exists($source) ? file_get_contents($source) : null];
    }
    echo json_encode($result);
}
PHP;
        $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->base]);
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame('', $run['stderr']);
        $results = json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([null, 0, 1, null], $results['success']);
        self::assertSame(['parent refused', 0, 0, 'document'], $results['parent']);
        self::assertSame(['handle refused', 0, 0, 'document'], $results['handle']);
        self::assertSame(['name refused', 1, 0, 'document'], $results['name']);
        self::assertSame(['scan refused; listing refused', 1, 0, 'document'], $results['scan']);
        self::assertSame(['unusable directory identity', 0, 0, 'document'], $results['zero-parent']);
        self::assertSame(['unusable temporary name identity', 0, 0, 'document'], $results['zero-name']);
        foreach (['zero-handle', 'zero-both'] as $case) {
            self::assertSame(['unusable temporary file handle identity', 0, 0, 'document'], $results[$case]);
        }
        self::assertSame([null, 1, 0, null], $results['removed']);
        self::assertSame([null, 0, 0, 'competitor'], $results['substitute']);
        self::assertSame([null, 0, 0, 'document'], $results['rename']);
        self::assertSame([null, 1, 0, 'document'], $results['destructor']);
        self::assertSame(['parent refused', 0, 0, ''], $results['unpublished']);
    }

    #[Test]
    public function itRetainsTheOriginalParentAcrossANameCollision(): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function fopen($path, $mode) {
        if ($mode === 'x+e' && ++$GLOBALS['opens'] === 1) {
            $directory = dirname($path);
            rename($directory, $directory . '.moved');
            mkdir($directory, 0700);
            chmod($directory, 0700);
            file_put_contents($path, 'competitor');
            $GLOBALS['competitor'] = $path;
            return false;
        }
        return \fopen($path, $mode);
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileTargetFailure;
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    $opens = 0;
    $stage = StagedReplacement::create(AbsolutePath::fromString($argv[2]));
    $started = false;
    try {
        $stage->seal((static function () use (&$started) {
            $started = true;
            yield 'payload';
        })());
    } catch (FileTargetFailure $e) {
        echo json_encode([$e->kind->name, $e->reason, $stage->publicationState(), $opens, $started, file_get_contents($competitor)]);
    } finally {
        $stage->discard();
    }
}
PHP;
        $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->base]);
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame(
            ['IdentityChanged', 'replacement directory changed', 'pending', 2, false, 'competitor'],
            json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR),
        );
        self::assertSame(['.', '..'], scandir($this->base . '.moved'));
        $entries = scandir($this->base);
        self::assertIsArray($entries);
        self::assertCount(2, array_filter($entries, TemporarySibling::ownsName(...)));
    }

    #[Test]
    public function itHoldsOnlyTheReaderAndLinksTheSamePrivateInodeUnderRestrictiveUmask(): void
    {
        $mask = umask(0777);
        $stage = null;
        try {
            $stage = StagedReplacement::create(AbsolutePath::fromString($this->base));
            $temporary = $this->temporary();
            self::assertSame(0, fileperms($temporary) & 0777);
            self::assertSame(0777, umask());
            $stage->seal(['', "a\0", "\xff"]);
            self::assertSame(0600, fileperms($temporary) & 07777);
            $path = $this->base . '/new';
            $reader = [];
            foreach (get_resources('stream') as $stream) {
                $info = stream_get_meta_data($stream);
                if (($info['uri'] ?? null) === $temporary) {
                    $reader[] = $stream;
                    self::assertStringStartsWith('r', $info['mode']);
                    self::assertStringNotContainsString('+', $info['mode']);
                }
            }
            self::assertCount(1, $reader);
            $stage->publishNew(TargetPath::resolve($path), static function () use ($path, $stage): void {
                self::assertFileDoesNotExist($path);
                self::assertSame('pending', $stage->publicationState());
            });
            self::assertSame('committed', $stage->publicationState());
            self::assertSame(fileinode($temporary), fileinode($path));
            self::assertSame("a\0\xff", stream_get_contents($reader[0]));
            $stage->discard();
            $stage->discard();
            self::assertFalse(\is_resource($reader[0]));
            self::assertSame(['.', '..', 'new'], scandir($this->base));
            self::assertSame("a\0\xff", file_get_contents($path));
        } finally {
            umask($mask);
            $stage?->discard();
        }
    }

    #[Test]
    public function itFlushesEachBatchAndPublishesTheCompleteDocumentOnce(): void
    {
        $stage = StagedReplacement::create(AbsolutePath::fromString($this->base));
        $target = TargetPath::resolve($this->base . '/new');
        try {
            $stage->append([]);
            $stage->append(['prefix', "\0"]);
            self::assertSame("prefix\0", file_get_contents($this->temporary()));
            $stage->append(["\xff", '']);
            self::assertFileDoesNotExist($target->spelling);
            $stage->seal(['end']);
            $stage->publishNew($target, static function (): void {});
            self::assertSame("prefix\0\xffend", file_get_contents($target->spelling));
            $this->expectException(LogicException::class);
            $stage->append(['extra']);
        } finally {
            $stage->discard();
        }
    }

    #[Test]
    public function itInvalidatesTheStageEvenWhenTheProducerCatchesReentry(): void
    {
        $stage = StagedReplacement::create(AbsolutePath::fromString($this->base));
        $target = TargetPath::resolve($this->base . '/new');
        $chunks = static function () use ($stage): iterable {
            yield 'prefix';
            try {
                $stage->seal([]);
                self::fail('Recursive seal succeeded');
            } catch (LogicException) {
                yield 'suffix';
            }
        };
        try {
            foreach ([
                static fn() => $stage->append($chunks()),
                static fn() => $stage->append([]),
                static fn() => $stage->seal([]),
                static fn() => $stage->publishNew($target, static function (): void {}),
            ] as $attempt) {
                try {
                    $attempt();
                    self::fail('Recursive write or retry succeeded');
                } catch (LogicException) {
                    self::assertSame('pending', $stage->publicationState());
                }
            }
        } finally {
            $stage->discard();
        }
        self::assertSame(['.', '..'], scandir($this->base));
        $this->expectException(FileTargetFailure::class);
        $stage->append([]);
    }

    #[Test]
    public function itCannotReuseASealAfterProducerFailureOrDiscard(): void
    {
        $stage = StagedReplacement::create(AbsolutePath::fromString($this->base));
        $failure = new RuntimeException('producer');
        $chunks = static function () use ($failure): iterable {
            yield 'prefix';
            throw $failure;
        };
        try {
            $stage->seal($chunks());
            self::fail('Failed producer was accepted');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        try {
            $stage->seal([]);
            self::fail('Repeated seal was accepted');
        } catch (LogicException) {
            self::assertSame('pending', $stage->publicationState());
        }
        try {
            $stage->publishNew(TargetPath::resolve($this->base . '/new'), static function (): void {});
            self::fail('Unsealed publication succeeded');
        } catch (LogicException) {
            self::assertFileDoesNotExist($this->base . '/new');
        } finally {
            $stage->discard();
        }
        self::assertSame(['.', '..'], scandir($this->base));
        $this->expectException(FileTargetFailure::class);
        $stage->seal([]);
    }

    #[Test]
    public function itChecksLatchedCancellationEvenAfterTheProducerCaughtIt(): void
    {
        $stage = StagedReplacement::create(AbsolutePath::fromString($this->base));
        $target = TargetPath::resolve($this->base . '/new');
        $cancelled = new RuntimeException('cancelled');
        $checks = 0;
        $check = static function () use ($cancelled, &$checks): never {
            ++$checks;
            throw $cancelled;
        };
        $chunks = static function () use ($check): iterable {
            yield 'prefix';
            try {
                $check();
            } catch (RuntimeException) {
                yield 'suffix';
            }
        };
        try {
            $stage->append(['header']);
            $stage->seal($chunks());
            try {
                $stage->publishNew($target, $check);
                self::fail('Cancellation was ignored');
            } catch (RuntimeException $error) {
                self::assertSame($cancelled, $error);
            }
            self::assertSame(2, $checks);
            self::assertSame('pending', $stage->publicationState());
            self::assertFileDoesNotExist($target->spelling);
            $this->expectException(LogicException::class);
            $stage->publishNew($target, static function (): void {
                self::fail('Retry checked cancellation');
            });
        } finally {
            $stage->discard();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function mismatches(): iterable
    {
        foreach (['existing', 'appeared', 'alias', 'dangling', 'parent', 'outside', 'mode', 'length', 'sibling'] as $case) {
            yield $case => [$case];
        }
    }

    #[Test]
    #[DataProvider('mismatches')]
    public function itRejectsChangedOrIndirectNamesBeforeTheLastCancellationCheck(string $case): void
    {
        $stage = StagedReplacement::create(AbsolutePath::fromString($this->base));
        $stage->seal([]);
        $source = $this->temporary();
        $path = $this->base . '/final';
        $target = TargetPath::resolve($path);
        switch ($case) {
            case 'existing':
                file_put_contents($path, 'existing');
                $target = TargetPath::resolve($path);
                break;
            case 'appeared':
                file_put_contents($path, 'appeared');
                break;
            case 'alias':
                $target = TargetPath::resolve($this->base . '/./final');
                break;
            case 'dangling':
                symlink('other', $path);
                $target = TargetPath::resolve($path);
                break;
            case 'parent':
                rename($this->base, $this->base . '.moved');
                mkdir($this->base, 0700);
                link($this->base . '.moved/' . basename($source), $source);
                $target = TargetPath::resolve($path);
                break;
            case 'outside':
                mkdir($this->base . '.moved', 0700);
                $target = TargetPath::resolve($this->base . '.moved/final');
                break;
            case 'mode':
                chmod($source, 0644);
                break;
            case 'length':
                file_put_contents($source, 'extra');
                break;
            case 'sibling':
                unlink($source);
                file_put_contents($source, '');
                chmod($source, 0600);
                break;
        }
        try {
            $stage->publishNew($target, static function (): void {
                self::fail('Attempted to link after a mismatch');
            });
            self::fail('Published after a mismatch');
        } catch (FileTargetFailure) {
            self::assertSame('pending', $stage->publicationState());
            try {
                $stage->publishNew(TargetPath::resolve($this->base . '/retry'), static function (): void {
                    self::fail('Retry reached the last cancellation check');
                });
                self::fail('Mismatched destination allowed a retry');
            } catch (LogicException) {
                self::assertSame('pending', $stage->publicationState());
            }
        } finally {
            $stage->discard();
        }
        if ($case === 'existing' || $case === 'appeared') {
            self::assertSame($case, file_get_contents($path));
        } else {
            self::assertFileDoesNotExist($target->spelling);
        }
        if ($case === 'sibling' || $case === 'parent') {
            self::assertFileExists($source);
        }
    }

    private function temporary(): string
    {
        $entries = scandir($this->base);
        self::assertIsArray($entries);
        $names = array_values(array_filter($entries, TemporarySibling::ownsName(...)));
        self::assertCount(1, $names);

        return $this->base . '/' . $names[0];
    }

    #[Test]
    public function itLeavesOnlyTheTemporaryNameWhenKilledBeforeCommitAndBothNamesAfterLink(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires POSIX processes');
        }
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication {
    function link($source, $path) {
        $ok = \link($source, $path);
        \barrier('linked');
        return $ok;
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    function barrier($point) {
        if ($point === $GLOBALS['stop']) {
            fwrite($GLOBALS['b'], 'B');
            fread($GLOBALS['b'], 1);
            exit(12);
        }
    }
    $path = $argv[2] . '/final';
    foreach (['writing', 'sealed', 'linked'] as $stop) {
        [$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_timeout($a, 5);
        stream_set_timeout($b, 10);
        $pid = pcntl_fork();
        if ($pid < 0) {
            exit(10);
        }
        if ($pid === 0) {
            fclose($a);
            $stage = StagedReplacement::create(AbsolutePath::fromString($argv[2]));
            $stage->seal((static function () {
                yield 'a';
                barrier('writing');
                yield 'b';
            })());
            barrier('sealed');
            $stage->publishNew(TargetPath::resolve($path), static function () {});
            exit(11);
        }
        fclose($b);
        try {
            if (fread($a, 1) !== 'B') {
                throw new \RuntimeException('Barrier not reached');
            }
        } finally {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
            fclose($a);
        }
        clearstatcache();
        $names = glob($argv[2] . '/.qmx-*');
        $result[$stop] = [pcntl_wtermsig($status), count($names), file_exists($path) ? file_get_contents($path) : null, stat($names[0])['nlink']];
        unlink($names[0]);
    }
    echo json_encode($result);
}
PHP;
        $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->base]);
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        $result = json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([\SIGKILL, 1, null, 1], $result['writing']);
        self::assertSame([\SIGKILL, 1, null, 1], $result['sealed']);
        self::assertSame([\SIGKILL, 1, 'ab', 2], $result['linked']);
        self::assertSame('ab', file_get_contents($this->base . '/final'));
    }

    #[Test]
    public function itRejectsInheritedClaimsIncludingForkOnGeneratorExhaustionAndCallbackReturn(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires POSIX processes');
        }
        $script = <<<'PHP'
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\Publication\HeldLock;
use Qualimetrix\Core\FileTarget\Publication\HeldTarget;
use Qualimetrix\Core\FileTarget\Publication\NewName;
use Qualimetrix\Core\FileTarget\Publication\PreparedTarget;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\Path\AbsolutePath;
require $argv[1];
$base = $argv[2];
$held = HeldTarget::claim(TargetPath::resolve($base . '/held'));
$lock = HeldLock::acquire(TargetPath::resolve($base . '/lock'), 0.1);
$pending = HeldLock::pending();
$stage = StagedReplacement::create(AbsolutePath::fromString($base));
$stage->seal(['sealed']);
$fresh = StagedReplacement::create(AbsolutePath::fromString($base));
$fresh->append(['prefix']);
$target = TargetPath::resolve($base . '/late');
$inherited = PreparedTarget::prepare($target);
function forkAndWait() {
    $pid = pcntl_fork();
    if ($pid < 0) {
        exit(11);
    }
    if ($pid === 0) {
        return true;
    }
    $limit = hrtime(true) + 5000000000;
    while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
        if (hrtime(true) >= $limit) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
            exit(12);
        }
        usleep(1000);
    }
    if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
        exit(13);
    }
    return false;
}
if (forkAndWait()) {
    foreach ([
        fn() => $held->write('bad'),
        fn() => $held->append('bad'),
        fn() => $pending->acquireFor($target, 0.1),
        fn() => $fresh->append(['bad']),
        fn() => $fresh->seal(['bad']),
        fn() => $inherited->siblingIdentity(),
        fn() => $stage->publishNew($target, static function () {}),
    ] as $action) {
        try {
            $action();
            exit(14);
        } catch (FileTargetFailure) {}
    }
    $held->release();
    $lock->release();
    $stage->discard();
    $fresh->discard();
    $inherited->discard();
    $other = fopen($base . '/lock', 'r');
    exit(flock($other, LOCK_EX | LOCK_NB) ? 15 : 0);
}
$inherited->siblingIdentity();
$inherited->discard();
$owner = getmypid();
foreach (['resume', 'end', 'callback'] as $case) {
    $prepared = PreparedTarget::prepare(TargetPath::resolve($base . '/' . $case));
    try {
        $prepared->publishChunks((static function () use ($case) {
            yield 'a';
            if ($case === 'resume') {
                forkAndWait();
                yield 'b';
            }
            if ($case === 'end') {
                forkAndWait();
            }
        })(), null, NewName::Exclusive, static function () use ($case) {
            if ($case === 'callback') {
                forkAndWait();
            }
        });
    } catch (FileTargetFailure $e) {
        $prepared->discard();
        exit(getmypid() === $owner ? 16 : 0);
    }
    if (getmypid() !== $owner) {
        exit(17);
    }
    $prepared->discard();
}
$lock->release();
$stage->publishNew($target, static function () {});
$stage->discard();
$fresh->seal([]);
$fresh->discard();
$held->release();
PHP;
        $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->base]);
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame(['.', '..', 'callback', 'end', 'late', 'lock', 'resume'], scandir($this->base));
        self::assertSame('a', file_get_contents($this->base . '/callback'));
        self::assertSame('a', file_get_contents($this->base . '/end'));
        self::assertSame('ab', file_get_contents($this->base . '/resume'));
        self::assertSame('sealed', file_get_contents($this->base . '/late'));
    }

    #[Test]
    public function itSeparatesHandoffFailureDefiniteFailureUncertainCommitAndCleanupFailure(): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function fopen($path, $mode) {
        $stream = \fopen($mode === 're' && $GLOBALS['case'] === 'reader' ? $GLOBALS['other'] : $path, $mode);
        $GLOBALS[$mode] = $stream;
        return $stream;
    }
    function fclose($stream) {
        $writer = $stream === $GLOBALS['x+e'];
        $closed = \fclose($stream);
        return $writer && $GLOBALS['case'] === 'close' ? false : $closed;
    }
    function unlink($path) {
        ++$GLOBALS['unlinks'];
        return in_array($GLOBALS['case'], ['cleanup', 'combined'], true) ? false : \unlink($path);
    }
}
namespace Qualimetrix\Core\FileTarget\Publication {
    function fwrite($stream, $bytes) {
        if ($GLOBALS['case'] === 'partial' && ftell($stream) > 0) {
            return ftell($stream) === 1 ? \fwrite($stream, $bytes, 1) : 0;
        }
        return \fwrite($stream, $bytes);
    }
    function fflush($stream) {
        return ($GLOBALS['case'] !== 'flush' || ftell($stream) === 1) && \fflush($stream);
    }
    function link($source, $path) {
        ++$GLOBALS['links'];
        if ($GLOBALS['stage']->publicationState() !== 'attempting'
            || is_resource($GLOBALS['x+e']) || !is_resource($GLOBALS['re'])) {
            throw new \LogicException('Unverified handoff');
        }
        if (in_array($GLOBALS['case'], ['unsupported', 'combined'], true)) {
            return false;
        }
        if ($GLOBALS['case'] === 'race') {
            file_put_contents($path, 'competitor');
            return false;
        }
        $ok = \link($source, $path);
        if ($GLOBALS['case'] === 'unknown') {
            throw new \RuntimeException('unknown');
        }
        if ($GLOBALS['case'] === 'swap') {
            \rename($path, $path . '.saved');
            \symlink($path . '.saved', $path);
        }
        $GLOBALS['signal'] = true;
        return $ok;
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileTargetFailure;
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    $other = $argv[2] . '/other';
    file_put_contents($other, 'abc');
    chmod($other, 0600);
    foreach (['partial', 'flush', 'reader', 'close', 'unsupported', 'race', 'unknown', 'swap', 'cleanup', 'late', 'combined'] as $case) {
        $path = $argv[2] . '/' . $case;
        $links = $unlinks = 0;
        $signal = false;
        $failure = $cleanup = null;
        $stage = StagedReplacement::create(AbsolutePath::fromString($argv[2]));
        try {
            $stage->append(['a']);
            $stage->append(['bc']);
            $stage->seal([]);
            $stage->publishNew(TargetPath::resolve($path), static function () use (&$signal) {
                if ($signal) {
                    throw new \LogicException('Signal already latched');
                }
            });
        } catch (FileTargetFailure $e) {
            $failure = $e->kind->name;
            if ($case === 'partial' || $case === 'flush') {
                $failure = [$failure, $e->reason];
                try {
                    $stage->seal([]);
                    throw new \RuntimeException('Sealed after failed append');
                } catch (\LogicException) {}
            }
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $state = $stage->publicationState();
        $retry = static function () use ($stage, $argv) {
            $stage->publishNew(TargetPath::resolve($argv[2] . '/retry'), static function () {
                throw new \RuntimeException('Retry reached cancellation');
            });
            throw new \RuntimeException('Retry published');
        };
        try {
            $retry();
        } catch (\LogicException) {}
        try {
            $stage->discard();
        } catch (FileTargetFailure $e) {
            $cleanup = $e->kind->name;
        }
        $stage->discard();
        try {
            $retry();
        } catch (FileTargetFailure) {}
        if ($unlinks !== 1 || $stage->publicationState() !== $state) {
            throw new \LogicException('Repeated cleanup or changed outcome');
        }
        if (is_resource($GLOBALS['x+e']) || is_resource($GLOBALS['re'] ?? null)) {
            throw new \LogicException('Leaked descriptor');
        }
        $result[$case] = [$failure, $stage->publicationState(), $links, $cleanup, $signal];
    }
    echo json_encode($result);
}
PHP;
        $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->base]);
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        $results = json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([['PartialWrite', 'wrote 2 of 3 bytes'], 'pending', 0, null, false], $results['partial']);
        self::assertSame([['PartialWrite', 'wrote 3 of 3 bytes but flush failed'], 'pending', 0, null, false], $results['flush']);
        self::assertSame(['IdentityChanged', 'pending', 0, null, false], $results['reader']);
        self::assertSame(['PartialWrite', 'pending', 0, null, false], $results['close']);
        self::assertSame(['NoHardLinks', 'pending', 1, null, false], $results['unsupported']);
        self::assertSame(['Appeared', 'pending', 1, null, false], $results['race']);
        self::assertSame(['unknown', 'attempting', 1, null, false], $results['unknown']);
        self::assertSame(['IdentityChanged', 'committed', 1, null, true], $results['swap']);
        self::assertSame([null, 'committed', 1, 'Unopenable', true], $results['cleanup']);
        self::assertSame([null, 'committed', 1, null, true], $results['late']);
        self::assertSame('competitor', file_get_contents($this->base . '/race'));
        self::assertSame('abc', file_get_contents($this->base . '/unknown'));
        self::assertSame('abc', file_get_contents($this->base . '/swap.saved'));
        self::assertSame(['NoHardLinks', 'pending', 1, 'Unopenable', false], $results['combined']);
        self::assertFileDoesNotExist($this->base . '/combined');
        self::assertFileDoesNotExist($this->base . '/retry');
        $entries = scandir($this->base);
        self::assertIsArray($entries);
        $temporaries = array_filter($entries, TemporarySibling::ownsName(...));
        self::assertCount(2, $temporaries);
        $inodes = array_map(fn(string $name) => fileinode($this->base . '/' . $name), $temporaries);
        self::assertContains(fileinode($this->base . '/cleanup'), $inodes);
    }
}
