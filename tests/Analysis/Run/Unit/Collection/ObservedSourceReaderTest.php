<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Collection;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Analysis\Run\Collection\UnreadableSource;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceBinding;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceProof;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Analysis\Run\Source\GeneratedHeader;
use Qualimetrix\Analysis\Run\Source\SourceStat;
use Qualimetrix\Analysis\Run\Source\SourceStream;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Subprocess\ChildProcess;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(SourceReader::class)]
#[CoversClass(SourceBinding::class)]
#[CoversClass(SourceProof::class)]
#[CoversClass(SourceSlot::class)]
#[CoversClass(SourceStat::class)]
#[CoversClass(SourceStream::class)]
#[CoversClass(GeneratedHeader::class)]
final class ObservedSourceReaderTest extends TestCase
{
    private string $root;
    private string $path;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-source-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        $this->path = $this->root . '/file.php';
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itProvesOnlyObservedBytesAndUsesTheDiscoveryHeaderBoundary(): void
    {
        $reader = new SourceReader();
        $file = new SplFileInfo($this->path);
        foreach ([
            ['', false],
            ["\xEF\xBB\xBF<?php\r\n// @generated\r\nclass {\r", true],
            [str_repeat(' ', 2048) . "\n// @generated\n", false],
            ["<?php\rreturn 1;", false],
            ["<?php\rreturn 2;", false],
        ] as [$source, $generated]) {
            file_put_contents($this->path, $source);
            $slot = $this->slot($file);
            self::assertSame($source, $reader->read($file, $slot, $proof));
            self::assertNotNull($proof);
            self::assertSame(hash('sha256', $source), $proof->sha256);
            self::assertSame(\strlen($source), $proof->length);
            self::assertSame($generated, $proof->generated);
            self::assertSame($slot->binding, $proof->binding);
            if ($source !== '') {
                self::assertStringNotContainsString($source, serialize($proof));
            }

            self::assertSame($source, $reader->read($file, null, $proof));
            self::assertNull($proof);
        }
    }

    #[Test]
    public function itComparesTheCapturedIdentityByValueAcrossSerialization(): void
    {
        file_put_contents($this->path, 'source');
        $file = new SplFileInfo($this->path);
        $slot = $this->slot($file);
        $copy = unserialize(serialize($slot));
        self::assertInstanceOf(SourceSlot::class, $copy);
        self::assertTrue($slot->matches($copy));
        self::assertNotNull($copy->binding);
        self::assertSame(fileinode($this->path), $copy->binding->inode);
        self::assertSame(filemtime($this->path), $copy->binding->mtime);
        self::assertSame(filectime($this->path), $copy->binding->ctime);
        self::assertSame('source', (new SourceReader())->read($file, $copy, $proof));
        self::assertNotNull($proof);
        self::assertTrue($copy->binding->sameAs($proof->binding));
    }

    #[Test]
    public function itKeepsReadRefusalsIdenticalWithAndWithoutObservation(): void
    {
        $reader = new SourceReader();
        $missing = new SplFileInfo($this->path);
        $slot = $this->slot($missing);
        self::assertNull($slot->binding);
        $unreadable = new class ($this->path) extends SplFileInfo {
            public function isFile(): bool
            {
                return true;
            }

            public function isReadable(): bool
            {
                return false;
            }
        };
        $vanished = new class ($this->path) extends SplFileInfo {
            public function isFile(): bool
            {
                return true;
            }

            public function isReadable(): bool
            {
                return true;
            }
        };
        foreach ([
            [$missing, 'File does not exist or is not a regular file'],
            [new SplFileInfo($this->root), 'File does not exist or is not a regular file'],
            [$unreadable, 'File is not readable'],
            [$vanished, 'Failed to read file contents'],
        ] as [$file, $reason]) {
            $ordinary = $reader->read($file);
            self::assertInstanceOf(UnreadableSource::class, $ordinary);
            self::assertSame($reason, $ordinary->reason);
            self::assertEquals($ordinary, $reader->read($file, $slot, $proof));
            self::assertNull($proof);
        }

        file_put_contents($this->path, 'back');
        self::assertSame('back', $reader->read($missing, $slot, $proof));
        self::assertNull($proof);
    }

    #[Test]
    public function itRequiresBothEofAndTheAdvertisedSizeEvenForAValidPhpPrefix(): void
    {
        $prefix = '<?php return 1;';
        $file = new SplFileInfo($this->path);
        file_put_contents($this->path, $prefix . ' // suffix');
        $slot = $this->slot($file);
        $reader = new SourceReader(static function ($stream) use ($prefix): string {
            $bytes = stream_get_contents($stream);
            self::assertIsString($bytes);
            self::assertTrue(feof($stream));

            return substr($bytes, 0, \strlen($prefix));
        });
        self::assertSame($prefix, $reader->read($file, $slot, $proof));
        self::assertNull($proof);

        file_put_contents($this->path, $prefix);
        $reader = new SourceReader(static fn($stream): string|false => fread($stream, \strlen($prefix)));
        self::assertSame($prefix, $reader->read($file, $this->slot($file), $proof));
        self::assertNull($proof);
    }

    #[Test]
    public function itClosesTheStreamOnFailureAndPropagatesInterruptions(): void
    {
        $file = new SplFileInfo($this->path);
        file_put_contents($this->path, 'source');
        $slot = $this->slot($file);
        $reader = new SourceReader(static function ($stream) use (&$handle): false {
            $handle = $stream;

            return false;
        });
        self::assertEquals(new UnreadableSource('Failed to read file contents'), $reader->read($file, $slot, $proof));
        self::assertNull($proof);
        self::assertIsClosedResource($handle);

        $interruption = new RuntimeException('interrupted');
        $reader = new SourceReader(static function ($stream) use (&$interruptedHandle, $interruption): never {
            $interruptedHandle = $stream;
            throw $interruption;
        });
        try {
            $reader->read($file, $slot, $proof);
            self::fail('Expected interruption');
        } catch (RuntimeException $exception) {
            self::assertSame($interruption, $exception);
            self::assertIsClosedResource($interruptedHandle);
        }
    }

    #[Test]
    public function itWithholdsProofOnAReadWarningEvenWithAllBytesAtEof(): void
    {
        $file = new SplFileInfo($this->path);
        file_put_contents($this->path, 'source');
        $reader = new SourceReader(static function ($stream): string|false {
            trigger_error('read warning', \E_USER_WARNING);

            return stream_get_contents($stream);
        });
        self::assertSame('source', $reader->read($file, $this->slot($file), $proof));
        self::assertNull($proof);
    }

    #[Test]
    public function itKeepsBytesWhenTheNameDisappearsDuringReading(): void
    {
        $file = new SplFileInfo($this->path);
        file_put_contents($this->path, 'source');
        $reader = new SourceReader(static function ($stream) use ($file): string|false {
            unlink($file->getPathname());

            return stream_get_contents($stream);
        });
        self::assertSame('source', $reader->read($file, $this->slot($file), $proof));
        self::assertNull($proof);
    }

    #[Test]
    public function itRejectsAnEqualSizeReplacementAndAModifiedTimestamp(): void
    {
        $file = new SplFileInfo($this->path);
        file_put_contents($this->path, 'old');
        $slot = $this->slot($file);
        file_put_contents($this->root . '/replacement', 'new');
        rename($this->root . '/replacement', $this->path);
        $reader = new SourceReader();
        self::assertSame('new', $reader->read($file, $slot, $proof));
        self::assertNull($proof);

        $slot = $this->slot($file);
        touch($this->path, 1000000000);
        self::assertSame('new', $reader->read($file, $slot, $proof));
        self::assertNull($proof);
    }

    #[Test]
    public function itEvictsParentLinksChangedIndependentlyBeforeOpeningAndAfterReading(): void
    {
        $alias = $this->parentAlias();
        $slot = $this->slot($alias);
        self::assertSame('A', file_get_contents($alias->getPathname()));
        $this->switchParent();
        self::assertSame('B', (new SourceReader())->read($alias, $slot, $proof));
        self::assertNull($proof);

        $opened = new SplFileInfo($this->root . '/a/file.php');
        $restore = new SourceReader(function ($stream): string|false {
            $this->switchParent('a');

            return stream_get_contents($stream);
        });
        self::assertSame('A', $restore->read($opened, $slot, $proof));
        self::assertNull($proof);

        $slot = $this->slot($alias);
        self::assertSame('A', (new SourceReader())->read($opened, $slot, $proof));
        self::assertNotNull($proof);
        $reader = new SourceReader(function ($stream): string|false {
            $bytes = stream_get_contents($stream);
            $this->switchParent();

            return $bytes;
        });
        self::assertSame('A', $reader->read($opened, $slot, $proof));
        self::assertNull($proof);
    }

    #[Test]
    public function itOpensTheCurrentTargetWhenAParentChangesAfterTheReadabilityCheck(): void
    {
        $alias = $this->parentAlias();
        $slot = $this->slot($alias);
        $file = new class ($alias->getPathname(), $this->switchParent(...)) extends SplFileInfo {
            /** @param Closure(): void $switch */
            public function __construct(string $path, private readonly Closure $switch)
            {
                parent::__construct($path);
            }

            public function isReadable(): bool
            {
                $readable = parent::isReadable();
                TestCase::assertNotFalse(realpath($this->getPathname()));
                ($this->switch)();

                return $readable;
            }
        };
        self::assertSame('B', (new SourceReader())->read($file, $slot, $proof));
        self::assertNull($proof);
    }

    #[Test]
    public function itChecksTheDispatchedNameEvenWhenBothNamesStillReachTheSameInode(): void
    {
        $alias = $this->parentAlias();
        unlink($this->root . '/b/file.php');
        link($this->root . '/a/file.php', $this->root . '/b/file.php');
        $slot = $this->slot(new SplFileInfo($this->root . '/a/file.php'));
        $reader = new SourceReader(function ($stream): string|false {
            $this->switchParent();

            return stream_get_contents($stream);
        });
        self::assertSame('A', $reader->read($alias, $slot, $proof));
        self::assertNull($proof);
    }

    private function parentAlias(): SplFileInfo
    {
        foreach (['a', 'b'] as $name) {
            mkdir($this->root . '/' . $name);
            file_put_contents($this->root . '/' . $name . '/file.php', strtoupper($name));
        }
        symlink('a', $this->root . '/link');

        return new SplFileInfo($this->root . '/link/file.php');
    }

    private function switchParent(string $target = 'b'): void
    {
        $result = ChildProcess::run([
            \PHP_BINARY,
            '-r',
            'exit(symlink($argv[1], "next") && rename("next", "link") ? 0 : 1);',
            $target,
        ], $this->root);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
    }

    private function slot(SplFileInfo $file): SourceSlot
    {
        return SourceReader::capture(bin2hex(random_bytes(16)), 0, $file, AbsolutePath::fromString($this->root));
    }
}
