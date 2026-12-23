<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Integration\Snapshot;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\CacheDirectoryContents;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlAccess;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlFile;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlSet;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootBootstrap;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootLifetime;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;

#[CoversClass(SnapshotRoot::class)]
#[CoversClass(LedgerCodec::class)]
#[CoversClass(RootBootstrap::class)]
#[CoversClass(ControlAccess::class)]
#[CoversClass(ControlFile::class)]
#[CoversClass(ControlSet::class)]
#[CoversClass(RootLifetime::class)]
final class SnapshotRootTest extends TestCase
{
    private string $parent;
    private string $directory;
    private string $cwd;

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires native effective uid.');
        }
        $this->parent = realpath(sys_get_temp_dir()) . '/qmx-snapshot-' . bin2hex(random_bytes(12));
        mkdir($this->parent, 0700);
        $this->directory = $this->parent . '/qmx-history-v1';
        $this->cwd = (string) getcwd();
    }

    protected function tearDown(): void
    {
        if (!isset($this->parent)) {
            return;
        }
        foreach (self::names($this->parent) as $name) {
            $path = $this->parent . '/' . $name;
            if (is_dir($path) && !is_link($path)) {
                foreach (self::names($path) as $child) {
                    unlink($path . '/' . $child);
                }
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($this->parent);
    }

    /** @return array<int, string> */
    private static function names(string $directory): array
    {
        $names = scandir($directory);
        self::assertIsArray($names);

        return array_diff($names, ['.', '..']);
    }

    private static function runOperation(SnapshotRoot $operation, string $method, float $seconds): void
    {
        match ($method) {
            'initialize' => $operation->initialize($seconds),
            'enterWriter' => $operation->enterWriter($seconds),
            'enterExclusive' => $operation->enterExclusive($seconds),
            default => throw new LogicException('Unknown operation.'),
        };
    }

    private function pending(): SnapshotRoot
    {
        return SnapshotRoot::pending(AbsolutePath::fromString($this->parent), AbsolutePath::fromString($this->cwd));
    }

    private static function refuses(callable $action, RootRefusal $reason): void
    {
        try {
            $action();
            self::fail('Expected ' . $reason->name);
        } catch (RootFailure $failure) {
            self::assertSame($reason, $failure->reason);
            self::assertSame($reason->value, $failure->getMessage());
        }
    }

    #[Test]
    public function itLimitsInitialPublicationToControlNames(): void
    {
        $this->pending()->initialize(0);
        $directory = RootDirectory::inspect(AbsolutePath::fromString($this->parent), AbsolutePath::fromString($this->cwd));
        $lifetime = new RootLifetime();
        $lifetime->begin();
        $access = new ControlAccess($lifetime);
        self::refuses(static fn() => $access->publish($directory, 'other', '', static function (): void {}), RootRefusal::Unsafe);
        self::assertFileDoesNotExist($this->directory . '/other');
        unlink($this->directory . '/writers');
        self::refuses(static fn() => $access->publish($directory, 'writers', '', static function (): void {}), RootRefusal::Unsafe);
        self::assertFileDoesNotExist($this->directory . '/writers');
    }

    #[Test]
    public function itBindsEachControlClaimToTheElectedOperationAndDirectory(): void
    {
        $parent = AbsolutePath::fromString($this->parent);
        $working = AbsolutePath::fromString($this->cwd);
        $winner = new RootLifetime();
        $winner->begin();
        $created = $winner->create(RootDirectory::inspect($parent, $working));
        $inspected = RootDirectory::inspect($parent, $working);
        self::refuses(static fn() => $winner->claimControl($inspected, 'writers'), RootRefusal::Unsafe);
        self::refuses(static fn() => $winner->claimControl($created, 'state'), RootRefusal::Unsafe);
        foreach (['writers', 'catalog', 'ledger', 'state'] as $name) {
            if ($name === 'ledger') {
                self::refuses(static fn() => $winner->claimControl($created, 'state'), RootRefusal::Unsafe);
            }
            $winner->claimControl($created, $name);
            self::refuses(static fn() => $winner->claimControl($created, $name), RootRefusal::Unsafe);
        }
    }

    #[Test]
    public function itBindsVerifiedControlsToTheirLiteralRoles(): void
    {
        $this->pending()->initialize(0);
        $directory = RootDirectory::inspect(AbsolutePath::fromString($this->parent), AbsolutePath::fromString($this->cwd));
        $files = ControlSet::complete($directory);
        $ledger = ControlFile::inspect($directory, 'ledger');
        self::refuses(static fn() => $files->withMarker($ledger), RootRefusal::Unsafe);
        unlink($this->directory . '/ledger');
        unlink($this->directory . '/state');
        self::refuses(static fn() => ControlSet::pair($directory, $files->catalog, $files->writers), RootRefusal::Unsafe);
        self::refuses(static fn() => ControlSet::pair($directory, $files->writers, $files->writers), RootRefusal::Unsafe);
        self::assertSame($files->catalog, ControlSet::pair($directory, $files->writers, $files->catalog)->catalog);
    }

    #[Test]
    public function itAllowsExistingRootVerificationWithAnotherSharedBarrier(): void
    {
        $state = $this->pending()->initialize(0);
        $barrier = fopen($this->directory . '/writers', 're');
        self::assertIsResource($barrier);
        try {
            self::assertTrue(flock($barrier, \LOCK_SH | \LOCK_NB));
            self::assertEquals($state, $this->pending()->initialize(0));
        } finally {
            fclose($barrier);
        }
    }

    #[Test]
    public function itOpensTheSameVerifiedRootWithoutReplacingControlsOrClearingThemWithAst(): void
    {
        $first = $this->pending();
        $state = $first->initialize(0);
        self::assertTrue($first->completed());
        self::assertFalse($first->cleanupFailed());
        self::assertSame(['.', '..', 'catalog', 'ledger', 'state', 'writers'], scandir($this->directory));
        $ledger = $this->directory . '/ledger';
        $ledgerInode = fileinode($ledger);
        $body = '["qmx-ledger-v2","' . $state->generation . '",0,0,0,0,0,0]' . "\n";
        $image = $body . '["end","' . hash('sha256', $body) . '"]' . "\n";
        self::assertSame($image, file_get_contents($ledger));
        $marker = $this->directory . '/state';
        $inode = fileinode($marker);
        mkdir($this->parent . '/ast-v1');
        (new CacheDirectoryContents(AbsolutePath::fromString($this->parent)))->clear();
        self::assertDirectoryDoesNotExist($this->parent . '/ast-v1');
        self::assertEquals($state, $this->pending()->initialize(0));
        self::assertSame($inode, fileinode($marker));
        self::assertSame($state->encode(), file_get_contents($marker));
        self::assertSame($ledgerInode, fileinode($ledger));
        self::assertSame($image, file_get_contents($ledger));
        foreach (['catalog', 'writers', 'ledger', 'state'] as $name) {
            self::assertSame(0600, fileperms($this->directory . '/' . $name) & 07777);
        }
        $first->release();
        $this->expectException(LogicException::class);
        $first->enterWriter(0);
    }

    #[Test]
    public function itNeverAdoptsAnIncompleteDirectory(): void
    {
        self::refuses(fn() => $this->pending()->enterWriter(0), RootRefusal::Absent);
        self::assertDirectoryDoesNotExist($this->directory);
        mkdir($this->directory, 0700);
        self::refuses(fn() => $this->pending()->initialize(0), RootRefusal::Incomplete);
        self::assertSame(['.', '..'], scandir($this->directory));
    }

    #[Test]
    public function itRefusesCancellationAndInvalidWaitsBeforeCreatingAnything(): void
    {
        foreach (['initialize', 'enterWriter', 'enterExclusive'] as $method) {
            foreach ([\NAN, \INF, -\INF, -0.01] as $seconds) {
                $operation = $this->pending();
                try {
                    self::runOperation($operation, $method, $seconds);
                    self::fail('Accepted an invalid timeout.');
                } catch (InvalidArgumentException) {
                    self::assertDirectoryDoesNotExist($this->directory);
                }
            }
            $operation = $this->pending();
            $operation->cancel();
            self::refuses(static fn() => self::runOperation($operation, $method, 0), RootRefusal::Cancelled);
            self::assertDirectoryDoesNotExist($this->directory);
        }
    }

    #[Test]
    #[TestWith(['enterWriter'])]
    #[TestWith(['enterExclusive'])]
    public function itLatchesCancellationUntilTheOwnerUnwinds(string $method): void
    {
        $this->pending()->initialize(0);
        $operation = $this->pending();
        self::runOperation($operation, $method, 0);
        try {
            $operation->assertActive();
            $operation->cancel();
            self::refuses(fn() => $this->pending()->enterExclusive(0), RootRefusal::Busy);
            self::refuses($operation->assertActive(...), RootRefusal::Cancelled);
        } finally {
            $operation->release();
            $operation->release();
        }
        $this->pending()->enterExclusive(0);
    }

    #[Test]
    public function itPreservesEveryIncompleteSubsetOfTheFourControls(): void
    {
        $this->pending()->initialize(0);
        $names = ['catalog', 'ledger', 'state', 'writers'];
        for ($mask = 1; $mask <= 15; ++$mask) {
            $missing = [];
            foreach ($names as $index => $name) {
                if (($mask & (1 << $index)) !== 0) {
                    $missing[] = $name;
                    rename($this->directory . '/' . $name, $this->parent . '/' . $name);
                }
            }
            foreach (['initialize', 'enterWriter', 'enterExclusive'] as $method) {
                self::refuses(fn() => self::runOperation($this->pending(), $method, 0), RootRefusal::Incomplete);
                self::assertSame(array_values(array_diff($names, $missing)), array_values(self::names($this->directory)));
            }
            foreach ($missing as $name) {
                rename($this->parent . '/' . $name, $this->directory . '/' . $name);
            }
        }
        $this->pending()->initialize(0);
    }

    #[Test]
    public function itRequiresTheExactInitialLedgerForTheObservedGeneration(): void
    {
        $state = $this->pending()->initialize(0);
        $path = $this->directory . '/ledger';
        $marker = $this->directory . '/state';
        $valid = file_get_contents($path);
        self::assertIsString($valid);
        $other = strtr($state->generation, '0123456789abcdef', '123456789abcdef0');
        $legacy = "qmx-ledger-v1\n{$state->generation}\n0\n";
        $wrong = '["qmx-ledger-v2","' . $other . '",0,0,0,0,0,0]' . "\n";
        $revision = '["qmx-ledger-v2","' . $state->generation . '",1,0,0,0,0,0]' . "\n";
        foreach ([
            '', str_repeat('x', 513), $valid . "\n", substr($valid, 0, -1), strtoupper($valid),
            $legacy . hash('sha256', $legacy) . "\n",
            $wrong . '["end","' . hash('sha256', $wrong) . '"]' . "\n",
            $revision . '["end","' . hash('sha256', $revision) . '"]' . "\n",
            $state->encode(),
        ] as $invalid) {
            file_put_contents($path, $invalid);
            self::refuses(fn() => $this->pending()->initialize(0), RootRefusal::Invalid);
            self::assertSame($invalid, file_get_contents($path));
        }
        file_put_contents($marker, $valid);
        self::refuses(fn() => $this->pending()->enterExclusive(0), RootRefusal::Invalid);
    }

    #[Test]
    #[TestWith(['writers'])]
    #[TestWith(['catalog'])]
    #[TestWith(['ledger'])]
    #[TestWith(['state'])]
    public function itDoesNotRecreateAnEstablishedControl(string $name): void
    {
        $this->pending()->initialize(0);
        $path = $this->directory . '/' . $name;
        unlink($path);
        self::refuses(fn() => $this->pending()->initialize(0), RootRefusal::Incomplete);
        self::assertFileDoesNotExist($path);
    }

    #[Test]
    #[TestWith(['writers'])]
    #[TestWith(['ledger'])]
    public function itRejectsExposedAndAliasedControlsAndStrayNames(string $name): void
    {
        $this->pending()->initialize(0);
        $path = $this->directory . '/' . $name;
        chmod($path, 0644);
        self::refuses(fn() => $this->pending()->enterWriter(0), RootRefusal::Unsafe);
        chmod($path, 0600);
        link($path, $this->parent . '/alias');
        self::refuses(fn() => $this->pending()->enterWriter(0), RootRefusal::Unsafe);
        unlink($this->parent . '/alias');
        touch($this->directory . '/.unexpected');
        self::refuses(fn() => $this->pending()->enterWriter(0), RootRefusal::Unsafe);
        self::assertFileExists($this->directory . '/.unexpected');
    }

    #[Test]
    public function itRechecksStateBindingsAndRejectsFrozenStorage(): void
    {
        $state = $this->pending()->initialize(0);
        $marker = $this->directory . '/state';
        $lines = explode("\n", $state->encode());
        [$lines[4], $lines[5]] = [$lines[5], $lines[4]];
        $write = static function (array $lines) use ($marker): void {
            $body = implode("\n", \array_slice($lines, 0, 6)) . "\n";
            file_put_contents($marker, $body . hash('sha256', $body) . "\n");
        };
        $write($lines);
        self::refuses(fn() => $this->pending()->enterExclusive(0), RootRefusal::Invalid);
        file_put_contents($marker, $state->encode());
        $operation = $this->pending();
        $operation->enterWriter(0);
        $lines = explode("\n", $state->encode());
        $lines[1] = 'frozen';
        $write($lines);
        self::refuses($operation->assertActive(...), RootRefusal::Frozen);
        self::refuses(fn() => $this->pending()->initialize(0), RootRefusal::Frozen);
        self::refuses(fn() => $this->pending()->enterWriter(0), RootRefusal::Frozen);
        file_put_contents($marker, str_repeat('x', 513));
        self::refuses(fn() => $this->pending()->enterWriter(0), RootRefusal::Invalid);
    }
}
