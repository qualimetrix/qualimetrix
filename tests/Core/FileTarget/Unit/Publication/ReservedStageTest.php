<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\FileTarget\Unit\Publication;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\Publication\FileReplacement;
use Qualimetrix\Core\FileTarget\Publication\ReplacementDestination;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\FileTarget\SiblingCreation;
use Qualimetrix\Core\FileTarget\TemporarySibling;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Subprocess\ChildProcess;
use RuntimeException;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(StagedReplacement::class)]
#[CoversClass(SiblingCreation::class)]
#[CoversClass(TemporarySibling::class)]
#[CoversClass(FileReplacement::class)]
#[CoversClass(ReplacementDestination::class)]
final class ReservedStageTest extends TestCase
{
    private const string LEAF = '.qmx-012345abcdef';
    private string $base;
    private string $source;
    private AbsolutePath $directory;
    private FileIdentity $parent;

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires native effective uid');
        }
        $this->base = realpath(sys_get_temp_dir()) . '/qmx-reserved-' . bin2hex(random_bytes(6));
        mkdir($this->base, 0700);
        chmod($this->base, 0700);
        $this->directory = AbsolutePath::fromString($this->base);
        $this->source = $this->base . '/' . self::LEAF;
        $stat = lstat($this->base);
        self::assertIsArray($stat);
        $this->parent = FileIdentity::fromStat($stat);
    }

    protected function tearDown(): void
    {
        if (!isset($this->base)) {
            return;
        }
        foreach ([$this->base, $this->base . '.moved'] as $directory) {
            if (is_link($directory)) {
                unlink($directory);
            } elseif (is_dir($directory)) {
                $entries = scandir($directory);
                self::assertIsArray($entries);
                foreach (array_diff($entries, ['.', '..']) as $entry) {
                    unlink($directory . '/' . $entry);
                }
                rmdir($directory);
            }
        }
    }

    private function create(): StagedReplacement
    {
        return StagedReplacement::createReserved($this->directory, $this->parent, self::LEAF);
    }

    private static function refuses(callable $action): void
    {
        try {
            $action();
            self::fail('Accepted an invalid reservation operation');
        } catch (FileTargetFailure $failure) {
            self::assertNotSame('', $failure->reason);
        }
    }

    #[Test]
    public function itHoldsOnePrivateInodeAndRemovesOnlyTheSourceAfterCommit(): void
    {
        $mask = umask(0);
        try {
            $stage = $this->create();
            self::assertSame(0, umask());
        } finally {
            umask($mask);
        }
        $id = $stage->identity();
        self::assertSame(0100600, fileperms($this->source));
        self::assertSame(posix_geteuid(), fileowner($this->source));
        self::assertSame($this->parent->device, $id->device);
        self::assertSame(fileinode($this->source), $id->inode);
        self::assertTrue($id->isRegularFile());
        self::assertSame(0, filesize($this->source));
        $stage->seal(['abc', 'def']);
        self::assertTrue($id->sameAs($stage->identity()));
        $target = TargetPath::resolve($this->base . '/published');
        $stage->publishNew($target, static function (): void {});
        self::assertSame('committed', $stage->publicationState());
        self::refuses($stage->identity(...));
        $stage->discard();
        $stage->discard();
        $stage->abandon();
        self::refuses($stage->identity(...));
        self::assertFileDoesNotExist($this->source);
        self::assertSame($id->inode, fileinode($target->spelling));
        self::assertSame('abcdef', file_get_contents($target->spelling));
    }

    #[Test]
    public function itRequiresExactVacancyAndTheOriginalPhysicalParentBeforeOpening(): void
    {
        foreach (['', '../' . self::LEAF, './' . self::LEAF, self::LEAF . "\n", strtoupper(self::LEAF), '.qmx-123', self::LEAF . '0'] as $leaf) {
            self::refuses(fn() => StagedReplacement::createReserved($this->directory, $this->parent, $leaf));
        }
        $mask = umask(0200);
        try {
            self::refuses($this->create(...));
            self::assertSame(0200, umask());
        } finally {
            umask($mask);
        }
        chmod($this->base, 0750);
        self::refuses($this->create(...));
        chmod($this->base, 0700);
        self::assertSame(['.', '..'], scandir($this->base));
        symlink('dangling', $this->source);
        self::refuses($this->create(...));
        self::assertSame('dangling', readlink($this->source));
        unlink($this->source);
        file_put_contents($this->source, 'occupied');
        self::refuses($this->create(...));
        self::assertSame('occupied', file_get_contents($this->source));
        rename($this->base, $this->base . '.moved');
        unlink($this->base . '.moved/' . self::LEAF);
        symlink($this->base . '.moved', $this->base);
        self::refuses($this->create(...));
        unlink($this->base);
        mkdir($this->base, 0700);
        self::refuses($this->create(...));
        self::assertSame(['.', '..'], scandir($this->base));
        self::assertSame(['.', '..'], scandir($this->base . '.moved'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function substitutions(): iterable
    {
        foreach (['file', 'parent', 'permissions', 'mode', 'extra-link', 'case'] as $case) {
            yield $case . ' before seal' => [$case, false];
            yield $case . ' after seal' => [$case, true];
        }
    }

    #[Test]
    #[DataProvider('substitutions')]
    public function itPreservesAmbiguousObjectsAndRefusesMutation(string $case, bool $sealed): void
    {
        $stage = $this->create();
        if ($sealed) {
            $stage->seal([]);
        }
        $target = TargetPath::resolve($this->base . '/target');
        $preserved = $this->source;
        switch ($case) {
            case 'file':
                unlink($this->source);
                touch($this->source);
                chmod($this->source, 0600);
                break;
            case 'parent':
                rename($this->base, $this->base . '.moved');
                mkdir($this->base, 0700);
                rename($this->base . '.moved/' . self::LEAF, $this->source);
                break;
            case 'permissions':
                chmod($this->base, 0755);
                break;
            case 'mode':
                chmod($this->source, 0644);
                break;
            case 'extra-link':
                link($this->source, $this->base . '/alias');
                break;
            case 'case':
                $preserved = $this->base . '/' . strtoupper(self::LEAF);
                rename($this->source, $preserved);
                break;
        }
        self::refuses($stage->identity(...));
        if ($sealed) {
            self::refuses(static fn() => $stage->publishNew($target, static function (): void {}));
        } else {
            self::refuses(static fn() => $stage->seal((static function (): iterable {
                yield self::fail('Started producer with invalid binding');
            })()));
        }
        self::refuses($stage->discard(...));
        $stage->discard();
        unset($stage);
        self::assertFileExists($preserved);
        self::assertFileDoesNotExist($target->spelling);
    }

    #[Test]
    public function itAbandonsOnceEvenWhenTheExceptionRetainsTheOwnerBeyondFinally(): void
    {
        $stage = $this->create();
        $failure = null;
        try {
            $stage->seal((static function () use ($stage): iterable {
                yield 'prefix';
                throw new RuntimeException($stage->publicationState());
            })());
            self::fail('Producer failure lost');
        } catch (RuntimeException $error) {
            $failure = $error;
        } finally {
            $stage->abandon();
        }
        self::assertSame('pending', $failure->getMessage());
        $stage->abandon();
        $stage->discard();
        self::refuses($stage->identity(...));
        self::refuses(static fn() => $stage->seal([]));
        unset($stage, $failure, $error);
        gc_collect_cycles();
        self::assertSame('prefix', file_get_contents($this->source));
    }

    #[Test]
    public function itNeverUnlinksImplicitlyAndNeverOverwritesAnAppearingDestination(): void
    {
        $stage = $this->create();
        unset($stage);
        self::assertFileExists($this->source);
        unlink($this->source);
        $stage = $this->create();
        $stage->seal(['payload']);
        $target = TargetPath::resolve($this->base . '/target');
        self::refuses(static fn() => $stage->publishNew($target, static function () use ($target): void {
            file_put_contents($target->spelling, 'competitor');
        }));
        self::assertSame('pending', $stage->publicationState());
        $stage->abandon();
        $stage->discard();
        self::refuses(static fn() => $stage->publishNew($target, static function (): void {}));
        unset($stage);
        self::assertSame('competitor', file_get_contents($target->spelling));
        self::assertSame('payload', file_get_contents($this->source));
    }

    #[Test]
    public function itCanDiscardAfterCancellationWithoutRetryingTheLink(): void
    {
        $stage = $this->create();
        $stage->seal(['payload']);
        $target = TargetPath::resolve($this->base . '/target');
        $cancelled = new RuntimeException('cancel');
        try {
            $stage->publishNew($target, static fn() => throw $cancelled);
            self::fail('Ignored cancellation');
        } catch (RuntimeException $error) {
            self::assertSame($cancelled, $error);
        }
        try {
            $stage->publishNew($target, static function (): void {});
            self::fail('Allowed a second attempt');
        } catch (LogicException) {
            self::assertSame('pending', $stage->publicationState());
        }
        $stage->discard();
        self::assertSame(['.', '..'], scandir($this->base));
    }

    /** @param list<string> $options */
    private function runChild(string $script, array $options = []): string
    {
        $run = ChildProcess::run([\PHP_BINARY, ...$options, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->base, self::LEAF]);
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame('', $run['stderr']);

        return $run['stdout'];
    }

    #[Test]
    public function itChecksCloseOnlyReleaseWithoutReclaimingAReservedName(): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function fclose($handle) {
        global $stage, $fault, $calls, $source, $closeError;
        if (!isset($fault) || stream_get_meta_data($handle)['uri'] !== $source) {
            return \fclose($handle);
        }
        if (++$calls !== 1) {
            throw new \LogicException('Retried close');
        }
        $stage->discard();
        $stage->abandon();
        $ok = \fclose($handle);
        return match ($fault) {
            'false' => false,
            'warning' => trigger_error('reserved close warning', E_USER_WARNING),
            'throw' => throw $closeError,
            default => $ok,
        };
    }
    function unlink($path) {
        throw new \LogicException('Unexpected removal');
    }
}
namespace Qualimetrix\Core\FileTarget\Publication {
    function rename($source, $target) {
        return match ($GLOBALS['action']) {
            'failed' => false,
            'interrupted' => throw $GLOBALS['renameError'],
            default => \rename($source, $target),
        };
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileIdentity;
    use Qualimetrix\Core\FileTarget\FileTargetFailure;
    use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    $base = $argv[2];
    $source = "$base/$argv[3]";
    $target = "$base/ledger";
    $closeError = new RuntimeException('close');
    $renameError = new RuntimeException('rename');
    foreach (['writer', 'reader', 'committed', 'failed', 'interrupted'] as $action) {
        foreach (['false', 'warning', 'throw', 'ok'] as $case) {
            file_put_contents($target, 'old');
            chmod($target, 0600);
            $stage = StagedReplacement::createReserved(AbsolutePath::fromString($base), FileIdentity::fromStat(stat($base)), $argv[3]);
            if ($action !== 'writer') {
                $stage->seal(['new']);
            }
            $abandon = $action === 'writer' || $action === 'reader';
            if (!$abandon) {
                try {
                    $stage->replaceExisting(TargetPath::resolve($target), static function () {});
                    if ($action !== 'committed') {
                        throw new LogicException('Missing rename error');
                    }
                    file_put_contents($source, 'reused');
                } catch (RuntimeException $error) {
                    if ($action === 'interrupted' ? $error !== $renameError : ($action !== 'failed' || !$error instanceof FileTargetFailure)) {
                        throw $error;
                    }
                }
            }
            $expected = match ($action) {
                'committed' => 'committed',
                'interrupted' => 'attempting',
                default => 'pending',
            };
            $fault = $case;
            $calls = 0;
            set_error_handler(static fn() => throw new LogicException('Leaked warning'));
            try {
                $abandon ? $stage->abandon() : $stage->discard();
                if ($case !== 'ok') {
                    throw new LogicException("Missed $action close $case");
                }
            } catch (FileTargetFailure $error) {
                if (!in_array($case, ['false', 'warning'], true) || $error->kind !== FileTargetFailureKind::Unopenable
                    || $error->reason !== 'cannot close reserved file' || $error->spelling !== $source
                    || ($case === 'warning' && $error->detail !== 'reserved close warning')) {
                    throw $error;
                }
            } catch (RuntimeException $error) {
                if ($case !== 'throw' || $error !== $closeError) {
                    throw $error;
                }
            } finally {
                restore_error_handler();
            }
            $stage->abandon();
            $stage->discard();
            if ($calls !== 1 || $stage->publicationState() !== $expected
                || file_get_contents($target) !== ($action === 'committed' ? 'new' : 'old')
                || file_get_contents($source) !== match ($action) { 'committed' => 'reused', 'writer' => '', default => 'new' }) {
                throw new LogicException("Wrong disposition: $action/$case");
            }
            unset($stage, $fault);
            unlink($source);
            unlink($target);
        }
    }
    echo 'checked';
}
PHP;
        self::assertSame('checked', $this->runChild($script));
    }

    #[Test]
    public function itChecksDiscardCloseOnceAndPreservesAnEarlierRemovalFailure(): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function fclose($handle) {
        $info = stream_get_meta_data($handle);
        $ok = \fclose($handle);
        if (!isset($GLOBALS['fault']) || $info['uri'] !== $GLOBALS['source']) {
            return $ok;
        }
        ++$GLOBALS['closes'];
        if (str_starts_with($info['mode'], 'r') !== $GLOBALS['sealed']) {
            throw new \LogicException('Wrong handle');
        }
        return match ($GLOBALS['fault']) {
            'false' => false,
            'warning' => trigger_error('close warning', E_USER_WARNING),
            'throw' => throw new \RuntimeException('close exception'),
        };
    }
    function unlink($path) {
        if ($GLOBALS['removal'] === 'warning') {
            trigger_error('unlink warning', E_USER_WARNING);
        }
        return $GLOBALS['removal'] !== 'false' && \unlink($path);
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileIdentity;
    use Qualimetrix\Core\FileTarget\FileTargetFailure;
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    $base = $argv[2];
    $source = "$base/$argv[3]";
    foreach ([false, true] as $sealed) {
        foreach (['success', 'false', 'warning', 'substitution'] as $removal) {
            foreach (['false', 'warning', 'throw'] as $case) {
                $stage = StagedReplacement::createReserved(AbsolutePath::fromString($base), FileIdentity::fromStat(stat($base)), $argv[3]);
                if ($sealed) {
                    $stage->seal(['sealed']);
                }
                if ($removal === 'substitution') {
                    rename($source, "$base/original");
                    file_put_contents($source, 'replacement');
                    chmod($source, 0600);
                }
                $closes = 0;
                $fault = $case;
                try {
                    $stage->discard();
                    throw new \LogicException('Ignored close failure');
                } catch (\RuntimeException $error) {
                    $reason = $error instanceof FileTargetFailure ? $error->reason : $error->getMessage();
                    $expected = match ($removal) {
                        'substitution' => 'reserved file changed',
                        'false', 'warning' => 'cannot remove reserved file',
                        'success' => $case === 'throw' ? 'close exception' : 'cannot close reserved file',
                    };
                    if ($reason !== $expected) {
                        throw $error;
                    }
                }
                $stage->discard();
                unset($stage, $fault);
                clearstatcache(true);
                $retained = in_array($removal, ['false', 'substitution'], true);
                if ($closes !== 1 || file_exists($source) !== $retained) {
                    throw new \LogicException('Unexpected cleanup');
                }
                if ($removal === 'substitution') {
                    if (file_get_contents($source) !== 'replacement') {
                        throw new \LogicException('Replacement changed');
                    }
                    unlink("$base/original");
                }
                if ($retained) {
                    unlink($source);
                }
            }
        }
    }
    echo 'checked';
}
PHP;
        self::assertSame('checked', $this->runChild($script));
    }

    #[Test]
    public function itChecksBothLinkedNamesAfterEnumerationBeforeRemovingTheStage(): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function closedir($handle) {
        \closedir($handle);
        if (isset($GLOBALS['replace']) && ++$GLOBALS['scans'] === 2) {
            $GLOBALS['replace']();
        }
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileIdentity;
    use Qualimetrix\Core\FileTarget\FileTargetFailure;
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    $base = $argv[2];
    $source = "$base/$argv[3]";
    $target = "$base/record";
    foreach ([$source, $target] as $path) {
        $stage = StagedReplacement::createReserved(AbsolutePath::fromString($base), FileIdentity::fromStat(stat($base)), $argv[3]);
        $stage->seal(['sealed']);
        $inode = $stage->identity()->inode;
        $stage->publishNew(TargetPath::resolve($target), static function () {});
        $scans = 0;
        $replace = static function () use ($path, $base) {
            rename($path, "$base/moved");
            file_put_contents($path, 'decoy!');
            chmod($path, 0600);
        };
        try {
            $stage->discard();
            throw new \LogicException('Unverified removal');
        } catch (FileTargetFailure) {
            clearstatcache(true);
            if ($scans !== 2 || file_get_contents($path) !== 'decoy!' || fileinode("$base/moved") !== $inode
                || fileinode($path === $source ? $target : $source) !== $inode) {
                throw new \LogicException('Lost a file or missed the substitution');
            }
        } finally {
            unset($replace);
        }
        unlink($source);
        unlink($target);
        unlink("$base/moved");
    }
    echo 'preserved';
}
PHP;
        self::assertSame('preserved', $this->runChild($script));
    }

    #[Test]
    public function itPreservesTheReservationIfTheParentChangesDuringEnumeration(): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function closedir($handle) {
        \closedir($handle);
        if (isset($GLOBALS['change'])) {
            $GLOBALS['changed'] = chmod($GLOBALS['change'], 0755);
            unset($GLOBALS['change']);
        }
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileIdentity;
    use Qualimetrix\Core\FileTarget\FileTargetFailure;
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    $dir = AbsolutePath::fromString($argv[2]);
    $stage = StagedReplacement::createReserved($dir, FileIdentity::fromStat(stat($argv[2])), $argv[3]);
    foreach ([$stage->identity(...), $stage->discard(...)] as $action) {
        $changed = false;
        $change = $argv[2];
        try {
            $action();
            throw new \LogicException('Accepted a non-private parent');
        } catch (FileTargetFailure $failure) {
            if (!$changed || !file_exists($argv[2] . '/' . $argv[3])) {
                throw new \LogicException('Missing change or lost source');
            }
        } finally {
            chmod($argv[2], 0700);
        }
    }
    echo 'preserved';
}
PHP;
        self::assertSame('preserved', $this->runChild($script));
        self::assertFileExists($this->source);
    }

    #[Test]
    public function itRefusesBeforeResolutionCanCreateAnOwnerProbe(): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function fopen($path, $mode) {
        throw new \LogicException('Attempted an owner probe');
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileIdentity;
    use Qualimetrix\Core\FileTarget\FileTargetFailure;
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    try {
        StagedReplacement::createReserved(AbsolutePath::fromString($argv[2]), FileIdentity::fromStat(stat($argv[2])), $argv[3]);
    } catch (FileTargetFailure $failure) {
        echo $failure->kind->name;
    }
}
PHP;
        self::assertSame('OwnerUnknown', $this->runChild($script, ['-d', 'disable_functions=posix_geteuid']));
        self::assertSame(['.', '..'], scandir($this->base));
    }

    #[Test]
    public function itClosesOnOpeningAndCleanupFaultsWithoutRetryOrDelayedRemoval(): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function fopen($path, $mode) {
        global $case, $attempts, $writer, $reader;
        if ($mode === 're') {
            $reader = \fopen($path, $mode);
            if ($case === 'reader') {
                trigger_error('reader warning', E_USER_WARNING);
            }
            return $reader;
        }
        ++$attempts;
        if ($case === 'collision') {
            file_put_contents($path, 'rival');
            return false;
        }
        $writer = \fopen($path, $mode);
        if ($case === 'warning') {
            trigger_error('ambiguous open', E_USER_WARNING);
        }
        if ($case === 'parent') {
            chmod(dirname($path), 0755);
        }
        if ($case === 'symlink') {
            rename($path, $path . '.saved');
            symlink($path . '.saved', $path);
        }
        return $writer;
    }
    function fstat($handle) {
        global $case;
        $stat = \fstat($handle);
        if (in_array($case, ['uid', 'size', 'dev', 'mode', 'nlink', 'ino'], true)) {
            ++$stat[$case];
        } elseif ($case === 'stat-warning') {
            trigger_error('unreliable descriptor', E_USER_WARNING);
        } elseif ($case === 'throw') {
            throw new \RuntimeException('interrupt');
        }
        return $stat;
    }
    function unlink($path) {
        ++$GLOBALS['unlinks'];
        $GLOBALS['stage']->discard();
        return false;
    }
}
namespace Qualimetrix\Core\FileTarget\Publication {
    function link($source, $target) {
        \link($source, $target);
        throw new \RuntimeException('interrupt');
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileIdentity;
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    $dir = AbsolutePath::fromString($argv[2]);
    $parent = FileIdentity::fromStat(stat($argv[2]));
    $source = $argv[2] . '/' . $argv[3];
    foreach (['collision', 'warning', 'reader', 'parent', 'symlink', 'uid', 'size', 'dev', 'mode', 'nlink', 'ino',
        'stat-warning', 'throw', 'discard', 'uncertain'] as $case) {
        $attempts = $unlinks = 0;
        $writer = $reader = $stage = null;
        try {
            $stage = StagedReplacement::createReserved($dir, $parent, $argv[3]);
            if ($case === 'discard') {
                $stage->discard();
            } elseif ($case === 'reader' || $case === 'uncertain') {
                $stage->seal(['sealed']);
                $stage->publishNew(TargetPath::resolve($argv[2] . '/final'), static function () {});
            }
            throw new \LogicException('Accepted ' . $case);
        } catch (\RuntimeException $error) {
            if ($case === 'uncertain' && $stage->publicationState() !== 'attempting') {
                throw new \LogicException('Lost the ambiguous commit');
            }
            $stage?->abandon();
            $stage?->discard();
        }
        unset($stage, $error);
        gc_collect_cycles();
        if (is_resource($writer) || is_resource($reader) || $attempts !== 1 || $unlinks !== (int) ($case === 'discard')
            || !file_exists($source) || ($case === 'collision' && file_get_contents($source) !== 'rival')) {
            throw new \LogicException('Unsafe release: ' . $case);
        }
        chmod($argv[2], 0700);
        unlink($source);
    }
    echo file_get_contents($argv[2] . '/final');
}
PHP;
        self::assertSame('sealed', $this->runChild($script, ['-d', 'zend.exception_ignore_args=0']));
        self::assertFileExists($this->source . '.saved');
    }

    #[Test]
    public function itAbandonsOnlyTheInheritedCopyEvenWhenItsCloseReturnsFalse(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('Requires fork');
        }
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function fclose($handle) {
        $path = stream_get_meta_data($handle)['uri'];
        $ok = \fclose($handle);
        if (isset($GLOBALS['childCloses']) && $path === $GLOBALS['source'] && $ok) {
            ++$GLOBALS['childCloses'];
            return false;
        }
        return $ok;
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileIdentity;
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    $source = "$argv[2]/$argv[3]";
    $stage = StagedReplacement::createReserved(AbsolutePath::fromString($argv[2]), FileIdentity::fromStat(stat($argv[2])), $argv[3]);
    $stage->seal(['parent']);
    $pid = pcntl_fork();
    if ($pid === 0) {
        $childCloses = 0;
        $stage->abandon();
        $stage->discard();
        exit($childCloses === 1 ? 0 : 11);
    }
    if ($pid < 0 || pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
        throw new LogicException('Inherited close affected the owner');
    }
    $target = TargetPath::resolve("$argv[2]/published");
    $stage->publishNew($target, static function () {});
    $stage->discard();
    echo file_get_contents($target->spelling);
}
PHP;
        self::assertSame('parent', $this->runChild($script));
        self::assertFileDoesNotExist($this->source);
    }

    #[Test]
    public function itAllowsOnlyOneExclusiveCreatorAndDeniesAnInheritedReservation(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('Requires fork');
        }
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function fopen($path, $mode) {
        global $socket;
        if ($mode === 'x+e' && $socket !== null) {
            // Both processes already judged the same literal absence.
            fwrite($socket, 'X');
            if (fread($socket, 1) !== 'X') {
                throw new \LogicException('Rival did not reach exclusive open');
            }
        }
        return \fopen($path, $mode);
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileIdentity;
    use Qualimetrix\Core\FileTarget\FileTargetFailure;
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    $dir = AbsolutePath::fromString($argv[2]);
    $parent = FileIdentity::fromStat(stat($argv[2]));
    $held = StagedReplacement::createReserved($dir, $parent, '.qmx-ffffffffffff');
    $id = $held->identity();
    [$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $pid = pcntl_fork();
    if ($pid < 0) {
        exit(10);
    }
    if ($pid === 0) {
        foreach ([$held->identity(...), fn() => $held->seal(['wrong'])] as $action) {
            try {
                $action();
                exit(11);
            } catch (FileTargetFailure) {}
        }
        $held->discard();
        $held->discard();
        fclose($a);
        $socket = $b;
    } else {
        fclose($b);
        $socket = $a;
    }
    stream_set_timeout($socket, 5);
    try {
        $stage = StagedReplacement::createReserved($dir, $parent, $argv[3]);
        $stage->seal(['winner']);
        $stage->abandon();
        $won = true;
    } catch (FileTargetFailure) {
        $won = false;
    }
    fclose($socket);
    if ($pid === 0) {
        exit((int) $won);
    }
    if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) + (int) $won !== 1
        || !$id->sameAs($held->identity())) {
        exit(12);
    }
    $held->discard();
    echo file_get_contents($argv[2] . '/' . $argv[3]);
}
PHP;
        self::assertSame('winner', $this->runChild($script));
        self::assertSame(['.', '..', self::LEAF], scandir($this->base));
    }
}
