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
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\FileTarget\ReservedBinding;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Subprocess\ChildProcess;
use RuntimeException;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(StagedReplacement::class)]
#[CoversClass(FileReplacement::class)]
#[CoversClass(ReservedBinding::class)]
final class ReservedReplacementTest extends TestCase
{
    private const string LEAF = '.qmx-012345abcdef';
    private string $base;
    private string $source;
    private string $destination;

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires native effective uid');
        }
        $this->base = realpath(sys_get_temp_dir()) . '/qmx-replace-' . bin2hex(random_bytes(6));
        mkdir($this->base, 0700);
        chmod($this->base, 0700);
        $this->source = $this->base . '/' . self::LEAF;
        $this->destination = $this->base . '/ledger';
        self::writePrivate($this->destination, 'old');
    }

    protected function tearDown(): void
    {
        if (!isset($this->base)) {
            return;
        }
        foreach ([$this->base, $this->base . '.other'] as $directory) {
            if (is_dir($directory)) {
                $entries = scandir($directory);
                self::assertIsArray($entries);
                foreach (array_diff($entries, ['.', '..']) as $entry) {
                    unlink($directory . '/' . $entry);
                }
                rmdir($directory);
            }
        }
    }

    private static function writePrivate(string $path, string $bytes): void
    {
        self::assertSame(\strlen($bytes), file_put_contents($path, $bytes));
        self::assertTrue(chmod($path, 0600));
    }

    private function reserved(): StagedReplacement
    {
        $parent = lstat($this->base);
        self::assertIsArray($parent);

        return StagedReplacement::createReserved(AbsolutePath::fromString($this->base), FileIdentity::fromStat($parent), self::LEAF);
    }

    private static function refused(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('Unexpected publication');
        } catch (FileTargetFailure|LogicException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }

    private static function unexpectedGuard(): never
    {
        self::fail('Reached the final guard without publication authority');
    }

    private function assertSpent(StagedReplacement $stage): void
    {
        $existing = $this->base . '/existing';
        $absent = $this->base . '/absent';
        self::writePrivate($existing, 'keep');
        $replace = TargetPath::resolve($existing);
        $publish = TargetPath::resolve($absent);
        self::refused(static fn() => $stage->replaceExisting($replace, self::unexpectedGuard(...)));
        self::refused(static fn() => $stage->publishNew($publish, self::unexpectedGuard(...)));
        self::assertSame('keep', file_get_contents($existing));
        self::assertFileDoesNotExist($absent);
    }

    /** @return iterable<string, array{string}> */
    public static function payloads(): iterable
    {
        yield 'same bytes' => ['old'];
        yield 'new bytes' => ["new\0payload"];
    }

    #[Test]
    #[DataProvider('payloads')]
    public function itMovesTheSealedInodeWhileAnOldReaderKeepsItsOwnBytes(string $payload): void
    {
        $target = TargetPath::resolve($this->destination);
        $old = fopen($this->destination, 'rb');
        self::assertIsResource($old);
        try {
            $stage = $this->reserved();
            $stage->seal([$payload]);
            $id = $stage->identity();
            self::assertNotSame($target->identity?->inode, $id->inode);
            $stage->replaceExisting($target, static function (): void {});
            self::assertSame('committed', $stage->publicationState());
            clearstatcache(true);
            self::assertFileDoesNotExist($this->source);
            $current = lstat($this->destination);
            self::assertIsArray($current);
            self::assertTrue($id->sameAs(FileIdentity::fromStat($current)));
            self::assertSame([0100600, 1, \strlen($payload)], [$current['mode'], $current['nlink'], $current['size']]);
            self::assertSame($payload, file_get_contents($this->destination));
            $previous = fstat($old);
            self::assertIsArray($previous);
            self::assertSame($target->identity?->inode, $previous['ino']);
            self::assertSame('old', stream_get_contents($old));
            $this->assertSpent($stage);
            self::writePrivate($this->source, 'next');
            $stage->discard();
            $stage->abandon();
            $stage->discard();
            self::assertSame('next', file_get_contents($this->source));
            self::assertSame($payload, file_get_contents($this->destination));
        } finally {
            fclose($old);
        }
    }

    #[Test]
    public function itRequiresASealedLiveReservationAndSharesTheAttemptWithExclusivePublication(): void
    {
        $target = TargetPath::resolve($this->destination);
        $ordinary = StagedReplacement::create(AbsolutePath::fromString($this->base));
        $ordinary->seal(['ordinary']);
        self::refused(static fn() => $ordinary->replaceExisting($target, self::unexpectedGuard(...)));
        $ordinary->discard();
        $stage = $this->reserved();
        self::refused(static fn() => $stage->replaceExisting($target, self::unexpectedGuard(...)));
        $stage->seal(['sealed']);
        self::refused(static fn() => $stage->publishNew($target, self::unexpectedGuard(...)));
        $this->assertSpent($stage);
        $stage->discard();
        self::assertFileDoesNotExist($this->source);
        foreach (['discard', 'abandon'] as $release) {
            $stage = $this->reserved();
            $stage->seal(['sealed']);
            if ($release === 'discard') {
                $stage->discard();
            } else {
                $stage->abandon();
            }
            self::refused(static fn() => $stage->replaceExisting($target, self::unexpectedGuard(...)));
        }
        self::assertSame('old', file_get_contents($this->destination));
        self::assertSame('sealed', file_get_contents($this->source));
    }

    #[Test]
    public function itSpendsTheAttemptOnCancellationButRetainsVerifiedSourceCleanup(): void
    {
        $stage = $this->reserved();
        $stage->seal(['new']);
        $cancelled = new RuntimeException('cancelled');
        try {
            $stage->replaceExisting(TargetPath::resolve($this->destination), static fn() => throw $cancelled);
            self::fail('Cancellation ignored');
        } catch (RuntimeException $error) {
            self::assertSame($cancelled, $error);
        }
        $this->assertSpent($stage);
        self::assertSame('pending', $stage->publicationState());
        self::assertSame('new', file_get_contents($this->source));
        $stage->discard();
        self::assertFileDoesNotExist($this->source);
        self::assertSame('old', file_get_contents($this->destination));
    }

    #[Test]
    public function itRefusesAZeroDestinationInodeEvenWhenEveryObservationAgrees(): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Resolution {
    function lstat($path) {
        return \Qualimetrix\Core\FileTarget\lstat($path);
    }
}
namespace Qualimetrix\Core\FileTarget {
    function lstat($path) {
        $stat = \lstat($path);
        if ($stat !== false && $path === $GLOBALS['destination']) {
            $stat['ino'] = 0;
        }
        return $stat;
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
    $destination = "$base/ledger";
    $target = TargetPath::resolve($destination);
    if ($target->identity?->inode !== 0) {
        throw new \LogicException('Missing zero inode');
    }
    $stage = StagedReplacement::createReserved(AbsolutePath::fromString($base), FileIdentity::fromStat(stat($base)), $argv[3]);
    $stage->seal(['new']);
    try {
        $stage->replaceExisting($target, static fn() => throw new \LogicException('Reached guard with unusable identity'));
        throw new \LogicException('Accepted a zero inode');
    } catch (FileTargetFailure) {
        echo $stage->publicationState();
    }
    try {
        $stage->publishNew(TargetPath::resolve("$base/retry"), static function () {});
        throw new \UnexpectedValueException('Repeated publication');
    } catch (\LogicException) {}
    $stage->discard();
}
PHP;
        self::assertSame('pending', $this->child($script, 'zero'));
        self::assertSame('old', file_get_contents($this->destination));
        self::assertFileDoesNotExist($this->source);
    }

    #[Test]
    public function itChecksOwnershipAgainWhenDiscardingAfterARefusedTarget(): void
    {
        $stage = $this->reserved();
        $stage->seal(['new']);
        $absent = TargetPath::resolve($this->base . '/missing');
        self::refused(static fn() => $stage->replaceExisting($absent, self::unexpectedGuard(...)));
        $this->assertSpent($stage);
        rename($this->source, $this->source . '.saved');
        self::writePrivate($this->source, 'bad');
        self::refused($stage->discard(...));
        $stage->discard();
        self::assertSame('bad', file_get_contents($this->source));
        self::assertSame('new', file_get_contents($this->source . '.saved'));
        self::assertSame('old', file_get_contents($this->destination));
        self::assertFileDoesNotExist($absent->spelling);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidBindings(): iterable
    {
        foreach ([
            'absent', 'removed', 'replaced', 'symlink', 'lexical', 'cross-directory', 'parent', 'parent-mode',
            'target-mode', 'target-link', 'target-case', 'source-mode', 'source-link', 'source-case', 'source-replaced',
            'source-size', 'same-name', 'same-inode', 'temporary', 'temporary-case',
        ] as $case) {
            yield $case => [$case];
        }
    }

    #[Test]
    #[DataProvider('invalidBindings')]
    public function itRejectsAnInvalidBindingBeforeTheGuardAndSpendsBothRights(string $case): void
    {
        $stage = $this->reserved();
        $stage->seal(['new']);
        $source = $this->source;
        $path = $this->destination;
        $other = $this->base . '.other';
        $target = TargetPath::resolve($path);
        switch ($case) {
            case 'absent':
                unlink($path);
                $target = TargetPath::resolve($path);
                break;
            case 'removed':
                unlink($path);
                break;
            case 'replaced':
                rename($path, $path . '.saved');
                self::writePrivate($path, 'old');
                break;
            case 'symlink':
                symlink('ledger', $this->base . '/alias');
                $target = TargetPath::resolve($this->base . '/alias');
                break;
            case 'lexical':
                $target = TargetPath::resolve($this->base . '/./ledger');
                break;
            case 'cross-directory':
                mkdir($other, 0700);
                $path = $other . '/ledger';
                self::writePrivate($path, 'old');
                $target = TargetPath::resolve($path);
                break;
            case 'parent':
                rename($this->base, $other);
                mkdir($this->base, 0700);
                rename($other . '/ledger', $path);
                rename($other . '/' . self::LEAF, $source);
                $target = TargetPath::resolve($path);
                break;
            case 'parent-mode':
                chmod($this->base, 0755);
                break;
            case 'target-mode':
                chmod($path, 0644);
                break;
            case 'target-link':
                link($path, $path . '.alias');
                break;
            case 'target-case':
                rename($path, $this->base . '/LEDGER');
                $path = $this->base . '/LEDGER';
                break;
            case 'source-mode':
                chmod($source, 0640);
                break;
            case 'source-link':
                link($source, $source . '.alias');
                break;
            case 'source-case':
                rename($source, $this->base . '/' . strtoupper(self::LEAF));
                $source = $this->base . '/' . strtoupper(self::LEAF);
                break;
            case 'source-replaced':
                rename($source, $source . '.saved');
                self::writePrivate($source, 'new');
                break;
            case 'source-size':
                file_put_contents($source, 'longer');
                break;
            case 'same-name':
                $target = TargetPath::resolve($source);
                break;
            case 'same-inode':
                unlink($path);
                link($source, $path);
                $target = TargetPath::resolve($path);
                break;
            case 'temporary':
            case 'temporary-case':
                $path = $this->base . ($case === 'temporary' ? '/.qmx-fedcba123456' : '/.QmX-FEDCBA123456');
                self::writePrivate($path, 'old');
                $target = TargetPath::resolve($path);
                break;
        }
        clearstatcache(true);
        $before = file_exists($path) ? fileinode($path) : null;
        $held = fileinode($source);
        self::refused(static fn() => $stage->replaceExisting($target, self::unexpectedGuard(...)));
        self::assertSame('pending', $stage->publicationState());
        clearstatcache(true);
        self::assertSame($held, fileinode($source));
        self::assertSame($before, file_exists($path) ? fileinode($path) : null);
        $this->assertSpent($stage);
        if (str_starts_with($case, 'source-') || \in_array($case, ['parent', 'parent-mode', 'same-inode'], true)) {
            $stage->abandon();
            self::assertFileExists($source);
        } else {
            $stage->discard();
            self::assertFileDoesNotExist($source);
        }
        self::assertSame($before, file_exists($path) ? fileinode($path) : null);
    }

    private function child(string $script, string $case): string
    {
        $run = ChildProcess::run([
            \PHP_BINARY, '-d', 'zend.exception_ignore_args=0', '-r', $script,
            \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->base, self::LEAF, $case,
        ]);
        self::assertSame(0, $run['exitCode'], $run['stderr'] . $run['stdout']);
        self::assertSame('', $run['stderr']);

        return $run['stdout'];
    }

    /** @return iterable<string, array{string}> */
    public static function scanFaults(): iterable
    {
        foreach (['source', 'target', 'directory', 'limit', 'warning', 'postcheck', 'source-spelling', 'target-spelling', 'published-spelling'] as $fault) {
            yield $fault => [$fault];
        }
    }

    #[Test]
    #[DataProvider('scanFaults')]
    public function itFinishesBoundedEnumerationBeforeFinalPhysicalChecks(string $fault): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function readdir($stream) {
        if (($GLOBALS['fault'] ?? null) === 'limit') {
            if (++$GLOBALS['reads'] > 16384) {
                throw new \LogicException('Unbounded scan');
            }
            return 'unrelated';
        }
        $name = \readdir($stream);
        $fault = $GLOBALS['fault'] ?? null;
        if (($fault === 'source-spelling' && $name === basename($GLOBALS['source']))
            || ($fault === 'target-spelling' && $name === 'ledger')
            || ($fault === 'published-spelling' && $GLOBALS['guards'] === 1 && $name === 'ledger')) {
            // Simulate a case-insensitive lookup even on a case-sensitive filesystem.
            if (\lstat($GLOBALS['base'] . '/' . $name) === false) {
                throw new \LogicException('Expected an accessible file');
            }
            $GLOBALS['changed'] = true;
            return strtoupper($name);
        }
        return $name;
    }
    function closedir($stream) {
        \closedir($stream);
        global $fault, $base, $source, $target, $scans;
        if (!isset($fault) || str_ends_with($fault, '-spelling') || ++$scans !== ($fault === 'postcheck' ? 2 : 1)) {
            return;
        }
        $GLOBALS['changed'] = true;
        if ($fault === 'directory') {
            chmod($base, 0755);
        } elseif ($fault === 'warning') {
            trigger_error('incomplete listing', E_USER_WARNING);
        } elseif ($fault !== 'limit') {
            $path = $fault === 'source' ? $source : $target;
            rename($path, "$base/saved");
            file_put_contents($path, 'bad');
            chmod($path, 0600);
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
    $target = "$base/ledger";
    $stage = StagedReplacement::createReserved(AbsolutePath::fromString($base), FileIdentity::fromStat(stat($base)), $argv[3]);
    $stage->seal(['new']);
    $judged = TargetPath::resolve($target);
    $reads = $scans = $guards = 0;
    $fault = $argv[4];
    try {
        $stage->replaceExisting($judged, static function () use (&$guards) { ++$guards; });
        throw new \LogicException('Missed injected scan fault');
    } catch (FileTargetFailure) {
        if (!isset($changed) || $guards !== (int) in_array($fault, ['postcheck', 'published-spelling'], true)
            || ($fault === 'limit' && $reads !== 16384)) {
            throw new \LogicException('Wrong refusal boundary');
        }
    }
    $stage->abandon();
    echo $stage->publicationState();
}
PHP;
        if ($fault === 'published-spelling') {
            self::assertSame('committed', $this->child($script, $fault));
            self::assertSame('new', file_get_contents($this->destination));
            self::assertFileDoesNotExist($this->source);

            return;
        }
        self::assertSame($fault === 'postcheck' ? 'committed' : 'pending', $this->child($script, $fault));
        self::assertSame(\in_array($fault, ['target', 'postcheck'], true) ? 'bad' : 'old', file_get_contents($this->destination));
        if ($fault === 'postcheck') {
            self::assertFileDoesNotExist($this->source);
            self::assertSame('new', file_get_contents($this->base . '/saved'));
        } else {
            self::assertSame($fault === 'source' ? 'bad' : 'new', file_get_contents($this->source));
        }
    }

    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function outcomes(): iterable
    {
        foreach (['false', 'false-warning', 'reenter-discard', 'reenter-abandon'] as $case) {
            yield $case => [$case, 'pending', 'old', 'new'];
        }
        yield 'exception before native call' => ['throw-before', 'attempting', 'old', 'new'];
        yield 'delayed destructor without release' => ['delayed', 'attempting', 'old', 'new'];
        yield 'exception after native call' => ['throw-after', 'attempting', 'new', null];
        foreach (['warning', 'mode', 'size', 'link', 'case', 'parent-mode', 'swap'] as $case) {
            yield $case => [$case, 'committed', match ($case) {
                'size' => 'longer',
                'swap' => 'bad',
                default => 'new',
            }, null];
        }
        yield 'original inode moved back to scratch' => ['reuse', 'committed', 'bad', 'new'];
    }

    #[Test]
    #[DataProvider('outcomes')]
    public function itNeverRecoversCleanupOrPublicationRightsAfterEnteringRename(string $case, string $state, string $bytes, ?string $residue): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication {
    function rename($source, $destination) {
        global $stage, $case, $calls;
        if (++$calls !== 1 || $stage->publicationState() !== 'attempting') {
            throw new \LogicException('Untracked rename or retry');
        }
        if ($case === 'throw-before' || $case === 'delayed') {
            throw new \RuntimeException('interrupt');
        }
        if ($case === 'reenter-discard') {
            $stage->discard();
        }
        if ($case === 'reenter-abandon') {
            $stage->abandon();
        }
        if ($case === 'false-warning') {
            trigger_error('native warning', E_USER_WARNING);
        }
        if (in_array($case, ['false', 'false-warning', 'reenter-discard', 'reenter-abandon'], true)) {
            return false;
        }
        if (!\rename($source, $destination)) {
            throw new \LogicException('Native rename failed');
        }
        switch ($case) {
            case 'throw-after':
                throw new \RuntimeException('interrupt');
            case 'warning':
                trigger_error('native warning', E_USER_WARNING);
                break;
            case 'mode':
                chmod($destination, 0644);
                break;
            case 'size':
                file_put_contents($destination, 'longer');
                break;
            case 'link':
                \link($destination, $destination . '.alias');
                break;
            case 'case':
                \rename($destination, dirname($destination) . '/LEDGER');
                break;
            case 'parent-mode':
                chmod(dirname($destination), 0755);
                break;
            case 'swap':
            case 'reuse':
                \rename($destination, $case === 'reuse' ? $source : $destination . '.saved');
                file_put_contents($destination, 'bad');
                chmod($destination, 0600);
                break;
        }
        return true;
    }
}
namespace Qualimetrix\Core\FileTarget {
    function unlink($path) {
        ++$GLOBALS['unlinks'];
        throw new \LogicException('Unexpected removal after rename attempt');
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileIdentity;
    use Qualimetrix\Core\FileTarget\FileTargetFailure;
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    [, , $base, $leaf, $case] = $argv;
    $calls = $unlinks = 0;
    $stage = StagedReplacement::createReserved(AbsolutePath::fromString($base), FileIdentity::fromStat(stat($base)), $leaf);
    $stage->seal(['new']);
    $target = TargetPath::resolve($base . '/ledger');
    try {
        $stage->replaceExisting($target, static function () {});
        throw new \LogicException('Accepted a failure at ' . $case);
    } catch (\RuntimeException $failure) {
        if (!$failure instanceof FileTargetFailure && $failure->getMessage() !== 'interrupt') {
            throw $failure;
        }
    }
    $state = $stage->publicationState();
    $guard = static function () { throw new \UnexpectedValueException('Retry guard'); };
    foreach (['replaceExisting', 'publishNew'] as $method) {
        $retry = TargetPath::resolve($base . ($method === 'publishNew' ? '/fresh' : '/ledger'));
        try {
            $stage->$method($retry, $guard);
            throw new \UnexpectedValueException('Retry published');
        } catch (\LogicException|FileTargetFailure) {}
    }
    if ($case !== 'delayed') {
        $stage->discard();
        $stage->abandon();
        $stage->discard();
    }
    if ($calls !== 1 || $state !== $stage->publicationState()) {
        throw new \LogicException('Changed outcome');
    }
    unset($stage);
    unset($failure);
    gc_collect_cycles();
    if ($unlinks !== 0) {
        throw new \LogicException('Retried removal during destruction');
    }
    echo $state;
}
PHP;
        self::assertSame($state, $this->child($script, $case));
        clearstatcache(true);
        $path = $case === 'case' ? $this->base . '/LEDGER' : $this->destination;
        self::assertSame($bytes, file_get_contents($path));
        self::assertSame($residue, file_exists($this->source) ? file_get_contents($this->source) : null);
        self::assertFileDoesNotExist($this->base . '/fresh');
    }

    #[Test]
    public function itRejectsAnInheritedStageWithoutDisturbingTheOwner(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('Requires fork');
        }
        $script = <<<'PHP'
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\Path\AbsolutePath;
require $argv[1];
$base = $argv[2];
$stage = StagedReplacement::createReserved(AbsolutePath::fromString($base), FileIdentity::fromStat(stat($base)), $argv[3]);
$stage->seal(['new']);
$target = TargetPath::resolve($base . '/ledger');
$pid = pcntl_fork();
if ($pid < 0) {
    exit(10);
}
if ($pid === 0) {
    try {
        $stage->replaceExisting($target, static function () { throw new \UnexpectedValueException('Inherited guard'); });
        exit(11);
    } catch (FileTargetFailure) {
        $stage->discard();
        exit(0);
    }
}
if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
    exit(12);
}
$stage->replaceExisting($target, static function () {});
$stage->discard();
echo $stage->publicationState();
PHP;
        self::assertSame('committed', $this->child($script, 'fork'));
        self::assertSame('new', file_get_contents($this->destination));
        self::assertFileDoesNotExist($this->source);
    }

    /** @return iterable<string, array{string}> */
    public static function cuts(): iterable
    {
        yield 'before rename' => ['before'];
        yield 'after rename' => ['after'];
    }

    #[Test]
    #[DataProvider('cuts')]
    public function itLeavesExactlyTheOldOrNewInodeAtTheOriginalAddressAfterProcessDeath(string $cut): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires POSIX processes');
        }
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication {
    function rename($source, $destination) {
        if ($GLOBALS['cut'] === 'after' && !\rename($source, $destination)) {
            exit(13);
        }
        posix_kill(getmypid(), SIGKILL);
        exit(14);
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\FileIdentity;
    use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    use Qualimetrix\Core\Path\AbsolutePath;
    require $argv[1];
    [, , $base, $leaf, $cut] = $argv;
    $pid = pcntl_fork();
    if ($pid < 0) {
        exit(10);
    }
    if ($pid === 0) {
        $stage = StagedReplacement::createReserved(AbsolutePath::fromString($base), FileIdentity::fromStat(stat($base)), $leaf);
        $stage->seal(['new']);
        fwrite(STDOUT, (string) $stage->identity()->inode);
        fflush(STDOUT);
        $stage->replaceExisting(TargetPath::resolve($base . '/ledger'), static function () {});
        exit(11);
    }
    if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifsignaled($status) || pcntl_wtermsig($status) !== SIGKILL) {
        exit(12);
    }
}
PHP;
        $old = fileinode($this->destination);
        $new = (int) $this->child($script, $cut);
        self::assertNotSame(0, $new);
        self::assertNotSame($old, $new);
        clearstatcache(true);
        self::assertSame($cut === 'before' ? $old : $new, fileinode($this->destination));
        self::assertSame($cut === 'before' ? 'old' : 'new', file_get_contents($this->destination));
        if ($cut === 'before') {
            self::assertSame($new, fileinode($this->source));
            self::assertSame('new', file_get_contents($this->source));
        } else {
            self::assertFileDoesNotExist($this->source);
        }
    }
}
