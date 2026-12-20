<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\FileTarget\Unit\Publication;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Core\FileTarget\PrivateGroup\PrivateGroupMembership;
use Qualimetrix\Core\FileTarget\Publication\FileReplacement;
use Qualimetrix\Core\FileTarget\Publication\HeldLock;
use Qualimetrix\Core\FileTarget\Publication\HeldTarget;
use Qualimetrix\Core\FileTarget\Publication\NewName;
use Qualimetrix\Core\FileTarget\Publication\PreparedTarget;
use Qualimetrix\Core\FileTarget\Publication\ReplacementDestination;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\FileTarget\TemporarySibling;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Subprocess\ChildProcess;
use RuntimeException;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(FileReplacement::class)]
#[CoversClass(PreparedTarget::class)]
#[CoversClass(ReplacementDestination::class)]
final class FileReplacementTest extends TestCase
{
    #[Test]
    public function itRefusesChangedExposureEvenWhenAllIdentitiesStillMatch(): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-replace-' . bin2hex(random_bytes(6));
        mkdir($base, 0700);
        $path = $base . '/report';
        file_put_contents($path, 'old');
        $membership = new class implements PrivateGroupMembership {
            public function isPrivatePrimaryGroup(int $effectiveUid, int $groupId): bool
            {
                return false;
            }
        };
        $target = TargetPath::resolve($path, $membership);
        $prepared = PreparedTarget::prepare($target);
        try {
            $prepared->publish('new', null, NewName::Exclusive, static function () use ($base, $path, $membership, $target): void {
                chmod($base, 0770);
                $changed = TargetPath::resolve($path, $membership);
                self::assertTrue($target->sameAs($changed));
                self::assertNotEquals($target->exposure, $changed->exposure);
            });
            self::fail('A new exposure passed revalidation');
        } catch (FileTargetFailure $error) {
            self::assertSame(FileTargetFailureKind::IdentityChanged, $error->kind);
            self::assertSame('pending', $prepared->publicationState());
            self::assertSame('old', file_get_contents($path));
        } finally {
            $prepared->discard();
            unlink($path);
            rmdir($base);
        }
    }

    #[Test]
    public function itStopsBeforeModeLookupWhenMembershipReleasesTheSibling(): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-replace-' . bin2hex(random_bytes(6));
        mkdir($base, 0700);
        chmod($base, 0770);
        $path = $base . '/report';
        file_put_contents($path, 'old');
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication {
    function lstat($path) {
        ++$GLOBALS['modeLookups'];
        return \lstat($path);
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileTargetFailure;
    use Qualimetrix\Core\FileTarget\PrivateGroup\PrivateGroupMembership;
    use Qualimetrix\Core\FileTarget\Publication\NewName;
    use Qualimetrix\Core\FileTarget\Publication\PreparedTarget;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    require $argv[1];
    $membership = new class implements PrivateGroupMembership {
        public ?PreparedTarget $release = null;
        public int $calls = 0;
        public function isPrivatePrimaryGroup(int $effectiveUid, int $groupId): bool {
            if ($this->release !== null) {
                ++$this->calls;
                $this->release->discard();
                $this->release = null;
            }
            return true;
        }
    };
    $prepared = PreparedTarget::prepare(TargetPath::resolve($argv[2], $membership));
    $membership->release = $prepared;
    $modeLookups = 0;
    try {
        $prepared->publish('new', null, NewName::Exclusive);
    } catch (FileTargetFailure $error) {
        echo json_encode([$error->kind->name, $prepared->publicationState(), $membership->calls, $modeLookups]);
    } finally {
        $prepared->discard();
    }
}
PHP;
        try {
            $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $path]);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            self::assertSame(['IdentityChanged', 'pending', 1, 0], json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR));
            self::assertSame('old', file_get_contents($path));
            self::assertSame(['.', '..', 'report'], scandir($base));
        } finally {
            unlink($path);
            rmdir($base);
        }
    }

    #[Test]
    #[DataProvider('cleanupFailures')]
    public function itRetainsTheWriteFailureWhenImmediateReplacementCannotRemoveItsSibling(string $operation, string $kind, int $attempts): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-replace-' . bin2hex(random_bytes(6));
        mkdir($base, 0700);
        $path = $base . '/report';
        file_put_contents($path, 'old');
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function lstat($path) {
        if (isset($GLOBALS['writer']) && $GLOBALS['operation'] === 'inspection' && str_starts_with(basename($path), '.qmx-')) {
            trigger_error('inspection refused', E_USER_WARNING);
            return false;
        }
        return \lstat($path);
    }
    function unlink($path) {
        ++$GLOBALS['unlinks'];
        trigger_error('unlink refused', E_USER_WARNING);
        return false;
    }
}
namespace Qualimetrix\Core\FileTarget\Publication {
    function fflush($stream) {
        $GLOBALS['writer'] = $stream;
        trigger_error('flush refused', E_USER_WARNING);
        return false;
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileTargetFailure;
    use Qualimetrix\Core\FileTarget\Publication\FileReplacement;
    use Qualimetrix\Core\FileTarget\Publication\NewName;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    require $argv[1];
    $unlinks = 0;
    $operation = $argv[3];
    try {
        FileReplacement::replace(TargetPath::resolve($argv[2]), 'new', null, NewName::Exclusive);
    } catch (FileTargetFailure $cleanup) {
        $primary = $cleanup->getPrevious();
        if (!$primary instanceof FileTargetFailure) {
            throw $cleanup;
        }
        echo json_encode([$primary->kind->name, $primary->detail, $cleanup->kind->name, $cleanup->detail, $unlinks, is_resource($writer)]);
    }
}
PHP;
        try {
            $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $path, $operation]);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            self::assertSame(
                ['PartialWrite', 'flush refused', $kind, $operation . ' refused', $attempts, false],
                json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR),
            );
            self::assertSame('old', file_get_contents($path));
            $entries = scandir($base);
            self::assertIsArray($entries);
            self::assertCount(1, array_filter($entries, TemporarySibling::ownsName(...)));
        } finally {
            $entries = scandir($base);
            self::assertIsArray($entries);
            foreach (array_diff($entries, ['.', '..']) as $entry) {
                unlink($base . '/' . $entry);
            }
            rmdir($base);
        }
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function cleanupFailures(): iterable
    {
        yield 'unlink' => ['unlink', 'Unopenable', 1];
        yield 'inspection' => ['inspection', 'IdentityChanged', 0];
    }

    #[Test]
    public function itDoesNotChmodAReferentSubstitutedAtProducerExhaustion(): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-replace-' . bin2hex(random_bytes(6));
        mkdir($base, 0700);
        $other = $base . '/other';
        file_put_contents($other, 'unchanged');
        chmod($other, 0640);
        $prepared = PreparedTarget::prepare(TargetPath::resolve($base . '/new'));
        $source = $prepared->siblingPath();
        $chunks = static function () use ($other, $source): iterable {
            yield 'new data';
            rename($source, $source . '.moved');
            symlink($other, $source);
        };
        try {
            try {
                $prepared->publishChunks($chunks(), 0600, NewName::Exclusive);
                self::fail('Substituted source was published');
            } catch (FileTargetFailure $failure) {
                self::assertSame(FileTargetFailureKind::IdentityChanged, $failure->kind);
                self::assertSame($base . '/new', $failure->spelling);
            }
            $prepared->discard();
            self::assertSame($other, readlink($source));
            self::assertSame(0640, fileperms($other) & 07777);
            self::assertSame('unchanged', file_get_contents($other));
            self::assertFileDoesNotExist($base . '/new');
        } finally {
            $prepared->discard();
            foreach ([$source, $source . '.moved', $other, $base . '/new'] as $name) {
                if (is_link($name) || is_file($name)) {
                    unlink($name);
                }
            }
            rmdir($base);
        }
    }

    #[Test]
    public function itReplacesOnlyTheTrustedReferentOnceAfterTheGeneratorFinishes(): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-replace-' . bin2hex(random_bytes(6));
        mkdir($base, 0700);
        $path = $base . '/report';
        file_put_contents($path, 'old');
        chmod($path, 0640);
        link($path, $base . '/hard');
        symlink('report', $base . '/alias');
        $prepared = PreparedTarget::prepare(TargetPath::resolve($base . '/alias'));
        try {
            $chunks = static function () use ($prepared, $path): iterable {
                yield 9 => "\0";
                try {
                    $prepared->publish('recursive', null, NewName::Exclusive);
                    self::fail('Recursive publication succeeded');
                } catch (LogicException) {
                    self::assertSame('pending', $prepared->publicationState());
                }
                yield 9 => '';
                yield 'key' => "\xff";
                self::assertSame('old', file_get_contents($path));
            };
            $calls = 0;
            $prepared->publishChunks($chunks(), null, NewName::Exclusive, static function () use (&$calls, $prepared): void {
                ++$calls;
                self::assertSame(0640, fileperms($prepared->siblingPath()) & 07777);
            });
            self::assertSame(1, $calls);
            self::assertSame('committed', $prepared->publicationState());
            self::assertSame('report', readlink($base . '/alias'));
            self::assertSame("\0\xff", file_get_contents($path));
            self::assertSame('old', file_get_contents($base . '/hard'));
            self::assertNotSame(fileinode($base . '/hard'), fileinode($path));
            $this->expectException(LogicException::class);
            $prepared->publish('duplicate', null, NewName::Exclusive);
        } finally {
            $prepared->discard();
            unlink($base . '/alias');
            unlink($base . '/hard');
            unlink($path);
            rmdir($base);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function interruptions(): iterable
    {
        foreach (['producer', 'discard', 'mode', 'size', 'sibling', 'target', 'directory', 'callback'] as $case) {
            yield $case => [$case];
        }
    }

    #[Test]
    #[DataProvider('interruptions')]
    public function itPoisonsFailedAttemptsAndLeavesOtherNamesAlone(string $case): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-replace-' . bin2hex(random_bytes(6));
        mkdir($base, 0700);
        $path = $base . '/old';
        file_put_contents($path, 'old');
        $prepared = PreparedTarget::prepare(TargetPath::resolve($path));
        $source = $prepared->siblingPath();
        $chunks = static function () use ($case, $prepared): iterable {
            yield 'prefix';
            if ($case === 'producer') {
                throw new RuntimeException('producer');
            }
            if ($case === 'discard') {
                $prepared->discard();
            }
        };
        try {
            try {
                $prepared->publishChunks($chunks(), 0600, NewName::Exclusive, static function () use ($case, $source, $path, $base): void {
                    switch ($case) {
                        case 'mode':
                            chmod($source, 0644);
                            break;
                        case 'size':
                            file_put_contents($source, 'extra', \FILE_APPEND);
                            break;
                        case 'sibling':
                            unlink($source);
                            symlink($path, $source);
                            break;
                        case 'target':
                            rename($path, $path . '.saved');
                            file_put_contents($path, 'other');
                            break;
                        case 'directory':
                            rename($base, $base . '.saved');
                            mkdir($base);
                            break;
                        default:
                            throw new RuntimeException('callback');
                    }
                });
                self::fail('A failed attempt published');
            } catch (RuntimeException $error) {
                if ($case === 'producer' || $case === 'callback') {
                    self::assertSame($case, $error->getMessage());
                } else {
                    self::assertInstanceOf(FileTargetFailure::class, $error);
                }
            }
            self::assertSame('pending', $prepared->publicationState());
            try {
                $started = false;
                $retry = static function () use (&$started): iterable {
                    $started = true;
                    yield 'retry';
                };
                $prepared->publishChunks($retry(), null, NewName::Exclusive);
                self::fail('A failed attempt was reusable');
            } catch (LogicException|FileTargetFailure) {
                self::assertSame('pending', $prepared->publicationState());
                self::assertFalse($started);
            }
            $prepared->discard();
            if ($case === 'directory') {
                rmdir($base);
                rename($base . '.saved', $base);
            }
            if ($case === 'sibling') {
                self::assertSame($path, readlink($source));
            }
            if ($case === 'target') {
                self::assertSame('old', file_get_contents($path . '.saved'));
            }
            self::assertSame($case === 'target' ? 'other' : 'old', file_get_contents($path));
        } finally {
            $prepared->discard();
            foreach ([$base, $base . '.saved'] as $dir) {
                if (is_dir($dir)) {
                    foreach ([$dir . '/old', $dir . '/old.saved', $dir . '/' . basename($source)] as $entry) {
                        if (is_link($entry) || is_file($entry)) {
                            unlink($entry);
                        }
                    }
                    rmdir($dir);
                }
            }
        }
    }

    #[Test]
    public function itBoundsRetriesAndChecksAnEmptyFlushAndPostRenameIdentity(): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-replace-' . bin2hex(random_bytes(6));
        mkdir($base, 0700);
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication {
    function fwrite($handle, $bytes) {
        $GLOBALS['max'] = max($GLOBALS['max'], strlen($bytes));
        ++$GLOBALS['calls'];
        return match ($GLOBALS['case']) {
            'later' => match ($GLOBALS['calls']) {
                1 => \fwrite($handle, $bytes),
                2 => \fwrite($handle, substr($bytes, 0, 2)),
                default => 0,
            },
            'false' => false,
            'zero' => 0,
            'negative' => -1,
            'over' => strlen($bytes) + 1,
            default => \fwrite($handle, substr($bytes, 0, 32768)),
        };
    }
    function fflush($handle) {
        ++$GLOBALS['flush'];
        return $GLOBALS['case'] !== 'empty' && \fflush($handle);
    }
    function rename($source, $path) {
        if ($GLOBALS['case'] === 'rename') {
            trigger_error('rename refused', E_USER_WARNING);
            return false;
        }
        $ok = \rename($source, $path);
        if ($GLOBALS['case'] === 'swap') {
            \rename($path, $path . '.saved');
            \link($path . '.saved', $source);
            $GLOBALS['reused'] = $source;
            \symlink($path . '.saved', $path);
        }
        return $ok;
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\Publication\PreparedTarget;
    use Qualimetrix\Core\FileTarget\Publication\NewName;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    require $argv[1];
    $path = $argv[2] . '/report';
    foreach (['short', 'false', 'zero', 'negative', 'over', 'empty', 'later', 'rename', 'swap'] as $case) {
        file_put_contents($path, 'old');
        $prepared = PreparedTarget::prepare(TargetPath::resolve($path));
        $max = $calls = $flush = 0;
        $kind = null;
        try {
            if ($case === 'later') {
                $prepared->publishChunks(["abc\0", 'defgh'], null, NewName::Exclusive);
            } else {
                $prepared->publish($case === 'empty' ? '' : str_repeat('x', 1048577), null, NewName::Exclusive);
            }
        } catch (\Qualimetrix\Core\FileTarget\FileTargetFailure $e) {
            $kind = $e->kind->name;
            $result[$case . '-reason'] = [$e->reason, $e->detail];
        } finally {
            $prepared->discard();
        }
        $result[$case] = [$kind, $prepared->publicationState(), $max, $calls, $flush, filesize($path)];
    }
    $result['reused'] = file_exists($reused);
    if ($result['reused']) {
        unlink($reused);
    }
    echo json_encode($result);
}
PHP;
        try {
            $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $base]);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            $results = json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame([null, 'committed', 65536, 33, 1, 1048577], $results['short']);
            foreach (['false', 'zero', 'negative', 'over'] as $case) {
                self::assertSame(['PartialWrite', 'pending', 65536, 1, 0, 3], $results[$case]);
            }
            self::assertSame(['PartialWrite', 'pending', 0, 0, 1, 3], $results['empty']);
            self::assertSame(['PartialWrite', 'pending', 5, 3, 0, 3], $results['later']);
            self::assertSame(['wrote 6 of 9 bytes', 'write returned no bytes'], $results['later-reason']);
            self::assertSame(['Unopenable', 'pending', 65536, 33, 1, 3], $results['rename']);
            self::assertSame(['cannot publish replacement', 'rename refused'], $results['rename-reason']);
            self::assertSame(['IdentityChanged', 'committed', 65536, 33, 1, 1048577], $results['swap']);
            self::assertTrue($results['reused']);
            self::assertTrue(is_link($base . '/report'));
            self::assertSame(str_repeat('x', 1048577), file_get_contents($base . '/report.saved'));
        } finally {
            foreach (['report', 'report.saved'] as $name) {
                if (is_file($base . '/' . $name) || is_link($base . '/' . $name)) {
                    unlink($base . '/' . $name);
                }
            }
            rmdir($base);
        }
    }

    #[Test]
    public function itCreatesPrivateSiblingsAndRestoresTheUmaskWithoutChangingPublishedModes(): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-replace-' . bin2hex(random_bytes(6));
        mkdir($base);
        $previousMask = umask(0022);
        $temporary = null;

        try {
            $temporary = TemporarySibling::create(AbsolutePath::fromString($base));
            self::assertSame(0600, fileperms($temporary->path()->value()) & 0777);
            self::assertSame(0022, umask());
            $temporary->discard();

            try {
                TemporarySibling::create(AbsolutePath::fromString($base . '/missing'));
                self::fail('A missing directory must refuse temporary creation.');
            } catch (FileTargetFailure $failure) {
                self::assertSame(FileTargetFailureKind::Unopenable, $failure->kind);
            }
            self::assertSame(0022, umask());

            $report = $base . '/report';
            file_put_contents($report, 'old');
            chmod($report, 0600);
            FileReplacement::replace(TargetPath::resolve($report), 'private payload', null, NewName::Exclusive);
            clearstatcache(true, $report);
            self::assertSame(0600, fileperms($report) & 0777);
            self::assertSame('private payload', file_get_contents($report));

            $newReport = $base . '/new-report';
            FileReplacement::replace(TargetPath::resolve($newReport), 'new payload', null, NewName::Exclusive);
            self::assertSame(0644, fileperms($newReport) & 0777);

            $log = $base . '/log';
            $held = HeldTarget::claim(TargetPath::resolve($log));
            try {
                $held->append('record');
                self::assertSame(0644, fileperms($log) & 0777);
            } finally {
                $held->release();
            }

            $lockPath = $base . '/lock';
            $lock = HeldLock::acquire(TargetPath::resolve($lockPath), 0.1);
            try {
                self::assertSame(0644, fileperms($lockPath) & 0777);
            } finally {
                $lock->release();
            }
            self::assertSame(0022, umask());
        } finally {
            umask($previousMask);
            $temporary?->discard();
            foreach (['report', 'new-report', 'log', 'lock'] as $name) {
                $path = $base . '/' . $name;
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($base);
        }
    }

    #[Test]
    public function itPublishesACompleteReplacementWithTheOldMode(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'qmx-replace-');
        self::assertIsString($path);
        file_put_contents($path, 'old');
        chmod($path, 0600);

        try {
            FileReplacement::replace(TargetPath::resolve($path), 'new', null, NewName::Exclusive);
            self::assertSame('new', file_get_contents($path));
            self::assertSame(0600, fileperms($path) & 0777);
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function itRefusesAnAppearedNameWithoutOverwritingIt(): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-replace-' . bin2hex(random_bytes(6));
        mkdir($base);
        $path = $base . '/new';
        $judged = TargetPath::resolve($path);
        file_put_contents($path, 'other writer');

        try {
            try {
                FileReplacement::replace($judged, 'ours', null, NewName::Exclusive);
                self::fail('Appeared target must be refused');
            } catch (FileTargetFailure $failure) {
                self::assertSame(FileTargetFailureKind::IdentityChanged, $failure->kind);
            }
            self::assertSame('other writer', file_get_contents($path));
        } finally {
            unlink($path);
            rmdir($base);
        }
    }

    #[Test]
    public function itUsesAFixedLengthTemporaryNameBesideALongTargetName(): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-replace-' . bin2hex(random_bytes(6));
        mkdir($base);
        $path = $base . '/' . str_repeat('a', 245);

        try {
            FileReplacement::replace(TargetPath::resolve($path), 'content', null, NewName::Exclusive);
            self::assertSame('content', file_get_contents($path));
        } finally {
            unlink($path);
            rmdir($base);
        }
    }

    #[Test]
    public function itNamesTheRequestedTargetWhenTheReadOnlyParentRefusesATemporarySibling(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Permission bits do not refuse root');
        }

        $base = realpath(sys_get_temp_dir()) . '/qmx-replace-' . bin2hex(random_bytes(6));
        mkdir($base);
        $path = $base . '/report.json';
        $target = TargetPath::resolve($path);
        chmod($base, 0500);

        try {
            try {
                FileReplacement::replace($target, 'report', null, NewName::Exclusive);
                self::fail('A read-only parent accepted a temporary sibling.');
            } catch (FileTargetFailure $failure) {
                self::assertSame(FileTargetFailureKind::Unopenable, $failure->kind);
                self::assertSame($path, $failure->spelling);
                self::assertStringContainsString('Permission denied', $failure->detail);
                self::assertStringContainsString('.qmx-', $failure->detail);
            }

            self::assertFileDoesNotExist($path);
            self::assertSame(['.', '..'], scandir($base));
        } finally {
            chmod($base, 0700);
            rmdir($base);
        }
    }
}
